<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Observers\ItemObserver;

/**
 * Numbers the entries that were there before their collection got a column with running numbers.
 * New entries get theirs in {@see ItemObserver}.
 */
class AutoNumbers
{
    public static function fill(CollectionProperty $column): void
    {
        if ($column->type !== CollectionProperty::TYPE_AUTO_NUMBER) {
            return;
        }

        $next = 1;

        foreach (Item::where('collection_id', $column->collection_id)->lazyById(200) as $item) {
            $item->setPropertyValue($column, $next++);
            $item->timestamps = false;
            $item->saveQuietly();
        }

        $column->update(['options' => [...($column->options ?? []), 'next' => $next]]);
    }
}
