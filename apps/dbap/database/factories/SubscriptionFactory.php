<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Subscription> */
class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'plan_id' => Plan::factory(),
            'status' => 'active',
            'current_period_start' => now()->subMonth()->startOfDay(),
            'current_period_end' => now()->addDay()->startOfDay(),
        ];
    }

    /** 本期已到期(可關帳)。 */
    public function ended(): static
    {
        return $this->state(fn () => [
            'current_period_start' => now()->subMonths(2)->startOfDay(),
            'current_period_end' => now()->subDay()->startOfDay(),
        ]);
    }
}
