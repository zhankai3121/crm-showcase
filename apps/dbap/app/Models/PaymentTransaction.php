<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 金流結帳單 / 交易紀錄。對應綠界 MerchantTradeNo / 藍新 MerchantOrderNo。
 *
 * @property int $id
 * @property string $merchant_trade_no
 * @property string $gateway
 * @property string $type
 * @property string $status
 * @property int $member_id
 * @property int|null $plan_id
 * @property int|null $subscription_id
 * @property int|null $invoice_id
 * @property string $amount
 * @property string $currency
 * @property string|null $gateway_trade_no
 * @property string|null $gateway_subscription_ref
 * @property string|null $failure_reason
 * @property Carbon|null $paid_at
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentTransaction extends Model
{
    protected $fillable = [
        'merchant_trade_no',
        'gateway',
        'type',
        'status',
        'member_id',
        'plan_id',
        'subscription_id',
        'invoice_id',
        'amount',
        'currency',
        'gateway_trade_no',
        'gateway_subscription_ref',
        'failure_reason',
        'paid_at',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'meta' => 'array',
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

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
