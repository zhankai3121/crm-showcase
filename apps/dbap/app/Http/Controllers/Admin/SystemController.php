<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Models\SystemSetting;
use App\Rules\DiscordWebhookUrl;
use App\Services\AuditLogger;
use App\Services\DiscordReporter;
use App\Support\Broker\BrokerLogin;
use App\Support\ImageUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 系統設定與維運。目前:品牌外觀、Discord 報錯 webhook + 三服務開關、前端錯誤回報轉送。
 */
class SystemController extends Controller
{
    /** 報錯來源服務(顯示用標籤)。對應 DiscordReporter::SOURCES。 */
    private const SERVICE_LABELS = [
        'dbap' => 'dbap（控制平面）',
        'api' => 'api（資料平面）',
        'front-admin' => 'front-admin（管理前端）',
        'front-member' => 'front-member（會員前端）',
    ];

    /** webhook 報錯可選的最低等級門檻。 */
    private const REPORT_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /**
     * 外觀範圍:管理系統(admin)/ 會員系統(member)。
     */
    private const APPEARANCE_SCOPES = ['admin', 'member'];

    /**
     * 組一個範圍的外觀。主站名 + 副站名(選填)+ logo + icon(未上傳 icon 則沿用 logo)。
     * *_url 回相對路徑,前端自行接上 dbap host(避開 APP_URL 與對外埠不一致)。
     *
     * @return array<string, mixed>
     */
    private function appearance(string $scope): array
    {
        $logo = SystemSetting::get("{$scope}_logo_path");
        $icon = SystemSetting::get("{$scope}_icon_path");

        // 舊資料相容:admin 沿用早期的 site_name / logo_path。
        if ($scope === 'admin') {
            $logo = $logo ?: SystemSetting::get('logo_path');
        }

        $primary = SystemSetting::get("{$scope}_name_primary")
            ?: ($scope === 'admin' ? (SystemSetting::get('site_name') ?: 'CRM') : 'CRM');

        $effectiveIcon = $icon ?: $logo;   // 無 icon → 跟 logo 一致

        return [
            'name_primary' => $primary,
            'name_secondary' => SystemSetting::get("{$scope}_name_secondary") ?: '',
            'logo_url' => $logo ? '/storage/'.$logo : null,
            'icon_url' => $effectiveIcon ? '/storage/'.$effectiveIcon : null,
        ];
    }

    /** GET /admin/branding — 管理系統外觀。公開:登入頁 / 標題 / favicon 在認證前就要用。 */
    public function branding(): JsonResponse
    {
        return response()->json($this->appearance('admin'));
    }

    /** GET /member/branding — 會員系統外觀。公開:會員登入頁 / 標題 / favicon。 */
    public function memberBranding(Request $request): JsonResponse
    {
        // google_login:登入頁要不要顯示「使用 Google 登入」(見 BrokerLogin)。
        return response()->json([...$this->appearance('member'), 'google_login' => BrokerLogin::availableFor($request)]);
    }

    /** GET /admin/system/appearance — 兩個範圍的外觀(設定頁編輯用,owner)。 */
    public function appearanceAll(): JsonResponse
    {
        return response()->json([
            'admin' => $this->appearance('admin'),
            'member' => $this->appearance('member'),
        ]);
    }

