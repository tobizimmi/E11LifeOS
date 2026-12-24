<?php

namespace Database\Factories;

use App\Models\FinancialReport;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FinancialReport>
 */
class FinancialReportFactory extends Factory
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
            'name' => 'Monatsbericht',
            'period' => 'last_month',
            'sections' => ['summary', 'categories', 'net_worth'],
            'options' => ['compare' => true],
            'frequency' => FinancialReport::MANUAL,
            'run_time' => '07:00',
        ];
    }
}
