<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 會員 ↔ broker 身分(Google 登入)。CONTRACTS §1 member_broker_accounts。
/**
 * @property int $member_id
 * @property string $sub
 */
class MemberBrokerAccount extends Model
{
    protected $fillable = ['member_id', 'sub'];

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
