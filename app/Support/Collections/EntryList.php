<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\PropertyDisplay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Puts the entries of a collection in order: search in every field, sort by several columns,
 * group by a column, and nest entries under the one they belong to.
 */
class EntryList
{
    /** Columns a table can be grouped by. */
    public const GROUPABLE = [CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_CREATED_BY];

    /**
     * Entries with all the words in their title, notes, tags or fields (as they are shown).
     *
     * @param  Collection<int, Item>  $entries
     * @param  Collection<int, CollectionProperty>  $properties
     * @param  array<int, string>  $members
     * @return Collection<int, Item>
     */
    public static function search(Collection $entries, Collection $properties, string $query, array $members = []): Collection
    {
        $words = array_filter(preg_split('/\s+/u', mb_strtolower(trim($query))) ?: [], fn (string $word): bool => $word !== '');

        if ($words === []) {
            return $entries;
        }

        return $entries->filter(function (Item $entry) use ($properties, $members, $words): bool {
            $text = [$entry->title, $entry->body()];

            foreach ($entry->tags->pluck('name') as $tag) {
                $text[] = '#'.$tag;
            }

            foreach ($properties as $property) {
                $text[] = PropertyDisplay::format($property, $entry, $members)['text'] ?? '';
            }

            $text = mb_strtolower(implode("\n", $text));

            foreach ($words as $word) {
                if (! str_contains($text, $word)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Keeps well-formed sort steps for columns that exist, each column once.
     *
     * @param  array<int|string, mixed>  $sorts
     * @param  Collection<int, CollectionProperty>  $properties
     * @return list<array{column: string, direction: string}>
     */
    public static function sanitizeSorts(array $sorts, Collection $properties): array
    {
        $kept = [];

        foreach ($sorts as $sort) {
            $column = is_array($sort) ? (string) ($sort['column'] ?? '') : '';

            if ($column === 'title' || $properties->firstWhere('id', (int) $column) !== null) {
                $kept[$column] ??= ['column' => $column, 'direction' => ($sort['direction'] ?? '') === 'desc' ? 'desc' : 'asc'];
            }
        }

        return array_slice(array_values($kept), 0, 5);
    }

    /**
     * Sorts by the first step, ties by the next one. Empty values go last, whatever the direction.
     *
     * @param  Collection<int, Item>  $entries
     * @param  Collection<int, CollectionProperty>  $properties
     * @param  list<array{column: string, direction: string}>  $sorts
     * @return Collection<int, Item>
     */
    public static function sort(Collection $entries, Collection $properties, array $sorts): Collection
    {
        if ($sorts === []) {
            return $entries->values();
        }

        $keys = [];

        foreach ($sorts as $step => $sort) {
            $property = $sort['column'] === 'title' ? null : $properties->firstWhere('id', (int) $sort['column']);

            foreach ($entries as $entry) {
                $keys[$step][$entry->id] = self::sortKey($entry, $property, $properties);
            }
        }

        return $entries->sort(function (Item $a, Item $b) use ($sorts, $keys): int {
            foreach ($sorts as $step => $sort) {
                $left = $keys[$step][$a->id];
                $right = $keys[$step][$b->id];

                if ($left === null || $right === null) {
                    $order = ($left === null ? 1 : 0) <=> ($right === null ? 1 : 0);
                } else {
                    $order = is_string($left) && is_string($right) ? strnatcmp($left, $right) : $left <=> $right;
                    $order = $sort['direction'] === 'desc' ? -$order : $order;
                }

                if ($order !== 0) {
                    return $order;
                }
            }

            return 0;
        })->values();
    }

    /**
     * @param  Collection<int, CollectionProperty>  $columns
     */
    private static function sortKey(Item $entry, ?CollectionProperty $property, Collection $columns): string|int|float|null
    {
        if ($property === null) {
            $value = TitleColumn::value($entry);

            // What does not fit the kind of the column stands at the end, like an empty field.
            return is_string($value) ? self::plain($value) : $value;
        }

        if ($property->type === CollectionProperty::TYPE_LOOKUP) {
            $text = LookupResolver::forItem($property, $entry, $columns);

            return $text === null ? null : self::plain($text);
        }

        if ($property->isComputed() && ! $property->isAutomatic()) {
            $worked = ColumnSummary::value($property, $entry, $columns);

            return match (true) {
                $worked === null, $worked === '' => null,
                is_bool($worked) => (int) $worked,
                is_string($worked) => self::plain($worked),
                default => (float) $worked,
            };
        }

        $value = match ($property->type) {
            CollectionProperty::TYPE_DATE => $entry->propertyMoment($property),
            CollectionProperty::TYPE_CREATED_AT => $entry->created_at?->timestamp,
            CollectionProperty::TYPE_UPDATED_AT => $entry->updated_at?->timestamp,
            default => $entry->propertyValue($property),
        };

        if ($value === null || $value === '' || $value === [] || $value === false) {
            return null;
        }

        if ($property->hasOptions()) {
            $at = array_search((string) (is_array($value) ? $value[0] ?? '' : $value), array_column($property->selectOptions(), 'id'), true);

            return $at === false ? null : (int) $at;
        }

        return match (true) {
            is_array($value) => count($value),
            is_bool($value) => 1,
            is_string($value) => self::plain($value),
            is_int($value), is_float($value) => $value,
            default => null,
        };
    }

    /** "Äpfel" belongs next to "Apfel", not behind "Zebra". */
    private static function plain(string $text): string
    {
        return strtr(mb_strtolower($text), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e']);
    }

    /**
     * The entries by the values of a column, in the order of its options, names or dates.
     *
     * @param  Collection<int, Item>  $entries
     * @param  array<int, string>  $members
     * @return list<array{id: string, label: string, option: ?array{id: string, name: string, color: string}, entries: Collection<int, Item>}>
     */
    public static function groups(Collection $entries, CollectionProperty $property, array $members = []): array
    {
        $byKey = $entries->groupBy(fn (Item $entry): string => self::groupKey($entry, $property));
        $none = __('No :name', ['name' => $property->name]);

        $labels = match ($property->type) {
            CollectionProperty::TYPE_SELECT => collect($property->selectOptions())->mapWithKeys(fn (array $option) => [$option['id'] => $option['name']])->all(),
            CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CREATED_BY => $members,
            CollectionProperty::TYPE_CHECKBOX => ['1' => $property->name, '' => __('Not: :name', ['name' => $property->name])],
            CollectionProperty::TYPE_RATING => collect([5, 4, 3, 2, 1])->mapWithKeys(fn (int $stars) => [$stars => str_repeat('★', $stars)])->all(),
            default => $byKey->keys()->map(fn ($key): string => (string) $key)->filter(fn (string $key): bool => $key !== '')->sort()
                ->mapWithKeys(fn (string $key) => [$key => PropertyFormat::dateText(Carbon::createFromFormat('!Y-m-d', strlen($key) === 4 ? $key.'-01-01' : $key.'-01'), strlen($key) === 4 ? 'year' : 'month')])->all(),
        };
        $groups = [];

        foreach ($labels + ['' => $none] as $key => $label) {
            $own = $byKey->get((string) $key);

            if ($own !== null) {
                $groups[] = ['id' => (string) $key, 'label' => $label, 'option' => $property->hasOptions() ? $property->option((string) $key) : null, 'entries' => $own->values()];
            }
        }

        return $groups;
    }

    private static function groupKey(Item $entry, CollectionProperty $property): string
    {
        $value = $entry->propertyValue($property);

        return match ($property->type) {
            CollectionProperty::TYPE_SELECT => is_string($value) && $property->option($value) !== null ? $value : '',
            CollectionProperty::TYPE_CHECKBOX => $value ? '1' : '',
            CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT => is_string($value) ? substr($value, 0, PropertyFormat::precision($property) === 'year' ? 4 : 7) : '',
            default => is_scalar($value) ? (string) $value : '',
        };
    }

    /**
     * Every entry followed by the ones below it. An entry whose parent is not shown (filtered away,
     * private) stands on its own.
     *
     * @param  Collection<int, Item>  $entries
     * @return list<array{entry: Item, depth: int, above: list<int>, children: int}>
     */
    public static function tree(Collection $entries): array
    {
        $shown = $entries->keyBy('id');
        $children = $entries->filter(fn (Item $entry): bool => $entry->parent_id !== null && $shown->has($entry->parent_id))->groupBy('parent_id');
        $rows = [];
        $placed = [];

        $place = function (Item $entry, array $above) use (&$place, &$rows, &$placed, $children): void {
            if (isset($placed[$entry->id])) {
                return;
            }

            $placed[$entry->id] = true;
            $below = $children->get($entry->id) ?? new Collection;
            $rows[] = ['entry' => $entry, 'depth' => count($above), 'above' => $above, 'children' => $below->count()];

            foreach ($below as $child) {
                $place($child, [...$above, $entry->id]);
            }
        };

        foreach ($entries as $entry) {
            if ($entry->parent_id === null || ! $shown->has($entry->parent_id)) {
                $place($entry, []);
            }
        }

        // Entries that belong to each other in a circle would have no beginning: show them anyway.
        foreach ($entries as $entry) {
            $place($entry, []);
        }

        return $rows;
    }

    /**
     * Whether $entry may move below $parentId: same collection, and not below itself.
     */
    public static function mayBelongTo(Item $entry, Item $parent): bool
    {
        if ($entry->collection_id === null || $parent->collection_id !== $entry->collection_id) {
            return false;
        }

        $parents = Item::where('collection_id', $entry->collection_id)->whereNotNull('parent_id')->pluck('parent_id', 'id');

        for ($id = $parent->id, $steps = 0; $id !== null && $steps < 100; $steps++) {
            if ((int) $id === $entry->id) {
                return false;
            }

            $id = $parents->get($id);
        }

        return true;
    }
}
