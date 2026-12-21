<?php

namespace App\Models;

use Database\Factories\FeatureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// 功能 / 整合 註冊表。CONTRACTS §1 features / §2.3。manifest 由 api 同步。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $unit
 * @property string $mode
 * @property string $status
 * @property array<string, mixed>|null $manifest
 */
class Feature extends Model
{
    /** @use HasFactory<FeatureFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name', 'unit', 'mode', 'status', 'manifest'];

    protected function casts(): array
    {
        return [
            'manifest' => 'array',
        ];
    }

    /** @return HasMany<PlanFeatureQuota, $this> */
    public function planFeatureQuotas(): HasMany
    {
        return $this->hasMany(PlanFeatureQuota::class);
    }

    /** @return HasMany<UsageRecord, $this> */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }
}
