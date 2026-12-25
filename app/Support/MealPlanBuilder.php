<?php

namespace App\Support;

use App\Models\Item;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Applies a generated meal plan (see {@see MealPlanAi}): it can add the invented recipes to the
 * cookbook, enter them into the weekly meal plan and build a shopping list from the consolidated
 * ingredients. Kept free of the AI call so it is fully testable with a fixed result array.
 */
class MealPlanBuilder
{
    /** Own recipes handed to the AI at most. */
    private const COOKBOOK_LIMIT = 60;

    /**
     * Creates a recipe per entry of the result.
     *
     * With an `$expiresAt` the recipes are temporary (only added to the week plan, not the
     * cookbook); they are pruned once they expire. Entries whose index is in `$keepIndexes` are
     * still created permanently, so the user can keep a few of a temporary plan's recipes.
     *
     * @param  array<string, mixed>  $result
     * @param  array<int, int>  $keepIndexes  canonical indexes (see {@see self::recipes()}) to keep permanently
     * @param  array<int, int>  $skipIndexes  canonical indexes to leave out entirely (e.g. skipped duplicates)
     * @return array<int, Recipe> keyed by the canonical recipe index
     */
    public static function createRecipes(User $user, int $householdId, array $result, ?Carbon $expiresAt = null, array $keepIndexes = [], array $skipIndexes = []): array
    {
        $recipes = [];
        $own = self::cookbookRecipes($user, $householdId, $result);

        foreach (self::recipes($result) as $index => $data) {
            if (in_array($index, $skipIndexes, true)) {
                continue;
            }

            // A dish from the own cookbook is linked, not created again.
            if ($recipe = $own->get((int) ($data['cookbook_id'] ?? 0))) {
                $recipes[$index] = $recipe;

                continue;
            }

            $recipeExpiry = $expiresAt !== null && ! in_array($index, $keepIndexes, true) ? $expiresAt : null;
            $recipes[$index] = Recipe::create(self::recipeAttributes($data, $householdId, $user->id, $recipeExpiry));
        }

        return $recipes;
    }

    /**
     * The own recipes for the planner: short enough for the AI, each with the meals it suits.
     *
     * @param  list<string>  $meals  the meals to plan
     * @return list<array{id: int, title: string, meals: list<string>, servings: ?int, ingredients: list<string>}>
     */
    public static function cookbookFor(User $user, int $householdId, array $meals): array
    {
        return Recipe::query()->visibleTo($user, $householdId)->cookbook()->whereNull('archived_at')
            ->with('categories')->withAvg('ratings', 'rating')
            ->orderByDesc('ratings_avg_rating')->orderByDesc('cooked_count')->orderBy('id')->limit(200)->get()
            ->filter(fn (Recipe $recipe): bool => array_intersect(RecipeMeals::of($recipe), [...$meals, RecipeMeals::SIDE]) !== [])
            ->take(self::COOKBOOK_LIMIT)
            ->map(fn (Recipe $recipe): array => [
                'id' => $recipe->id,
                'title' => $recipe->title,
                'meals' => RecipeMeals::of($recipe),
                'servings' => $recipe->servings,
                'ingredients' => collect($recipe->scaledIngredients())->reject(fn (array $row): bool => $row['isSection'])->take(20)
                    ->map(fn (array $row): string => mb_substr(trim(preg_replace('/\s+/', ' ', $row['amount'].' '.$row['unit'].' '.$row['name']) ?? ''), 0, 60))->values()->all(),
            ])->values()->all();
    }

    /**
     * Days of the week (1 = Monday) whose evening is full, for the planner.
     *
     * @return list<int>
     */
    public static function busyDays(User $user, int $householdId, Carbon $weekStart): array
    {
        $dates = array_map(fn (int $offset): string => $weekStart->copy()->addDays($offset)->toDateString(), range(0, 6));

        return array_map(fn (string $date): int => Carbon::parse($date)->isoWeekday(), MealSuggestions::busyEvenings($user, $householdId, $dates));
    }

    /**
     * How many of the linked recipes were newly saved to the cookbook.
     *
     * @param  array<int, Recipe>  $recipes  from {@see self::createRecipes()}
     */
    public static function keptCount(array $recipes): int
    {
        return count(array_filter($recipes, fn (Recipe $recipe): bool => $recipe->wasRecentlyCreated && ! $recipe->isTemporary()));
    }

    /**
     * Recipes of the result that come from the cookbook; only ones the member may see.
     *
     * @param  array<string, mixed>  $result
     * @return Collection<int, Recipe>
     */
    private static function cookbookRecipes(User $user, int $householdId, array $result): Collection
    {
        $ids = array_filter(array_map(fn (array $data): int => (int) ($data['cookbook_id'] ?? 0), self::recipes($result)));

        return $ids === [] ? new Collection : Recipe::query()->visibleTo($user, $householdId)->cookbook()->whereKey($ids)->get()->keyBy('id');
    }

    /**
     * The result's recipe entries in their canonical order (empty-title entries removed), keyed by
     * the same index {@see self::createRecipes()} and {@see self::addToPlan()} use – so the UI can
     * offer a per-recipe "keep permanently" choice that lines up with the created recipes.
     *
     * @param  array<string, mixed>  $result
     * @return array<int, array<string, mixed>>
     */
    public static function plannedRecipes(array $result): array
    {
        return self::recipes($result);
    }

