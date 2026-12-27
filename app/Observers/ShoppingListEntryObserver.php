<?php

namespace App\Observers;

use App\Events\HouseholdItemsChanged;
use App\Models\ShoppingListEntry;
use App\Support\Shopping\PantryRefill;
use App\Support\Shopping\ShoppingTrip;
use App\Support\Shopping\StoreRoute;
use App\Support\ShoppingLists;
use Throwable;

class ShoppingListEntryObserver
{
    public function created(ShoppingListEntry $entry): void
    {
        $this->broadcast($entry);
    }

    public function updated(ShoppingListEntry $entry): void
    {
        // Ticking an item off counts as buying it (for "bought often") – a failure here
        // must never block the actual checkbox toggle.
        if ($entry->wasChanged('checked') && $entry->checked) {
            try {
                ShoppingLists::recordPurchase($entry);
                StoreRoute::record($entry);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($entry->wasChanged('checked') && $entry->list) {
            rescue(fn () => match (true) {
                $entry->checked => PantryRefill::put($entry),
                ShoppingTrip::isRefilling() => PantryRefill::forget($entry),
                default => PantryRefill::takeBack($entry),
            });
            rescue(fn () => $entry->checked ? ShoppingTrip::finishIfEmpty($entry->list) : ShoppingTrip::goOn($entry->list));
        }

        $this->broadcast($entry);
    }

    public function deleted(ShoppingListEntry $entry): void
    {
        if (! $entry->checked && $entry->list) {
            rescue(fn () => ShoppingTrip::finishIfEmpty($entry->list));
        }

        $this->broadcast($entry);
    }

    private function broadcast(ShoppingListEntry $entry): void
    {
        HouseholdItemsChanged::dispatch($entry->household_id, 'shopping');
    }
}
