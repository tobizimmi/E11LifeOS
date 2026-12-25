<?php

namespace Database\Factories;

use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RealEstateHelper>
 */
class RealEstateHelperFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'real_estate_id' => RealEstate::factory(),
            'name' => fake()->firstName(),
            'hourly_rate' => 20,
            'pin' => (string) fake()->unique()->numberBetween(1000, 9999),
        ];
    }
}
