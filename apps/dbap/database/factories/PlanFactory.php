<?php

namespace Database\Factories;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Plan> */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'plan_'.fake()->unique()->numerify('####'),
            'name' => fake()->word(),
            // 金額刻意用「手算可驗」的整數(08-測試 C1.3),不要湊巧相等的值
            'price_monthly' => 1000,
            'currency' => 'TWD',
            'status' => 'active',
        ];
    }
}
