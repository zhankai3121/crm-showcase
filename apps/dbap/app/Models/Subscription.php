<?php

namespace App\Models;

use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// 訂閱。CONTRACTS §1 subscriptions。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property int $member_id
 * @property int $plan_id
 * @property int|null $scheduled_plan_id
 * @property string $status
 * @property string $gateway
 * @property string|null $gateway_subscription_ref
 * @property string|null $card_brand
 * @property string|null $card_last4
 * @property string|null $card_exp
 * @property Carbon $current_period_start
 * @property Carbon $current_period_end
 * @property Carbon|null $canceled_at
 * @property bool $cancel_at_period_end
 * @property Carbon|null $delinquent_at
 * @property Carbon|null $trial_ended_at
 */
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    /**
     * 「生效中」的訂閱狀態,依優先序排列(active > trialing > past_due)。
     * past_due 是催繳寬限期內的欠費狀態,依 CONTRACTS §6.4 仍視為可用——
     * 這個清單是 api 放行、會員 / 管理端「目前訂閱」的單一真相,不要在各處重寫。
     *
     * @var list<string>
     */
    public const LIVE_STATUSES = ['active', 'trialing', 'past_due'];

    protected $fillable = [
        'member_id', 'plan_id', 'scheduled_plan_id', 'status', 'current_period_start', 'current_period_end',
        'gateway', 'gateway_subscription_ref', 'card_brand', 'card_last4', 'card_exp',
        'canceled_at', 'cancel_at_period_end', 'delinquent_at', 'trial_ended_at',
    ];

    protected function casts(): array
    {
        return [
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'canceled_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'delinquent_at' => 'datetime',
            'trial_ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function scheduledPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'scheduled_plan_id');
    }

    /** @return HasMany<ApiKey, $this> */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /** @return HasMany<UsageRecord, $this> */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
