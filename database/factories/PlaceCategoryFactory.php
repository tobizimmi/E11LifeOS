<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\PlaceCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlaceCategory>
 */
class PlaceCategoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'name' => fake()->unique()->word(),
            'icon' => '🍦',
        ];
    }
}
