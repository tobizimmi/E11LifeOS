<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\RecipeNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecipeNote>
 */
class RecipeNoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['recipe_id' => Recipe::factory(), 'user_id' => User::factory(), 'body' => fake()->sentence()];
    }
}
