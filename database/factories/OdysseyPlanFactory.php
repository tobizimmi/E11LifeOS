<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\OdysseyPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OdysseyPlan>
 */
class OdysseyPlanFactory extends Factory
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
            'variant' => fake()->randomElement(OdysseyPlan::VARIANTS),
            'title' => fake()->sentence(3),
            'summary' => fake()->paragraph(),
            'years' => array_map(fn () => fake()->sentence(), range(1, OdysseyPlan::YEARS)),
            'questions' => array_map(fn () => fake()->sentence().'?', range(1, OdysseyPlan::QUESTIONS)),
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => fake()->numberBetween(0, OdysseyPlan::GAUGE_MAX)])->all(),
        ];
    }
}
