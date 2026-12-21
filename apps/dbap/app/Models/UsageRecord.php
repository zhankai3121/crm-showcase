<?php

namespace App\Models;

use Database\Factories\UsageRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 用量明細(計費 source of truth)。CONTRACTS §1 usage_records / §2.2。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property int $units
 * @property string $status
 * @property Carbon $occurred_at
 * @property int $subscription_id
 * @property int $feature_id
 * @property int $api_key_id
 */
class UsageRecord extends Model
{
    /** @use HasFactory<UsageRecordFactory> */
    use HasFactory;

    protected $fillable = [
        'api_key_id', 'subscription_id', 'feature_id', 'units', 'status',
        'external_ref', 'ip_address', 'idempotency_key', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'units' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ApiKey, $this> */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<Feature, $this> */
    public function feature(): BelongsTo
    {
        return $this->belongsTo(Feature::class);
    }
}
