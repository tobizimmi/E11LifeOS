<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\EntryFilters;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Colours entries by rule, e.g. "Bis is overdue → red". A rule is a filter with a colour; the first
 * one that fits wins.
 */
class ColorRules
{
    private const MAX = 10;

    /**
     * Keeps rules whose column and condition exist.
     *
     * @param  array<int|string, mixed>  $rules
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return list<array{property: string, operator: string, value: string, color: string}>
     */
    public static function sanitize(array $rules, SupportCollection $properties): array
    {
        $kept = [];

        foreach ($rules as $rule) {
            $filter = EntryFilters::sanitize([$rule], $properties)[0] ?? null;

            if ($filter !== null && count($kept) < self::MAX) {
                $color = is_array($rule) ? ($rule['color'] ?? null) : null;
                unset($filter['group']);
                $kept[] = [...$filter, 'color' => in_array($color, CollectionProperty::COLORS, true) ? $color : 'red'];
            }
        }

        return $kept;
    }

    /**
     * @return list<array{property: string, operator: string, value: string, color: string}>
     */
    public static function of(Collection $collection): array
    {
        /** @var SupportCollection<int, CollectionProperty> $properties */
        $properties = CollectionProperty::where('collection_id', $collection->id)->get()->toBase();

        return self::sanitize($collection->color_rules ?? [], $properties);
    }

    /**
     * The colour of each entry a rule fits, by entry id.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @param  array<int|string, mixed>  $rules
     * @return array<int, string>
     */
    public static function colors(SupportCollection $entries, SupportCollection $properties, array $rules, int $userId): array
    {
        $colors = [];

        foreach (self::sanitize($rules, $properties) as $rule) {
            // A rule still waiting for its value would otherwise colour everything.
            if (EntryFilters::needsValue($rule['operator']) && trim($rule['value']) === '') {
                continue;
            }

            foreach (EntryFilters::apply($entries, [$rule], $properties, $userId) as $entry) {
                $colors[$entry->id] ??= $rule['color'];
            }
        }

        return $colors;
    }
}
