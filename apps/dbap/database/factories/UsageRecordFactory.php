<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\Feature;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<UsageRecord> */
class UsageRecordFactory extends Factory
{
    protected $model = UsageRecord::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'api_key_id' => ApiKey::factory(),
            'subscription_id' => Subscription::factory(),
            'feature_id' => Feature::factory(),
            'units' => 1,
            'status' => 'success',
            'idempotency_key' => (string) Str::ulid(),
            'occurred_at' => now(),
        ];
    }
}
