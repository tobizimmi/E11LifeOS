<?php

namespace Database\Factories;

use App\Models\FinanceDashboard;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FinanceDashboard>
 */
class FinanceDashboardFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Überblick',
            'icon' => '🧭',
            'widgets' => [['key' => 'net_worth', 'size' => 'full']],
            'scope' => null,
            'range' => '1y',
        ];
    }
}
