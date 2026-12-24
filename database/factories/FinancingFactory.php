<?php

namespace Database\Factories;

use App\Models\Financing;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Financing>
 */
class FinancingFactory extends Factory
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
            'household_id' => Household::factory(),
            'kind' => 'consumer',
            'name' => 'Ratenkredit',
            'lender' => 'Hausbank',
            'amount' => 12000,
            'interest_rate' => 6,
            'monthly_rate' => 500,
            'starts_on' => today()->startOfMonth()->subMonths(5),
            'term_months' => null,
            'remind_days' => 60,
        ];
    }

    public function leasing(): static
    {
        return $this->state(fn () => ['kind' => Financing::LEASING, 'name' => 'Leasing Auto', 'amount' => 40000, 'interest_rate' => null, 'monthly_rate' => 350, 'term_months' => 36, 'km_per_year' => 10000, 'km_start' => 0, 'km_extra_cost' => 0.1]);
    }
}
