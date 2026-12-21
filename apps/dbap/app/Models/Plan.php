<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// 方案 / 訂閱層級。CONTRACTS §1 plans。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $price_monthly
 * @property string $currency
 * @property string $status
 * @property bool $is_public
 */
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name', 'description', 'price_monthly', 'currency', 'status', 'is_public'];

    protected function casts(): array
    {
        return [
            'price_monthly' => 'decimal:2',
            'is_public' => 'boolean',
        ];
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return HasMany<PlanFeatureQuota, $this> */
    public function planFeatureQuotas(): HasMany
    {
        return $this->hasMany(PlanFeatureQuota::class);
    }
}
