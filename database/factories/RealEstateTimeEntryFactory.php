<?php

namespace Database\Factories;

use App\Models\RealEstateHelper;
use App\Models\RealEstateTimeEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RealEstateTimeEntry>
 */
class RealEstateTimeEntryFactory extends Factory
{
    /**
     * Four hours for 20 € each, waiting to be checked.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'helper_id' => RealEstateHelper::factory(),
            'real_estate_id' => fn (array $attributes) => RealEstateHelper::findOrFail($attributes['helper_id'])->real_estate_id,
            'started_at' => '2026-09-14 08:00',
            'ended_at' => '2026-09-14 12:00',
            'minutes' => 240,
            'hourly_rate' => 20,
        ];
    }
}
