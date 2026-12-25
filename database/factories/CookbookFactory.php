<?php

namespace Database\Factories;

use App\Models\Cookbook;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Cookbook>
 */
class CookbookFactory extends Factory
{
    public function definition(): array
    {
        return ['household_id' => Household::factory(), 'user_id' => User::factory(), 'title' => fake()->words(2, true), 'settings' => []];
    }
}
