<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 金流 Webhook 事件冪等與稽核紀錄。以 (gateway, event_id) 唯一鍵防止重複入帳。
 *
 * @property int $id
 * @property string $gateway
 * @property string $event_id
 * @property string $event_type
 * @property string|null $merchant_trade_no
 * @property bool $signature_valid
 * @property string $status
 * @property array<string, mixed> $payload
 * @property string|null $error
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentWebhookEvent extends Model
{
    protected $fillable = [
        'gateway',
        'event_id',
        'event_type',
        'merchant_trade_no',
        'signature_valid',
        'status',
        'payload',
        'error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
