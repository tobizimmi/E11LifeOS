<?php

namespace App\Support\Shopping;

use App\Models\ShoppingListEntry;
use App\Models\ShoppingStore;
use App\Support\ShoppingAisles;
use Illuminate\Support\Carbon;

/**
 * Learns the way through a store from ticking off: which section came before which. The order only
 * changes between two trips – never while somebody is shopping.
 */
class StoreRoute
{
    /** After this pause a shopping trip is over. */
    private const PAUSE_MINUTES = 90;

    /** Fewer sections say nothing about the way. */
    private const MIN_AISLES = 3;

    /** So many more trips one way than the other before two sections change places. */
    private const EVIDENCE = 2;

    private const MAX_COUNT = 20;

    /**
     * Notes a ticked-off item.
     */
    public static function record(ShoppingListEntry $entry): void
    {
        $store = ShoppingStore::whereHas('lists', fn ($lists) => $lists->whereKey($entry->shopping_list_id))->first();
        $aisle = (string) $entry->aisle;

        if (! $store || ! $store->learns || $aisle === ShoppingAisles::OTHER || ! array_key_exists($aisle, ShoppingAisles::all())) {
            return;
        }

        self::settle($store);
        $trip = $store->trip ?? [];
        $aisles = $trip['aisles'] ?? [];
        $store->update(['trip' => ['aisles' => in_array($aisle, $aisles, true) ? $aisles : [...$aisles, $aisle], 'last' => now()->toIso8601String()]]);
    }

    /**
     * Evaluates the last trip once it is over.
     */
    public static function settle(ShoppingStore $store): void
    {
        $trip = $store->trip;

        if (! $trip || ! isset($trip['last']) || Carbon::parse($trip['last'])->gt(now()->subMinutes(self::PAUSE_MINUTES))) {
            return;
        }

        $aisles = array_values(array_filter($trip['aisles'] ?? [], is_string(...)));
        $learned = $store->learned ?? [];

        if ($store->learns && count($aisles) >= self::MIN_AISLES) {
            foreach ($aisles as $index => $first) {
                foreach (array_slice($aisles, $index + 1) as $second) {
                    $learned[$first.'>'.$second] = min(self::MAX_COUNT, ($learned[$first.'>'.$second] ?? 0) + 1);
                }
            }
        }

        $store->learned = $learned ?: null;
        $store->trip = null;
        $store->aisle_order = $learned ? self::order($store->aisleOrder(), $learned) : $store->aisle_order;
        $store->save();
    }

    /**
     * Sections that were seen change places among themselves; all others keep theirs.
     *
     * @param  list<string>  $order
     * @param  array<string, int>  $learned
     * @return list<string>
     */
    public static function order(array $order, array $learned): array
    {
        $before = fn (string $a, string $b): bool => ($learned[$a.'>'.$b] ?? 0) - ($learned[$b.'>'.$a] ?? 0) >= self::EVIDENCE;
        $seen = array_values(array_filter($order, fn (string $aisle): bool => collect($learned)->keys()->contains(fn (string $pair): bool => in_array($aisle, explode('>', $pair), true))));
        /** @var list<string> $sorted */
        $sorted = [];

        // Insert each one before the first section it was clearly visited before.
        foreach ($seen as $aisle) {
            $position = count($sorted);

            foreach ($sorted as $index => $other) {
                if ($before($aisle, $other)) {
                    $position = $index;

                    break;
                }
            }

            array_splice($sorted, $position, 0, [$aisle]);
        }

        return array_map(function (string $aisle) use (&$sorted, $seen): string {
            return in_array($aisle, $seen, true) ? (string) array_shift($sorted) : $aisle;
        }, $order);
    }

    /**
     * The member put the sections in order by hand: that counts, learning starts afresh.
     */
    public static function forget(ShoppingStore $store): void
    {
        $store->update(['learned' => null, 'trip' => null]);
    }
}
