<?php

namespace App\Models;

use Database\Factories\PlanFeatureQuotaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 方案 ↔ 功能(存取 + 配額)。CONTRACTS §1 plan_feature_quotas。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property int $plan_id
 * @property int $feature_id
 * @property int|null $included_quota
 * @property string|null $overage_unit_price
 * @property int $overage_block_size
 * @property int|null $overage_cap
 * @property int|null $rate_limit_per_min
 */
class PlanFeatureQuota extends Model
{
    /** @use HasFactory<PlanFeatureQuotaFactory> */
    use HasFactory;

    protected $fillable = [
        'plan_id', 'feature_id', 'included_quota', 'overage_unit_price', 'overage_block_size', 'overage_cap', 'rate_limit_per_min',
    ];

    protected function casts(): array
    {
        return [
            'included_quota' => 'integer',
            'overage_unit_price' => 'decimal:6',
            'overage_block_size' => 'integer',
            'overage_cap' => 'integer',
            'rate_limit_per_min' => 'integer',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<Feature, $this> */
    public function feature(): BelongsTo
    {
        return $this->belongsTo(Feature::class);
    }
}
