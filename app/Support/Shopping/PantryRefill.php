<?php

namespace App\Support\Shopping;

use App\Models\Item;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\IngredientUnits;
use App\Support\Pantry;
use Illuminate\Support\Facades\Auth;

/**
 * Lists that fill the pantry: what is ticked off in the shop is in stock at home. Ticked by mistake, it is
 * taken out again.
 */
class PantryRefill
{
    /** Without a number on the list one piece was bought. */
    private const PIECE = 1.0;

    public static function put(ShoppingListEntry $entry): void
    {
        $user = self::buyer($entry);

        if (! $entry->list?->to_pantry || $entry->pantry_item_id !== null || $user === null) {
            return;
        }

        [$amount, $unit] = IngredientUnits::split($entry->quantity);
        $unit = $amount === null ? '' : IngredientUnits::normalize($unit);
        $amount ??= self::PIECE;
        $key = IngredientUnits::nameKey($entry->label);
        $there = Pantry::stock($user, $entry->household_id)->first(fn (array $stock): bool => $stock['key'] === $key);

        if ($there !== null) {
            $amount = self::inUnit($amount, $unit, $there['unit']);

            // "2 packs" say nothing about a stock in grams: better no change than a wrong number.
            if ($amount === null) {
                return;
            }

            Pantry::adjust($there['item'], $amount);
            self::remember($entry, $there['item'], $amount, false);

            return;
        }

        $item = Pantry::add($user, $entry->household_id, [
            'name' => $entry->label, 'kind' => $entry->aisle === 'household' ? Pantry::KIND_SUPPLIES : Pantry::KIND_FOOD,
            'quantity' => $amount, 'unit' => $unit, 'minimum' => null, 'place' => '', 'best_before' => null,
        ]);
        self::remember($entry, $item, $amount, true);
    }

    public static function takeBack(ShoppingListEntry $entry): void
    {
        $item = $entry->pantry_item_id !== null ? Item::where('household_id', $entry->household_id)->find($entry->pantry_item_id) : null;

        if ($item) {
            $left = Pantry::adjust($item, -(float) $entry->pantry_added);

            if ($left <= 0 && $entry->pantry_new) {
                $item->delete();
            }
        }

        self::forget($entry);
    }

    /**
     * The entry goes back on the list for the next time; what was bought stays at home.
     */
    public static function forget(ShoppingListEntry $entry): void
    {
        if ($entry->pantry_item_id !== null) {
            $entry->forceFill(['pantry_item_id' => null, 'pantry_added' => null, 'pantry_new' => false])->saveQuietly();
        }
    }

    private static function remember(ShoppingListEntry $entry, Item $item, float $amount, bool $isNew): void
    {
        $entry->forceFill(['pantry_item_id' => $item->id, 'pantry_added' => $amount, 'pantry_new' => $isNew])->saveQuietly();
    }

    private static function inUnit(float $amount, string $from, string $to): ?float
    {
        if ($from === $to) {
            return $amount;
        }

        if (IngredientUnits::family($from) !== IngredientUnits::family($to)) {
            return null;
        }

        $one = (float) IngredientUnits::toBase(1, $to);

        return $one > 0 ? round((float) IngredientUnits::toBase($amount, $from) / $one, 3) : null;
    }

    /**
     * Who is shopping; on a shared link without an account whoever put it on the list.
     */
    private static function buyer(ShoppingListEntry $entry): ?User
    {
        foreach ([Auth::user(), $entry->creator, $entry->list?->creator] as $user) {
            if ($user instanceof User && $user->householdMemberships()->where('household_id', $entry->household_id)->exists()) {
                return $user;
            }
        }

        return null;
    }
}
