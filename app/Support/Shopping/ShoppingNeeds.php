<?php

namespace App\Support\Shopping;

use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\Addons;
use App\Support\IngredientAmount;
use App\Support\IngredientUnits;
use App\Support\Pantry;
use App\Support\ShoppingIngredients;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What is probably missing on the shopping list: supplies that run low, ingredients of the meals planned
 * for the next days, and what the household buys regularly and is due again.
 *
 * @phpstan-type Need array{label: string, quantity: ?string, reason: string}
 */
class ShoppingNeeds
{
    private const DAYS = 7;

    private const MAX = 12;

    /** Bought this recently: for the meals of these days it is there. */
    private const FRESH_DAYS = 4;

    /** From this many purchases on there is a rhythm. */
    private const RHYTHM_FROM = 4;

    /** Nobody buys these for a single meal. */
    private const STAPLES = ['wasser', 'leitungswasser', 'salz', 'pfeffer', 'water', 'salt', 'pepper'];

    /**
     * Only for the standard list of the member, which is the one for groceries.
     *
     * @return list<Need>
     */
    public static function for(User $user, ShoppingList $list): array
    {
        $householdId = $list->household_id;

        // Pantry, meals and habits are those of the own household: not for a list of others.
        if ($user->currentHousehold()?->id !== $householdId || $list->id !== MyLists::ownStandard($user, $householdId)->id) {
            return [];
        }

        $skip = ShoppingListEntry::where('household_id', $householdId)->where('checked', false)->pluck('label')
            ->map(fn (string $label): string => IngredientUnits::nameKey($label))->merge(array_keys(self::dismissed($user, $householdId)))->flip()->all();
        $needs = [];

        foreach ([...self::low($user, $householdId), ...self::meals($user, $householdId), ...self::regular($householdId)] as $need) {
            $key = IngredientUnits::nameKey($need['label']);

            if ($key !== '' && ! isset($skip[$key])) {
                $skip[$key] = true;
                $needs[] = $need;
            }
        }

        return array_slice($needs, 0, self::MAX);
    }

    /**
     * "Not needed": stays away for a week, only for this member.
     */
    public static function dismiss(User $user, int $householdId, string $label): void
    {
        $until = now()->addDays(self::DAYS);
        Cache::put(self::cacheKey($user, $householdId), [IngredientUnits::nameKey($label) => $until->timestamp] + self::dismissed($user, $householdId), $until);
    }

    /**
     * @return array<string, int>
     */
    private static function dismissed(User $user, int $householdId): array
    {
        return array_filter(Cache::get(self::cacheKey($user, $householdId), []), fn (int $until): bool => $until > now()->timestamp);
    }

    private static function cacheKey(User $user, int $householdId): string
    {
        return 'shopping:needs:'.$householdId.':'.$user->id;
    }

    /**
     * @return list<Need>
     */
    private static function low(User $user, int $householdId): array
    {
        return array_values(Pantry::inventory($user, $householdId)->where('low', true)->map(function (array $entry): array {
            $missing = (float) $entry['minimum'] - (float) $entry['quantity'];

            return [
                'label' => $entry['name'],
                'quantity' => $missing > 0 ? trim(IngredientAmount::format($missing).' '.$entry['unit']) : null,
                'reason' => __('Supply runs low'),
            ];
        })->all());
    }

    /**
     * @return list<Need>
     */
    private static function meals(User $user, int $householdId): array
    {
        if (! $user->canUseAddon(Addons::RECIPES)) {
            return [];
        }

        $meals = MealPlan::query()->visibleTo($user, $householdId)->with('recipe')->whereNotNull('recipe_id')
            ->whereDate('date', '>=', today()->toDateString())->whereDate('date', '<', today()->addDays(self::DAYS)->toDateString())->orderBy('date')->get();
        $lines = [];

        foreach (MealPlan::withVisibleRecipes($meals, $user, $householdId) as $meal) {
            if (! $meal->recipe instanceof Recipe) {
                continue;
            }

            foreach ($meal->recipe->scaledIngredients($meal->servings) as $ingredient) {
                if (! $ingredient['isSection']) {
                    $lines[] = $ingredient + ['recipe' => $meal->recipe->title];
                }
            }
        }

        if ($lines === []) {
            return [];
        }

        $stock = Pantry::stock($user, $householdId);
        $fresh = DB::table('shopping_item_stats')->where('household_id', $householdId)->where('last_bought_at', '>=', now()->subDays(self::FRESH_DAYS))->pluck('label')
            ->map(fn (mixed $label): string => IngredientUnits::nameKey((string) $label))->flip();
        $needs = [];

        foreach (ShoppingIngredients::combine($lines) as $ingredient) {
            $key = IngredientUnits::nameKey($ingredient['name']);
            $there = Pantry::match($stock, $ingredient['name']);

            if (! in_array($key, self::STAPLES, true) && ! $fresh->has($key) && ($there === null || $there['quantity'] === 0.0)) {
                $needs[] = ['label' => $ingredient['name'], 'quantity' => $ingredient['quantity'] !== '' ? $ingredient['quantity'] : null, 'reason' => __('For :meal', ['meal' => implode(', ', $ingredient['recipes'])])];
            }
        }

        return $needs;
    }

    /**
     * Bought again and again at about the same distance, and that time is over.
     *
     * @return list<Need>
     */
    private static function regular(int $householdId): array
    {
        $needs = [];

        foreach (DB::table('shopping_item_stats')->where('household_id', $householdId)->where('count', '>=', self::RHYTHM_FROM)->whereNotNull('last_bought_at')->orderByDesc('count')->limit(100)->get() as $row) {
            $last = Carbon::parse($row->last_bought_at);
            $every = Carbon::parse($row->created_at)->diffInDays($last) / ($row->count - 1);
            $since = $last->diffInDays(now());

            // More than three times as long ago: no longer bought.
            if ($every >= 2 && $since >= $every && $since <= $every * 3) {
                $days = (int) round($every);
                $needs[] = ['label' => (string) $row->label, 'quantity' => $row->quantity, 'reason' => trans_choice('Usually every :count day|Usually every :count days', $days)];
            }
        }

        return $needs;
    }
}
