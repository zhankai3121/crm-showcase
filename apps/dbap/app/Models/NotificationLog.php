<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 發信紀錄(#11)。CONTRACTS §1 notification_logs。
class NotificationLog extends Model
{
    protected $fillable = [
        'member_id', 'email', 'channel', 'event', 'subject', 'status', 'error', 'meta', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
