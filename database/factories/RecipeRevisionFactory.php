<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\RecipeRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecipeRevision>
 */
class RecipeRevisionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recipe_id' => Recipe::factory(),
            'data' => ['title' => fake()->words(2, true), 'ingredients' => [['amount' => '250', 'unit' => 'g', 'name' => fake()->word()]], 'instructions' => [['text' => fake()->sentence()]]],
        ];
    }
}
