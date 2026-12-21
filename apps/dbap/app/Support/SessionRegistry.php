<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 伺服器端 session 撤銷(07-資安 SEC-11)。
 *
 * 「停用帳號」「重設密碼」如果沒有連 session 一起殺掉,被停用的人手上那組 cookie
 * 照樣有效到過期為止——撤權變成一句話,不是一個動作。
 *
 * 實作要點:sessions.user_id 只存 id,不分 guard;agent id 1 與 member id 1 會撞在一起。
 * 真正能分辨的是 payload 裡的 `login_<guard>_<hash>` 鍵,所以解出 payload 再比對。
 * payload 的編碼取決於 config('session.serialization'):Laravel 11 起預設是 json,
 * 舊設定則是 PHP serialize。兩種都要吃(PHP 反序列化一律 allowed_classes=false,
 * 不給任何物件實例化的機會)。
 */
final class SessionRegistry
{
    /**
     * 撤銷某個使用者在指定 guard 的所有 session。
     *
     * @param  string|null  $exceptId  保留這一組(通常是「操作者自己當下這組」)
     * @return int 撤銷筆數
     */
    public static function flushFor(string $guard, int|string $userId, ?string $exceptId = null): int
    {
        if (config('session.driver') !== 'database') {
            Log::warning('session 撤銷被略過:session driver 不是 database', ['driver' => config('session.driver')]);

            return 0;
        }

        $prefix = 'login_'.$guard.'_';
        $ids = [];

        foreach (DB::table(config('session.table', 'sessions'))->get(['id', 'payload']) as $row) {
            if ($exceptId !== null && $row->id === $exceptId) {
                continue;
            }

            $decoded = self::decode((string) $row->payload);
            if ($decoded === null) {
                continue;
            }

            foreach ($decoded as $key => $value) {
                if (str_starts_with((string) $key, $prefix) && (string) $value === (string) $userId) {
                    $ids[] = $row->id;
                    break;
                }
            }
        }

        if ($ids === []) {
            return 0;
        }

        return DB::table(config('session.table', 'sessions'))->whereIn('id', $ids)->delete();
    }

    /**
     * 解出 session payload。
     *
     * @return array<string, mixed>|null
     */
    private static function decode(string $payload): ?array
    {
        $raw = base64_decode($payload, true);
        if ($raw === false) {
            return null;
        }

        if (config('session.serialization', 'php') === 'json') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        $decoded = @unserialize($raw, ['allowed_classes' => false]);

        return is_array($decoded) ? $decoded : null;
    }
}
