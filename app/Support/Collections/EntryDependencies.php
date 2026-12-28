<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\Links;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * "First the tiles, then the kitchen": entries that wait for others, by a relation column to the same
 * collection. An entry may begin on the day after everything it waits for is over.
 */
class EntryDependencies
{
    /**
     * Relation columns that can say what an entry waits for.
     *
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return SupportCollection<int, CollectionProperty>
     */
    public static function columns(SupportCollection $properties): SupportCollection
    {
        return $properties->filter(function (CollectionProperty $property): bool {
            $target = (string) data_get($property->options, 'target', '');

            return $property->type === CollectionProperty::TYPE_RELATION && in_array($target, ['', 'collection:'.$property->collection_id], true);
        })->values();
    }

    /**
     * What each entry waits for, as far as it is among the entries.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @return array<int, list<int>>
     */
    public static function of(SupportCollection $entries, CollectionProperty $relation): array
    {
        $known = $entries->pluck('id')->flip();
        $waits = [];

        foreach ($entries as $entry) {
            foreach ((array) $entry->propertyValue($relation) as $key) {
                $ref = Links::parseKey($key);

                if ($ref !== null && $ref[0] === Links::ITEM && $ref[1] !== $entry->id && $known->has($ref[1])) {
                    $waits[$entry->id][] = $ref[1];
                }
            }
        }

        return $waits;
    }

    /**
     * Entries that begin before what they wait for is over.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @param  array<int, list<int>>  $waits
     * @return list<int>
     */
    public static function tooEarly(SupportCollection $entries, array $waits, CollectionProperty $start, ?CollectionProperty $end): array
    {
        $byId = $entries->keyBy('id');
        $early = [];

        foreach ($waits as $id => $before) {
            $entry = $byId->get($id);
            $from = $entry ? self::day($entry->propertyValue($start)) : null;
            $ready = $from ? self::ready($byId, $before, $start, $end) : null;

            if ($ready !== null && $from < $ready) {
                $early[] = $id;
            }
        }

        return $early;
    }

    /**
     * Moves entries that are too early, and what waits for them, just as far as needed; how long they
     * take stays the same.
     *
     * @param  SupportCollection<int, Item>  $entries  that the member may change
     * @return int how many were moved
     */
    public static function settle(SupportCollection $entries, CollectionProperty $relation, CollectionProperty $start, ?CollectionProperty $end): int
    {
        $waits = self::of($entries, $relation);
        $byId = $entries->keyBy('id');
        $moved = [];

        // Each round settles at least one step of the chain; entries that wait for each other end it.
        for ($round = 0; $round <= $entries->count(); $round++) {
            $early = self::tooEarly($entries, $waits, $start, $end);

            if ($early === []) {
                break;
            }

            if ($round === $entries->count()) {
                return 0;
            }

            foreach ($early as $id) {
                $entry = $byId->get($id);
                $from = $entry ? self::day($entry->propertyValue($start)) : null;
                $ready = self::ready($byId, $waits[$id], $start, $end);

                if (! $entry instanceof Item || $from === null || $ready === null || $from >= $ready) {
                    continue;
                }

                $days = (int) Carbon::parse($from)->diffInDays(Carbon::parse($ready), false);
                // The end of a period moves along by itself.
                $entry->setPropertyValue($start, $ready);

                if ($end !== null && ($until = self::day($entry->propertyValue($end))) !== null) {
                    $entry->setPropertyValue($end, Carbon::parse($until)->addDays($days)->toDateString());
                }

                $moved[$id] = $entry;
            }
        }

        foreach ($moved as $entry) {
            $entry->save();
        }

        return count($moved);
    }

    /**
     * The first day an entry may begin; null while nothing it waits for has a date.
     *
     * @param  SupportCollection<int, Item>  $byId
     * @param  list<int>  $before
     */
    private static function ready(SupportCollection $byId, array $before, CollectionProperty $start, ?CollectionProperty $end): ?string
    {
        $last = null;

        foreach ($before as $id) {
            $entry = $byId->get($id);

            if ($entry instanceof Item) {
                $over = max((string) self::day($entry->propertyValue($start)), (string) self::day($end !== null ? $entry->propertyValue($end) : $entry->propertyEnd($start)));
                $last = max((string) $last, $over);
            }
        }

        return $last === null || $last === '' ? null : Carbon::parse($last)->addDay()->toDateString();
    }

    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match) === 1 ? $match[0] : null;
    }
}
