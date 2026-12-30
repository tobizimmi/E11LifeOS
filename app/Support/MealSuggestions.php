<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Suggests recipes for a week: favorites and well-rated recipes first, preferring what can
 * be cooked from the pantry (especially food that expires soon) and avoiding recipes that
 * were planned recently.
 */
class MealSuggestions
{
    private const EVENING_FROM = '16:00';

    private const EVENING_UNTIL = '21:00';

    /**
     * One recipe per date, never the same twice; $exclude keeps recipes out (e.g. "another one").
     * Dinners keep to the household's fixed patterns as far as the cookbook allows ({@see MealRules}).
     *
     * @param  array<int, string>  $dates
     * @param  array<int, int>  $exclude
     * @param  list<string>  $busy  dates with a full evening: something quick then
     * @param  ?string  $mealType  only recipes that suit this meal (see {@see RecipeMeals})
     * @return array<string, array{recipe: Recipe, reasons: list<string>}>
     */
    public static function forDates(User $user, int $householdId, array $dates, array $exclude = [], ?string $mealType = null, array $busy = []): array
    {
        $pantry = self::pantry($user, $householdId);
        $recentlyPlanned = MealPlan::query()->visibleTo($user, $householdId)->whereNotNull('recipe_id')
            ->whereDate('date', '>=', today()->subDays(14)->toDateString())->pluck('recipe_id')->all();

        $candidates = Recipe::query()->visibleTo($user, $householdId)->cookbook()->whereNull('archived_at')
            ->whereNotIn('id', $exclude)
            ->with(['categories', 'favoritedBy' => fn ($query) => $query->whereKey($user->id)])
            ->withAvg('ratings', 'rating')
            ->get()
            ->filter(fn (Recipe $recipe): bool => $mealType === null ? RecipeMeals::of($recipe) !== [RecipeMeals::SIDE] : RecipeMeals::suits($recipe, $mealType))
            ->map(fn (Recipe $recipe) => ['recipe' => $recipe] + self::score($recipe, $pantry, $recentlyPlanned))
            ->sortByDesc('score')
            ->values();

        $suggestions = [];
        $rules = in_array($mealType, [null, 'dinner'], true) ? MealRules::of($householdId) : new MealRules;
        $veggieLeft = self::veggieLeft($user, $householdId, $dates, $rules);

        // Days with a fixed pattern choose first, so Friday's pizza is not gone by Tuesday.
        $order = collect($dates)->sortBy(fn (string $date): int => $rules->wordFor($date) === null ? 1 : 0)->values();

        foreach ($order as $index => $date) {
            // A little randomness among the best ten keeps the plan varied.
            $full = in_array($date, $busy, true);
            $ranked = $full ? $candidates->map(fn (array $row): array => ['score' => $row['score'] + self::quickness($row['recipe'])] + $row)->sortByDesc('score')->values() : $candidates;
            $week = Carbon::parse($date)->format('o-W');
            $word = $rules->wordFor($date);
            $wish = $word === null ? collect() : $ranked->filter(fn (array $row): bool => MealRules::fits($row['recipe'], $word))->values();
            $veggieDays = $order->slice($index)->filter(fn (string $other): bool => Carbon::parse($other)->format('o-W') === $week)->count();
            $reason = null;

            if ($wish->isNotEmpty()) {
                [$ranked, $reason] = [$wish, '📌 '.Carbon::parse($date)->translatedFormat('l').': '.$word];
            } elseif (($veggieLeft[$week] ?? 0) > 0 && $veggieLeft[$week] >= $veggieDays && ($veggie = $ranked->filter(fn (array $row): bool => MealRules::isVeggie($row['recipe']))->values())->isNotEmpty()) {
                [$ranked, $reason] = [$veggie, '🥦 '.__('vegetarian')];
            }

            $pick = $ranked->take(10)->shuffle()->sortByDesc(fn (array $row) => $row['score'] + mt_rand(0, 150) / 100)->first();

            if (! $pick) {
                break;
            }

            $suggestions[$date] = ['recipe' => $pick['recipe'], 'reasons' => [...($reason !== null ? [$reason] : []), ...($full && self::quickness($pick['recipe']) > 0 ? ['⚡ '.__('quick, the evening is full')] : []), ...$pick['reasons']]];

            if (isset($veggieLeft[$week]) && MealRules::isVeggie($pick['recipe'])) {
                $veggieLeft[$week]--;
            }

            $candidates = $candidates->reject(fn (array $row) => $row['recipe']->is($pick['recipe']))->values();
        }

        return array_replace(array_intersect_key(array_flip($dates), $suggestions), $suggestions);
    }

    /**
     * How many vegetarian dinners each week of the dates still needs, after what is planned already.
     *
     * @param  array<int, string>  $dates
     * @return array<string, int> ISO week => count
     */
    private static function veggieLeft(User $user, int $householdId, array $dates, MealRules $rules): array
    {
        if ($rules->veggie === 0) {
            return [];
        }

        return collect($dates)->mapWithKeys(fn (string $date): array => [Carbon::parse($date)->format('o-W') => Carbon::parse($date)->startOfWeek()])
            ->map(fn (Carbon $monday): int => max(0, $rules->veggie - MealPlan::query()->visibleTo($user, $householdId)->where('meal_type', 'dinner')
                ->whereDate('date', '>=', $monday->toDateString())->whereDate('date', '<=', $monday->copy()->addDays(6)->toDateString())->with('recipe.categories')->get()
                ->filter(fn (MealPlan $entry): bool => $entry->recipe instanceof Recipe && MealRules::isVeggie($entry->recipe))->count()))->all();
    }

