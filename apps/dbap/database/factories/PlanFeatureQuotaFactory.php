<?php

namespace Database\Factories;

use App\Models\Feature;
use App\Models\Plan;
use App\Models\PlanFeatureQuota;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PlanFeatureQuota> */
class PlanFeatureQuotaFactory extends Factory
{
    protected $model = PlanFeatureQuota::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'feature_id' => Feature::factory(),
            'included_quota' => 100,
            'overage_unit_price' => 2,
            'overage_block_size' => 1,
            'overage_cap' => null,
            'rate_limit_per_min' => null,
        ];
    }
}
