<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\HouseholdArea;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HouseholdArea>
 */
class HouseholdAreaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['household_id' => Household::factory(), 'name' => 'Schule', 'icon' => '🎒', 'words' => ['schule', 'elternabend']];
    }
}
