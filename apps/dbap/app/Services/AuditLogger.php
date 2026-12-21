<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Support\AuditDiff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * 操作稽核(CONTRACTS §1 audit_logs)。牽涉金流/權益的管理動作都要留痕。
 * actor 取當前登入管理員(/admin 路由經 session guard `web`)。
 *
 * 變更詳情:target 若為剛更新的模型,自動帶出 {old,new} 前後值(見 AuditDiff);
 * 非模型的設定(如 system_settings)可用 $changes 手動指定。
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  array{old: array<string, mixed>, new: array<string, mixed>}|null  $changes  手動指定前後值;null 則嘗試自 target 模型擷取
     */
    public static function record(
        string $action,
        ?Model $target = null,
        array $meta = [],
        ?int $actorId = null,
        ?array $changes = null,
    ): AuditLog {
        // 標記此請求已手動稽核 → AuditMutations 中介層就不再補一筆通用紀錄(避免重複)。
        request()?->attributes->set('audit_logged', true);

        $changes ??= $target ? AuditDiff::pull($target) : null;

        return AuditLog::create([
            'actor_id' => $actorId ?? self::currentAgentId(),
            'action' => $action,
            'target_type' => $target?->getMorphClass(),
            'target_id' => $target?->getKey(),
            'meta' => $meta === [] ? null : $meta,
            'changes' => $changes,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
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
