<?php

namespace App\Services;

use App\Jobs\SendDiscordReport;
use App\Models\SystemSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * 把錯誤推到 Discord(報錯 webhook)。CONTRACTS 外:平台維運用。
 *
 * 設定存 system_settings:單一共用 webhook URL + 各來源開關 + 最低等級門檻。
 * report() 只做「該不該送」判斷(開關 / 等級門檻 / 節流),實際 HTTP 丟 queue 非同步送(見 SendDiscordReport)。
 * 報錯管道自己壞掉一律靜默(不可因為報錯失敗又觸發報錯 → 無窮迴圈)。
 */
class DiscordReporter
{
    /** 來源(對應 system_settings 的 report_enabled_{source} 開關)。 */
    public const SOURCES = ['dbap', 'api', 'front-admin', 'front-member'];

    /** 同一錯誤指紋在此秒數內只送一次(防洗版 + 避免撞 Discord 限流)。 */
    private const THROTTLE_SECONDS = 30;

    /** 等級權重(用於最低等級門檻比較)。 */
    private const LEVEL_WEIGHT = [
        'debug' => 0, 'info' => 1, 'notice' => 1, 'warning' => 2,
        'error' => 3, 'critical' => 4, 'alert' => 5, 'emergency' => 6,
    ];

    /** 各 log 等級對應的 Discord embed 色(十進位)。 */
    private const COLORS = [
        'emergency' => 0x991B1B,
        'alert' => 0xB91C1C,
        'critical' => 0xDC2626,
        'error' => 0xEF4444,
        'warning' => 0xF59E0B,
        'notice' => 0x3B82F6,
        'info' => 0x3B82F6,
        'debug' => 0x6B7280,
    ];

    /**
     * 判斷該不該送,通過則丟 queue 非同步送。回傳是否已排入佇列。
     * 來源開關關閉 / 沒設 webhook / 低於最低等級 / 被節流 → 靜默跳過。
     *
     * @param  array<string, mixed>  $context
     */
    public static function report(string $source, string $level, string $message, array $context = []): bool
    {
        if (! in_array($source, self::SOURCES, true)) {
            return false;
        }

        $level = strtolower($level);

        $url = SystemSetting::get('discord_webhook_url');
        if (! $url || ! self::sourceEnabled($source)) {
            return false;
        }

        if (! self::passesLevel($level)) {
            return false;
        }

        if (! self::throttle($source, $level, $message)) {
            return false;
        }

        SendDiscordReport::dispatch($url, $source, $level, $message, $context);

        return true;
    }

    /** 測試送一則訊息(同步送,給「測試 webhook」按鈕即時回饋;忽略來源開關 / 門檻 / 節流)。 */
    public static function test(string $url): bool
    {
        try {
            return self::deliver($url, 'dbap', 'info', '✅ CRM 報錯 webhook 測試訊息', ['note' => '若你看到這則,webhook 設定正確'])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** 來源開關;front-admin 沿用舊 key report_enabled_front(向後相容)。 */
    private static function sourceEnabled(string $source): bool
    {
        if ($source === 'front-admin' && SystemSetting::get('report_enabled_front-admin') === null) {
            return SystemSetting::getBool('report_enabled_front');
        }

        return SystemSetting::getBool("report_enabled_{$source}");
    }

    /** 是否達到最低等級門檻(預設 error)。 */
    private static function passesLevel(string $level): bool
    {
        $min = SystemSetting::get('report_min_level', 'error') ?: 'error';

        return (self::LEVEL_WEIGHT[$level] ?? 3) >= (self::LEVEL_WEIGHT[$min] ?? 3);
    }

    /** 指紋節流:同 source+level+message 在 THROTTLE_SECONDS 內只放行第一次。 */
    private static function throttle(string $source, string $level, string $message): bool
    {
        $fp = 'discord:fp:'.md5($source.'|'.$level.'|'.$message);

        // Cache::add 原子操作:key 不存在才寫入並回 true。
        return Cache::add($fp, 1, self::THROTTLE_SECONDS);
    }

    /**
     * 實際送出(同步)。給 queue job 與測試按鈕共用。回傳 HTTP Response(呼叫端判斷 429 等)。
     *
     * @param  array<string, mixed>  $context
     */
    public static function deliver(string $url, string $source, string $level, string $message, array $context): Response
    {
        $level = strtolower($level);

        $fields = [
            ['name' => '來源', 'value' => strtoupper($source), 'inline' => true],
            ['name' => '等級', 'value' => strtoupper($level), 'inline' => true],
            ['name' => '系統時間', 'value' => Carbon::now()->toDateTimeString().' '.config('app.timezone'), 'inline' => false],
        ];

        // L4:送到第三方頻道前脫敏,遮掉像密碼 / token / 金鑰 / 授權標頭等敏感欄位。
        // stack 單獨呈現(若有),其餘 context 放一起。
        $rest = self::redact($context);
        if (isset($rest['stack'])) {
            $fields[] = ['name' => 'stack', 'value' => '```'.mb_substr((string) $rest['stack'], 0, 900).'```', 'inline' => false];
            unset($rest['stack']);
        }
        if ($rest !== []) {
            $json = json_encode($rest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $fields[] = ['name' => 'context', 'value' => '```'.mb_substr((string) $json, 0, 900).'```', 'inline' => false];
        }

        return Http::timeout(5)->post($url, [
            'username' => 'CRM 報錯',
            'embeds' => [[
                'title' => mb_substr($message, 0, 240),
                'color' => self::COLORS[$level] ?? self::COLORS['error'],
                'fields' => $fields,
                'timestamp' => Carbon::now()->toIso8601String(),
            ]],
        ]);
    }

    /** 敏感欄位名(不分大小寫子字串比對):值一律遮成 ***。 */
    private const SENSITIVE_KEYS = [
        'password', 'passwd', 'secret', 'token', 'api_key', 'apikey', 'authorization',
        'auth', 'credential', 'cookie', 'session', 'private_key', 'access_key',
    ];

    /**
     * 遞迴脫敏:key 命中敏感名單則遮值,否則保留;巢狀陣列一併處理。
     *
     * @param  array<mixed, mixed>  $context
     * @return array<mixed, mixed>
     */
    private static function redact(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && self::isSensitive($key)) {
                $out[$key] = '***redacted***';

                continue;
            }
            $out[$key] = is_array($value) ? self::redact($value) : $value;
        }

        return $out;
    }

    private static function isSensitive(string $key): bool
    {
        $key = strtolower($key);
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
