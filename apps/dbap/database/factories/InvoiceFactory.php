<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Invoice> */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subscription_id' => Subscription::factory(),
            'period_start' => now()->subMonth()->startOfDay(),
            'period_end' => now()->startOfDay(),
            'flat_amount' => 1000,
            'overage_amount' => 0,
            'total_amount' => 1000,
            'currency' => 'TWD',
            'status' => 'draft',
        ];
    }
}
