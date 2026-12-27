<?php

namespace App\Support;

use App\Exceptions\ApiException;

/**
 * 公開展示帳號鎖定守衛(程-5)。
 *
 * 防止訪客使用公開展示帳號(如 viewer@showcase.test、demo@showcase.test)登入後
 * 修改密碼或綁定 2FA,把其他訪客與面試官鎖在門外。
 * 名單由 config('auth.locked_demo_emails') / AUTH_LOCKED_DEMO_EMAILS 控制。
 */
final class DemoAccountGuard
{
    public static function isLocked(string $email): bool
    {
        /** @var list<string> $locked */
        $locked = config('auth.locked_demo_emails', []);

        return in_array(mb_strtolower(trim($email)), $locked, true);
    }

    public static function forbidIfLocked(string $email): void
    {
        if (self::isLocked($email)) {
            throw new ApiException(
                'DEMO_ACCOUNT_LOCKED',
                '公開展示帳號禁止變更密碼或帳號安全設定。',
                403,
            );
        }
    }
}
