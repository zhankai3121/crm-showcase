<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 會員時間軸 / 溝通紀錄。CONTRACTS §1 member_activities。
class MemberActivity extends Model
{
    protected $fillable = ['member_id', 'actor_id', 'type', 'summary', 'meta'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'actor_id');
    }
}