    /** PUT /admin/system/appearance — 改主/副站名(owner)。 */
    public function updateAppearance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:'.implode(',', self::APPEARANCE_SCOPES)],
            'name_primary' => ['required', 'string', 'max:50'],
            'name_secondary' => ['nullable', 'string', 'max:50'],
        ]);

        $scope = $data['scope'];
        $oldPrimary = SystemSetting::get("{$scope}_name_primary");
        $oldSecondary = SystemSetting::get("{$scope}_name_secondary");

        SystemSetting::set("{$scope}_name_primary", $data['name_primary']);
        SystemSetting::set("{$scope}_name_secondary", $data['name_secondary'] ?? '');

        AuditLogger::record('system.appearance.update', null, ['scope' => $scope], null, [
            'old' => ['name_primary' => $oldPrimary, 'name_secondary' => $oldSecondary],
            'new' => ['name_primary' => $data['name_primary'], 'name_secondary' => $data['name_secondary'] ?? ''],
        ]);

        return response()->json($this->appearance($data['scope']));
    }

    /** POST /admin/system/appearance/image — 上傳 logo 或 icon(owner,multipart)。 */
    public function uploadAppearanceImage(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['required', 'in:'.implode(',', self::APPEARANCE_SCOPES)],
            'kind' => ['required', 'in:logo,icon'],
            // 只收點陣圖;SVG 刻意不在清單裡(它可執行腳本,而 /storage 與後台同源)。
            // 真正的把關在 ImageUpload::sanitize():magic bytes + 解碼 + 重新編碼。
            'image' => ['required', 'file', 'max:2048'],
        ]);

        $scope = $request->input('scope');
        $kind = $request->input('kind');
        $key = "{$scope}_{$kind}_path";

        // 先寫好新檔、設定指過去,最後才刪舊檔:反過來的話,sanitize() 擋下一張壞圖時
        // 舊 logo 已經被刪掉了,畫面上的品牌圖就這樣消失(P2-6)。
        [$contents, $ext] = ImageUpload::sanitize($request->file('image'));
        $path = "branding/{$scope}/".Str::random(40).".{$ext}";
        $old = SystemSetting::get($key);
        Storage::disk('public')->put($path, $contents);
        SystemSetting::set($key, $path);
        if ($old) {
            Storage::disk('public')->delete($old);
        }
        AuditLogger::record('system.appearance.image', null, ['scope' => $scope, 'kind' => $kind]);

        return response()->json($this->appearance($scope));
    }

    /** DELETE /admin/system/appearance/image — 移除 logo 或 icon(owner)。 */
    public function deleteAppearanceImage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:'.implode(',', self::APPEARANCE_SCOPES)],
            'kind' => ['required', 'in:logo,icon'],
        ]);

        $key = "{$data['scope']}_{$data['kind']}_path";
        $old = SystemSetting::get($key);
        if ($old) {
            Storage::disk('public')->delete($old);
        }
        SystemSetting::set($key, null);
        AuditLogger::record('system.appearance.image_remove', null, $data);

        return response()->json($this->appearance($data['scope']));
    }

    /** GET /admin/system/settings — webhook 設定 + 各服務開關 + log 來源清單 + 全站安全設定。 */
    public function settings(): JsonResponse
    {
        return response()->json([
            'admin_2fa_enabled' => EnforceTwoFactorEnrollment::isGlobalEnabled(),
            'discord_webhook_url' => SystemSetting::get('discord_webhook_url', ''),
            'report_min_level' => SystemSetting::get('report_min_level', 'error'),
            'report_enabled' => collect(self::SERVICE_LABELS)
                ->keys()
                ->mapWithKeys(fn ($key) => [$key => $this->reportEnabled($key)])
                ->all(),
            'sources' => collect(self::SERVICE_LABELS)
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
                ->values(),
            'levels' => self::REPORT_LEVELS,
            'server_time' => Carbon::now()->toDateTimeString(),
            'timezone' => config('app.timezone'),
        ]);
    }

    /** 來源開關;front-admin 沿用舊 key report_enabled_front(向後相容)。 */
    private function reportEnabled(string $source): bool
    {
        if ($source === 'front-admin' && SystemSetting::get('report_enabled_front-admin') === null) {
            return SystemSetting::getBool('report_enabled_front');
        }

        return SystemSetting::getBool("report_enabled_{$source}");
    }

    /** PUT /admin/system/settings — 更新 webhook / 全站安全設定(owner)。僅更新有傳入的欄位。 */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'admin_2fa_enabled' => ['sometimes', 'boolean'],
            'discord_webhook_url' => ['sometimes', 'nullable', 'url', 'max:500', new DiscordWebhookUrl],
            'report_min_level' => ['sometimes', 'nullable', 'in:'.implode(',', self::REPORT_LEVELS)],
            'report_enabled' => ['sometimes', 'array'],
            'report_enabled.dbap' => ['boolean'],
            'report_enabled.api' => ['boolean'],
            'report_enabled.front-admin' => ['boolean'],
            'report_enabled.front-member' => ['boolean'],
        ]);

        $changes = null;
        if (array_key_exists('admin_2fa_enabled', $data)) {
            $old2fa = EnforceTwoFactorEnrollment::isGlobalEnabled();
            $new2fa = (bool) $data['admin_2fa_enabled'];
            SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, $new2fa);
            if ($old2fa !== $new2fa) {
                $changes = [
                    'old' => ['admin_2fa_enabled' => $old2fa],
                    'new' => ['admin_2fa_enabled' => $new2fa],
                ];
            }
        }
        if (array_key_exists('discord_webhook_url', $data)) {
            SystemSetting::set('discord_webhook_url', $data['discord_webhook_url'] ?? '');
        }
        if (array_key_exists('report_min_level', $data)) {
            SystemSetting::set('report_min_level', $data['report_min_level'] ?? 'error');
        }
        if (array_key_exists('report_enabled', $data)) {
            foreach (DiscordReporter::SOURCES as $src) {
                if (isset($data['report_enabled'][$src])) {
                    SystemSetting::set("report_enabled_{$src}", (bool) $data['report_enabled'][$src]);
                }
            }
        }

        AuditLogger::record('system.settings.update', null, ['changed' => array_keys($data)], null, $changes);

        return $this->settings();
    }

    /** POST /admin/system/webhook/test — 送一則測試訊息到目前(或傳入的)webhook(owner)。 */
    public function testWebhook(Request $request): JsonResponse
    {
        // 傳入的 URL 同樣要過白名單:否則這支端點本身就是一支 SSRF(伺服器會去打它)。
        $validated = $request->validate([
            'discord_webhook_url' => ['nullable', 'url', 'max:500', new DiscordWebhookUrl],
        ]);

        $url = $validated['discord_webhook_url'] ?? null ?: SystemSetting::get('discord_webhook_url');
        if (! $url) {
            return response()->json(['message' => '尚未設定 webhook URL'], 422);
        }

        $ok = DiscordReporter::test($url);

        return response()->json(['ok' => $ok], $ok ? 200 : 502);
    }

    /**
     * POST /admin/system/client-errors — 前端(管理後台)把瀏覽器錯誤回報過來。
     * 寫進 frontend.log 留底,並依 front 開關轉送 Discord。
     */
    public function reportClientError(Request $request): JsonResponse
    {
        $data = $request->validate([
            'level' => ['nullable', 'in:error,warning,info'],
            'message' => ['required', 'string', 'max:2000'],
            'url' => ['nullable', 'string', 'max:500'],
            'stack' => ['nullable', 'string', 'max:4000'],
        ]);

        $level = $data['level'] ?? 'error';
        $context = array_filter([
            'url' => $data['url'] ?? null,
            'stack' => $data['stack'] ?? null,
            'agent_id' => $request->user()?->id,
        ]);

        Log::channel('frontend')->log($level, $data['message'], $context);
        DiscordReporter::report('front-admin', $level, $data['message'], $context);

        return response()->json(['ok' => true], 202);
    }
}
