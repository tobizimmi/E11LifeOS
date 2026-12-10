<?php

namespace Database\Factories;

use App\Models\Dashboard;
use App\Models\User;
use App\Support\DashboardWidgets;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Dashboard>
 */
class DashboardFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'icon' => '🏠',
            'device' => 'any',
            'widgets' => DashboardWidgets::DEFAULT,
            'position' => 0,
        ];
    }
}
