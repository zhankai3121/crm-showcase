<?php

namespace Database\Factories;

use App\Models\Feature;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Feature> */
class FeatureFactory extends Factory
{
    protected $model = Feature::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'feat_'.fake()->unique()->numerify('####'),
            'name' => fake()->word(),
            'unit' => 'requests',
            'mode' => 'sync',
            'status' => 'active',
        ];
    }
}
