<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Member;
use App\Models\MemberActivity;
use Illuminate\Support\Facades\Auth;

/**
 * 會員時間軸(CONTRACTS §1 member_activities)。客戶詳情頁「活動流」資料來源。
 * type:status_change / note / email / subscription / billing。
 */
class ActivityLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function record(Member $member, string $type, string $summary, array $meta = [], ?int $actorId = null): MemberActivity
    {
        return $member->activities()->create([
            'actor_id' => $actorId ?? self::currentAgentId(),
            'type' => $type,
            'summary' => $summary,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }

    /**
     * 目前登入的「管理員」id。actor_id 外鍵指向 agents:會員自助端點的預設 guard 是 member,
     * 直接拿 Auth::id() 會把會員 id 寫進去——不是外鍵錯誤,就是記到另一個剛好同 id 的管理員頭上。
     */
    private static function currentAgentId(): ?int
    {
        $user = Auth::user();

        return $user instanceof Agent ? $user->id : null;
    }
}