    /**
     * Canonical indexes of the result's recipes whose title already appears in `$existingTitles`
     * (trimmed, case-insensitive) – so the planner can ask before inserting a duplicate.
     *
     * @param  array<string, mixed>  $result
     * @param  array<int, string>  $existingTitles  titles already in the plan for the target week
     * @return array<int, array{index: int, title: string, day: int}>
     */
    public static function duplicatesAgainst(array $result, array $existingTitles): array
    {
        $normalised = array_map(self::normaliseTitle(...), $existingTitles);
        $duplicates = [];

        foreach (self::recipes($result) as $index => $data) {
            $title = trim((string) ($data['title'] ?? ''));

            if ($title !== '' && in_array(self::normaliseTitle($title), $normalised, true)) {
                $duplicates[] = ['index' => $index, 'title' => $title, 'day' => max(1, min(7, (int) ($data['day'] ?? 1)))];
            }
        }

        return $duplicates;
    }

    private static function normaliseTitle(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    /**
     * Adds the plan entries to the weekly meal plan, linking to a saved recipe where one was created.
     *
     * @param  array<string, mixed>  $result
     * @param  array<int, Recipe>  $savedRecipes  from {@see self::createRecipes()} (empty = plan by title only)
     * @param  array<int, int>  $skipIndexes  canonical indexes to leave out entirely (e.g. skipped duplicates)
     * @return int the number of entries created
     */
    public static function addToPlan(User $user, int $householdId, Carbon $weekStart, array $result, array $savedRecipes = [], array $skipIndexes = []): int
    {
        $count = 0;

        foreach (self::recipes($result) as $index => $data) {
            if (in_array($index, $skipIndexes, true)) {
                continue;
            }

            $day = max(1, min(7, (int) ($data['day'] ?? 1)));
            $mealType = in_array($data['meal_type'] ?? '', MealPlan::MEAL_TYPES, true) ? $data['meal_type'] : 'dinner';
            $recipe = $savedRecipes[$index] ?? null;

            MealPlan::create([
                'household_id' => $householdId,
                'created_by' => $user->id,
                'visibility' => $recipe?->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
                'date' => $weekStart->copy()->addDays($day - 1)->toDateString(),
                'meal_type' => $mealType,
                'recipe_id' => $recipe?->id,
                'title' => mb_substr((string) ($data['title'] ?? __('Meal')), 0, 500),
                'servings' => isset($data['servings']) ? (int) $data['servings'] : null,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Creates a shopping list from the consolidated ingredients of the result.
     *
     * @param  array<string, mixed>  $result
     */
    public static function createShoppingList(User $user, int $householdId, array $result, ?string $name = null): ShoppingList
    {
        $list = ShoppingList::create([
            'household_id' => $householdId,
            'created_by' => $user->id,
            'name' => mb_substr($name ?: __('Meal plan'), 0, 255),
            'icon' => '🍽️',
        ]);

        foreach (is_array($result['shopping_list'] ?? null) ? $result['shopping_list'] : [] as $item) {
            $itemName = trim((string) ($item['name'] ?? ''));

            if ($itemName === '') {
                continue;
            }

            $amount = trim((string) ($item['amount'] ?? ''));
            ShoppingLists::add($list, mb_substr($itemName, 0, 255), $amount !== '' ? mb_substr($amount, 0, 255) : null, $user->id);
        }

        return $list;
    }

    /**
     * The recipe attributes in the cookbook's format (ingredients as amount/unit/name rows).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function recipeAttributes(array $data, int $householdId, int $userId, ?Carbon $expiresAt = null): array
    {
        $ingredients = array_values(array_filter(array_map(function (mixed $ingredient): ?array {
            if (! is_array($ingredient) || trim((string) ($ingredient['name'] ?? '')) === '') {
                return null;
            }

            return ['amount' => trim((string) ($ingredient['amount'] ?? '')), 'unit' => '', 'name' => trim((string) $ingredient['name']), 'isSection' => false];
        }, is_array($data['ingredients'] ?? null) ? $data['ingredients'] : [])));

        $instructions = array_values(array_filter(array_map(
            fn ($step) => is_string($step) ? trim($step) : '',
            is_array($data['instructions'] ?? null) ? $data['instructions'] : [],
        ), fn (string $step) => $step !== ''));

        $difficulty = in_array($data['difficulty'] ?? '', Recipe::DIFFICULTIES, true) ? $data['difficulty'] : null;

        return [
            'household_id' => $householdId,
            'created_by' => $userId,
            'title' => mb_substr((string) ($data['title'] ?? __('Meal')), 0, 255),
            'description' => isset($data['description']) ? mb_substr((string) $data['description'], 0, 2000) : null,
            'ingredients' => $ingredients,
            'instructions' => $instructions,
            'servings' => isset($data['servings']) ? (int) $data['servings'] : null,
            'prep_time' => isset($data['prep_time']) ? (int) $data['prep_time'] : null,
            'cook_time' => isset($data['cook_time']) ? (int) $data['cook_time'] : null,
            'difficulty' => $difficulty,
            'nutrition' => isset($data['calories']) && $data['calories'] ? ['calories' => (int) $data['calories']] : null,
            'meal_types' => RecipeMeals::clean([$data['meal_type'] ?? '']) ?: null,
            'source_type' => 'ai',
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * The recipe entries of a result as an index-keyed list.
     *
     * @param  array<string, mixed>  $result
     * @return array<int, array<string, mixed>>
     */
    private static function recipes(array $result): array
    {
        return array_values(array_filter(
            is_array($result['recipes'] ?? null) ? $result['recipes'] : [],
            fn ($recipe) => is_array($recipe) && trim((string) ($recipe['title'] ?? '')) !== '',
        ));
    }
}
