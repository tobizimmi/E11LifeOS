<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\OdysseyShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OdysseyShare>
 */
class OdysseyShareFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_user_id' => User::factory(),
            'viewer_user_id' => User::factory(),
            'household_id' => Household::factory(),
        ];
    }
}
