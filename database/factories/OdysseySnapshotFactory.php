<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\OdysseySnapshot;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OdysseySnapshot>
 */
class OdysseySnapshotFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'household_id' => Household::factory(),
            'captured_on' => now()->toDateString(),
            'reason' => OdysseySnapshot::REASON_MANUAL,
            'payload' => [],
        ];
    }
}
