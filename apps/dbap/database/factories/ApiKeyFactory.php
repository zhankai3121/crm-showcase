<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\Member;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ApiKey> */
class ApiKeyFactory extends Factory
{
    protected $model = ApiKey::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $plain = 'sk_live_'.Str::random(32);

        return [
            'member_id' => Member::factory(),
            'subscription_id' => Subscription::factory(),
            'name' => fake()->word(),
            'key_prefix' => substr($plain, 0, 12),
            'key_hash' => hash('sha256', $plain),   // 鐵則3:只存雜湊
            'status' => 'active',
        ];
    }
}
