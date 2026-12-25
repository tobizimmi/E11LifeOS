<?php

namespace Database\Factories;

use App\Models\HabitBreak;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HabitBreak>
 */
class HabitBreakFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'starts_on' => today()->toDateString(),
            'ends_on' => today()->toDateString(),
            'reason' => 'ill',
        ];
    }
}
