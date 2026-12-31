<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\KioskImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KioskImage>
 */
class KioskImageFactory extends Factory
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
            'path' => 'kiosk/1/'.fake()->uuid().'.jpg',
        ];
    }
}