    /**
     * Days with an appointment in the evening, when there is little time to cook.
     *
     * @param  list<string>  $dates
     * @return list<string>
     */
    public static function busyEvenings(User $user, int $householdId, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $sources = array_values(array_diff(array_keys(CalendarEvents::sources($user)), [CalendarEvents::TASKS, CalendarEvents::MEALS, CalendarEvents::PORTFOLIO]));
        $events = CalendarEvents::between($user, $householdId, Carbon::parse(min($dates)), Carbon::parse(max($dates)), $sources);

        return array_values(array_intersect($dates, array_column(array_filter($events, fn (array $event): bool => $event['time'] !== null && $event['time'] >= self::EVENING_FROM && $event['time'] < self::EVENING_UNTIL), 'date')));
    }

    /**
     * Bonus for a recipe that is done in half an hour, a penalty for a long one.
     */
    private static function quickness(Recipe $recipe): float
    {
        $minutes = $recipe->totalTime();

        return match (true) {
            $minutes === null => 0.0,
            $minutes <= 30 => 4.0,
            $minutes <= 45 => 0.0,
            default => -6.0,
        };
    }

    /**
     * Names of the pantry items in stock (lower case) and those expiring within 5 days.
     *
     * @return array{stock: array<int, string>, expiring: array<int, string>}
     */
    public static function pantry(User $user, int $householdId): array
    {
        $stock = [];
        $expiring = [];
        $soon = today()->addDays(5)->toDateString();

        Collection::query()->visibleTo($user, $householdId)->where(fn ($query) => $query->whereNull('system_key')->orWhere('system_key', Pantry::SYSTEM_KEY))->with('properties')->get()
            ->each(function (Collection $collection) use ($user, $soon, &$stock, &$expiring) {
                $bestBefore = self::property($collection, 'Best before');
                $quantity = self::property($collection, 'Quantity');
                $reserve = $collection->systemProperty('reserve');

                if (! $bestBefore && ! self::property($collection, 'Minimum stock')) {
                    return;
                }

                Item::query()->forHousehold($collection->household_id)->visibleTo($user)->where('collection_id', $collection->id)->where('done', false)->get()
                    ->each(function (Item $entry) use ($bestBefore, $quantity, $reserve, $soon, &$stock, &$expiring) {
                        $amount = $quantity ? $entry->propertyValue($quantity) : null;

                        if (is_numeric($amount) && (float) $amount <= 0) {
                            return;
                        }

                        // What is put aside for emergencies is not for the meal plan.
                        if ($reserve && $entry->propertyValue($reserve) === Pantry::RESERVE_CRISIS) {
                            return;
                        }

                        $name = mb_strtolower(trim($entry->title));
                        $stock[] = $name;
                        $date = $bestBefore ? (string) $entry->propertyValue($bestBefore) : '';

                        if ($date !== '' && $date >= today()->toDateString() && $date <= $soon) {
                            $expiring[] = $name;
                        }
                    });
            });

        return ['stock' => array_values(array_unique(array_filter($stock))), 'expiring' => array_values(array_unique($expiring))];
    }

    /**
     * Whether an ingredient is (probably) in the pantry.
     *
     * @param  array<int, string>  $stock
     */
    public static function inStock(string $ingredient, array $stock): bool
    {
        $ingredient = mb_strtolower($ingredient);

        return collect($stock)->contains(fn (string $item) => str_contains($ingredient, $item) || str_contains($item, $ingredient));
    }

    /**
     * @param  array{stock: array<int, string>, expiring: array<int, string>}  $pantry
     * @param  array<int, int>  $recentlyPlanned
     * @return array{score: float, reasons: list<string>}
     */
    private static function score(Recipe $recipe, array $pantry, array $recentlyPlanned): array
    {
        $score = 0.0;
        $reasons = [];
        $ingredients = collect($recipe->scaledIngredients())->reject(fn (array $ingredient) => $ingredient['isSection'])->pluck('name');

        if ($recipe->favoritedBy->isNotEmpty()) {
            $score += 3;
            $reasons[] = '♥ '.__('Favorite');
        }

        if ($recipe->ratings_avg_rating !== null) {
            $score += ((float) $recipe->ratings_avg_rating - 3) * 0.8;

            if ((float) $recipe->ratings_avg_rating >= 4) {
                $reasons[] = '★ '.number_format((float) $recipe->ratings_avg_rating, 1, ',', '');
            }
        }

        $inStock = $ingredients->filter(fn (string $name) => self::inStock($name, $pantry['stock']));

        if ($ingredients->isNotEmpty() && $inStock->isNotEmpty()) {
            $score += 3 * $inStock->count() / $ingredients->count();
            $reasons[] = '🧺 '.trans_choice(':count ingredient in stock|:count ingredients in stock', $inStock->count());
        }

        $expiring = $ingredients->filter(fn (string $name) => self::inStock($name, $pantry['expiring']));

        if ($expiring->isNotEmpty()) {
            $score += 2.5;
            $reasons[] = '⏳ '.__('uses :items', ['items' => $expiring->take(2)->implode(', ')]);
        }

        if (in_array($recipe->id, $recentlyPlanned, true)) {
            $score -= 5;
        }

        $score += min(1.5, log(1 + (int) $recipe->cooked_count) / 2);

        return ['score' => $score, 'reasons' => $reasons];
    }

    private static function property(Collection $collection, string $name): ?CollectionProperty
    {
        $names = [mb_strtolower($name), mb_strtolower(__($name))];

        return $collection->properties->first(fn (CollectionProperty $property) => in_array(mb_strtolower($property->name), $names, true));
    }
}
