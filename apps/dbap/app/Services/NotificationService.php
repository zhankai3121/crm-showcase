<?php

namespace App\Services;

use App\Jobs\SendMemberNotification;
use App\Models\Member;

/**
 * 會員通知(#11)。集中「該不該寄 + 派工非同步寄送」;實際發信 + 落地見 SendMemberNotification。
 * 全域開關 NOTIFY_EMAIL_ENABLED(config services.notify.email_enabled),關閉即靜默跳過。
 * 通知失敗絕不影響觸發它的業務動作(金流 / 訂閱)。
 */
class NotificationService
{
    /**
     * @param  list<string>  $lines  信件內文逐行(第一行引言,其餘條列)
     * @param  array<string, mixed>  $meta
     */
    public static function notifyMember(Member $member, string $event, string $subject, array $lines, array $meta = []): void
    {
        if (! (bool) config('services.notify.email_enabled', true)) {
            return;
        }

        $email = (string) $member->email;
        if ($email === '') {
            return;   // 無收件地址 → 無法寄
        }

        SendMemberNotification::dispatch($member->id, $email, $event, $subject, $lines, $meta);
    }
}
