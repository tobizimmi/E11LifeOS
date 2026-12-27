<?php

namespace App\Support\Shopping;

use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\IngredientUnits;
use App\Support\ProductLookup;
use App\Support\ShoppingLists;

/**
 * Scanning one product after the other onto a shopping list: each scan is one piece, the same product
 * again makes it two. What nobody knows is named once and known to the household from then on.
 */
class ShoppingScan
{
    public const ADDED = 'added';

    public const UNKNOWN = 'unknown';

    public const INVALID = 'invalid';

    /**
     * @param  string  $scanned  what the camera read: a barcode, or a QR code with a product number in it
     * @return array{status: string, code: ?string, entry: ?ShoppingListEntry}
     */
    public static function add(User $user, ShoppingList $list, string $scanned): array
    {
        $code = ProductLookup::barcodeFrom($scanned);

        if ($code === null) {
            return ['status' => self::INVALID, 'code' => null, 'entry' => null];
        }

        $product = app(ProductLookup::class)->byBarcode($code, $list->household_id);

        return $product === null
            ? ['status' => self::UNKNOWN, 'code' => $code, 'entry' => null]
            : ['status' => self::ADDED, 'code' => $code, 'entry' => self::put($user, $list, $product['name'], $product['quantity'])];
    }

    /**
     * Names a product nobody knew and puts it on the list.
     */
    public static function name(User $user, ShoppingList $list, string $code, string $name): ShoppingListEntry
    {
        ProductLookup::remember($list->household_id, $code, $name);

        return self::put($user, $list, $name, '');
    }

    /**
     * One piece less; the last one takes the entry off the list (null).
     */
    public static function less(ShoppingListEntry $entry): ?ShoppingListEntry
    {
        [$pieces, $size] = self::pieces($entry->quantity);

        if ($pieces <= 1) {
            $entry->delete();

            return null;
        }

        $entry->update(['quantity' => self::quantity($pieces - 1, $size)]);

        return $entry;
    }

    public static function more(ShoppingListEntry $entry): ShoppingListEntry
    {
        [$pieces, $size] = self::pieces($entry->quantity);
        $entry->update(['quantity' => self::quantity($pieces + 1, $size)]);

        return $entry;
    }

    private static function put(User $user, ShoppingList $list, string $name, string $size): ShoppingListEntry
    {
        $key = IngredientUnits::nameKey($name);
        $entry = $list->entries()->where('checked', false)->get()->first(fn (ShoppingListEntry $entry): bool => IngredientUnits::nameKey($entry->label) === $key);

        return $entry ? self::more($entry) : ShoppingLists::add($list, $name, $size, $user->id);
    }

    /**
     * "2 × 500 g" → [2, "500 g"], "3" → [3, ""], "500 g" → [1, "500 g"].
     *
     * @return array{0: int, 1: string}
     */
    private static function pieces(?string $quantity): array
    {
        $quantity = trim((string) $quantity);

        return match (true) {
            preg_match('/^(\d{1,3})\s*[×x]\s*(.+)$/u', $quantity, $match) === 1 => [(int) $match[1], $match[2]],
            preg_match('/^\d{1,3}$/', $quantity) === 1 => [(int) $quantity, ''],
            default => [1, $quantity],
        };
    }

    private static function quantity(int $pieces, string $size): ?string
    {
        return match (true) {
            $size === '' => $pieces > 1 ? (string) $pieces : null,
            default => $pieces > 1 ? mb_substr($pieces.' × '.$size, 0, 255) : $size,
        };
    }
}
