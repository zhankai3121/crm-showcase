<?php

namespace App\Models;

use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 帳單 / 發票。CONTRACTS §1 invoices / §6。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property int $subscription_id
 * @property string $status
 * @property string $currency
 * @property string|null $gateway_invoice_ref
 * @property string|null $einvoice_number
 * @property string $einvoice_status
 * @property string|null $einvoice_allowance_number
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property Carbon|null $issued_at
 * @property Carbon|null $refunded_at
 * @property string|null $refund_reason
 * @property string $flat_amount
 * @property string $overage_amount
 * @property string $total_amount
 * @property string $refunded_amount
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    protected $fillable = [
        'subscription_id', 'period_start', 'period_end',
        'flat_amount', 'overage_amount', 'total_amount', 'refunded_amount', 'currency',
        'status', 'gateway_invoice_ref', 'einvoice_number', 'einvoice_status', 'einvoice_allowance_number',
        'issued_at', 'refunded_at', 'refund_reason',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'issued_at' => 'datetime',
            'refunded_at' => 'datetime',
            'flat_amount' => 'decimal:2',
            'overage_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
