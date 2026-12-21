<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 操作稽核(管理員動作)。CONTRACTS §1 audit_logs。
/**
 * 屬性型別手寫在這裡:JSON 欄位 cast 成 array,靜態分析從 schema 只看得到字串。
 *
 * @property int $id
 * @property int|null $actor_id
 * @property string $action
 * @property string|null $target_type
 * @property int|null $target_id
 * @property array<string, mixed>|null $meta
 * @property array<string, mixed>|null $changes
 * @property string|null $ip_address
 * @property string|null $user_agent
 */
class AuditLog extends Model
{
    protected $fillable = ['actor_id', 'action', 'target_type', 'target_id', 'meta', 'changes', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<Agent, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'actor_id');
    }
}
