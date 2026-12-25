<?php

namespace App\Support;

use App\Models\MealPlan;
use App\Models\Recipe;

/**
 * Which meals a recipe suits: breakfast, lunch, dinner, snack – or only a side (dip, salad, sauce),
 * which is never planned as a meal of its own.
 */
class RecipeMeals
{
    public const SIDE = 'side';

    public const TYPES = [...MealPlan::MEAL_TYPES, self::SIDE];

    /** Words in the title or a category that give the meal away; the first match wins. */
    private const WORDS = [
        self::SIDE => ['beilage', 'dip', 'dips', 'soße', 'soßen', 'sauce', 'saucen', 'dressing', 'pesto', 'hummus', 'guacamole', 'tzatziki', 'aioli', 'chutney', 'marinade', 'gewürzmischung', 'vinaigrette', 'ketchup', 'mayonnaise', 'side dish', 'sides'],
        'breakfast' => ['frühstück', 'müsli', 'porridge', 'granola', 'haferbrei', 'overnight oats', 'pancakes', 'pfannkuchen', 'rührei', 'marmelade', 'brötchen', 'croissant', 'smoothie bowl', 'breakfast'],
        'snack' => ['snack', 'kuchen', 'kekse', 'plätzchen', 'muffins', 'torte', 'cookies', 'brownies', 'riegel', 'dessert', 'nachtisch', 'nachspeise', 'eis', 'smoothie', 'getränk', 'getränke', 'gebäck'],
        'lunch' => ['mittagessen'],
        'dinner' => ['abendessen'],
    ];

    /**
     * What the member chose, otherwise what title and categories say; anything else is a main dish.
     *
     * @return list<string>
     */
    public static function of(Recipe $recipe): array
    {
        $chosen = self::clean($recipe->meal_types ?? []);

        if ($chosen !== []) {
            return $chosen;
        }

        // "Nudeln mit Tomatensoße" is no sauce: only the dish itself counts, not what comes with it.
        $dish = preg_split('/\s(?:mit|in|an|auf|und|zu|aus|für|with|and)\s/iu', $recipe->title)[0] ?? '';

        foreach ([$recipe->categories->pluck('name')->implode(' | '), $dish] as $text) {
            if (preg_match('/(?:flamm|zwiebel|gemüse|speck)kuchen/iu', $text)) {
                break;
            }

            foreach (self::WORDS as $type => $words) {
                foreach ($words as $word) {
                    // Longer words also end a compound: "Apfelkuchen", "Knoblauchsoße".
                    $start = mb_strlen($word) >= 4 ? '' : '(?<!\pL)';

                    if (preg_match('/'.$start.preg_quote($word, '/').'(?!\pL)/iu', $text)) {
                        return [$type];
                    }
                }
            }
        }

        return ['lunch', 'dinner'];
    }

    public static function suits(Recipe $recipe, string $mealType): bool
    {
        return in_array($mealType, self::of($recipe), true);
    }

    public static function label(string $type): string
    {
        return $type === self::SIDE ? __('Side dish / dip') : MealPlan::mealTypeLabel($type);
    }

    /**
     * @param  array<mixed>  $types
     * @return list<string>
     */
    public static function clean(array $types): array
    {
        return array_values(array_intersect(self::TYPES, $types));
    }
}
