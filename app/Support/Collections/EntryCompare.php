<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\Space;
use App\Models\User;
use App\Support\Links;
use App\Support\PropertyDisplay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Puts things next to each other: two columns of a collection, a few of its entries, or two whole
 * collections (matched by a column, e.g. the title). Only reads, and only what the member may see.
 *
 * @phpstan-type Cell array{text: string, value: float|string|null}
 */
class EntryCompare
{
    public const MODES = ['columns', 'entries', 'collections'];

    public const MOST_ENTRIES = 5;

    /** @var array<int, string>|null */
    private ?array $members = null;

    /** @var array<string, array<string, mixed>> */
    private array $nodes = [];

    public function __construct(private readonly User $user, private readonly int $householdId) {}

    /**
     * The columns that can be compared, "title" first.
     *
     * @return array<int|string, string>
     */
    public static function columns(Collection $collection): array
    {
        $columns = ['title' => $collection->titleName()];

        foreach (self::properties($collection) as $property) {
            $columns[$property->id] = $property->name;
        }

        return $columns;
    }

    /**
     * Two columns of every entry with the difference (second minus first): numbers also in percent, dates in days.
     *
     * @return array{rows: list<array{id: int, title: string, a: string, b: string, difference: ?string, percent: ?string, direction: int, same: bool}>, same: int, different: int, total: ?array{a: string, b: string, difference: string, percent: ?string}}
     */
    public function byColumns(Collection $collection, string $first, string $second): array
    {
        [$left, $right] = [self::column($collection, $first), self::column($collection, $second)];
        $rows = [];
        $sums = [0.0, 0.0];
        $numbers = 0;
        $show = fn (float $number): string => PropertyFormat::number(in_array($right->type, [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP], true) ? $right : new CollectionProperty(['name' => '', 'type' => CollectionProperty::TYPE_NUMBER]), $number);

        foreach ($this->entries($collection) as $entry) {
            [$a, $b] = [$this->cell($left, $entry), $this->cell($right, $entry)];
            $difference = null;
            $percent = null;
            $direction = 0;

            if (is_float($a['value']) && is_float($b['value'])) {
                $numbers++;
                $sums = [$sums[0] + $a['value'], $sums[1] + $b['value']];
                $by = round($b['value'] - $a['value'], 6);
                [$difference, $percent, $direction] = [self::signed($by, $show($by)), self::percent($a['value'], $by), $by <=> 0.0];
            } elseif (self::isDay($left, $a['value']) && self::isDay($right, $b['value'])) {
                $days = (int) round(Carbon::parse(substr((string) $a['value'], 0, 10))->diffInDays(Carbon::parse(substr((string) $b['value'], 0, 10)), false));
                [$difference, $direction] = [self::signed($days, trans_choice(':count day|:count days', abs($days))), $days <=> 0];
                $difference = $days < 0 ? '-'.$difference : $difference;
            }

            $rows[] = ['id' => $entry->id, 'title' => (string) $entry->title, 'a' => $a['text'], 'b' => $b['text'], 'difference' => $difference, 'percent' => $percent, 'direction' => $direction, 'same' => self::same($a, $b)];
        }

        $same = count(array_filter($rows, fn (array $row): bool => $row['same']));
        $by = round($sums[1] - $sums[0], 6);

        return [
            'rows' => $rows, 'same' => $same, 'different' => count($rows) - $same,
            'total' => $numbers === 0 ? null : ['a' => $show($sums[0]), 'b' => $show($sums[1]), 'difference' => self::signed($by, $show($by)), 'percent' => self::percent($sums[0], $by)],
        ];
    }

    /**
     * A few entries side by side, one line for each column.
     *
     * @param  list<int>  $ids
     * @return array{entries: list<array{id: int, title: string}>, rows: list<array{name: string, cells: list<string>, same: bool}>}
     */
    public function byEntries(Collection $collection, array $ids): array
    {
        $order = array_flip(array_slice(array_values(array_unique($ids)), 0, self::MOST_ENTRIES));
        $entries = $this->entries($collection, array_keys($order))->sortBy(fn (Item $entry): int => $order[$entry->id])->values();
        $rows = [];

        foreach (self::properties($collection) as $property) {
            $cells = $entries->map(fn (Item $entry): array => $this->cell($property, $entry))->all();
            $rows[] = ['name' => $property->name, 'cells' => array_column($cells, 'text'), 'same' => $cells === [] || array_filter($cells, fn (array $cell): bool => ! self::same($cells[0], $cell)) === []];
        }

        return ['entries' => $entries->map(fn (Item $entry): array => ['id' => $entry->id, 'title' => (string) $entry->title])->all(), 'rows' => $rows];
    }

    /**
     * Two collections: which entries only one of them has, and where the same entry says something else.
     * Columns with the same name are compared. An entry is found again by the value of a column.
     *
     * @return array{only_a: list<array{id: int, title: string}>, only_b: list<array{id: int, title: string}>, different: list<array{id: int, other_id: int, title: string, cells: list<array{name: string, a: string, b: string}>}>, same: int, columns: list<string>}
     */
    public function byCollections(Collection $collection, Collection $other, string $key = 'title', string $otherKey = 'title'): array
    {
        [$left, $right] = [self::column($collection, $key), self::column($other, $otherKey)];
        $waiting = [];

        foreach ($this->entries($other) as $entry) {
            $waiting[$this->key($right, $entry)][] = $entry;
        }

        $pairs = [];

        foreach (self::properties($collection) as $property) {
            $match = self::properties($other)->first(fn (CollectionProperty $column): bool => mb_strtolower(trim($column->name)) === mb_strtolower(trim($property->name)));

            if ($match instanceof CollectionProperty && $property->id !== $left->id && $match->id !== $right->id) {
                $pairs[] = [$property, $match];
            }
        }

        // Matched by another column, the first one is a value like any other.
        if ($key !== 'title' && $otherKey !== 'title') {
            array_unshift($pairs, [self::column($collection, 'title'), self::column($other, 'title')]);
        }

        $result = ['only_a' => [], 'only_b' => [], 'different' => [], 'same' => 0, 'columns' => array_map(fn (array $pair): string => $pair[0]->name, $pairs)];

        foreach ($this->entries($collection) as $entry) {
            $value = $this->key($left, $entry);
            $partner = $value === '' || ($waiting[$value] ?? []) === [] ? null : array_shift($waiting[$value]);

            if (! $partner instanceof Item) {
                $result['only_a'][] = ['id' => $entry->id, 'title' => (string) $entry->title];

                continue;
            }

            $cells = [];

            foreach ($pairs as [$mine, $theirs]) {
                [$a, $b] = [$this->cell($mine, $entry), $this->cell($theirs, $partner)];

                if (! self::same($a, $b)) {
                    $cells[] = ['name' => $mine->name, 'a' => $a['text'], 'b' => $b['text']];
                }
            }

            if ($cells === []) {
                $result['same']++;
            } else {
                $result['different'][] = ['id' => $entry->id, 'other_id' => $partner->id, 'title' => (string) $entry->title, 'cells' => $cells];
            }
        }

        foreach ($waiting as $rest) {
            foreach ($rest as $entry) {
                $result['only_b'][] = ['id' => $entry->id, 'title' => (string) $entry->title];
            }
        }

        return $result;
    }

    /**
     * @return SupportCollection<int, CollectionProperty>
     */
    private static function properties(Collection $collection): SupportCollection
    {
        /** @var SupportCollection<int, CollectionProperty> $properties */
        $properties = $collection->properties->toBase();

        return $properties->reject(fn (CollectionProperty $property): bool => $property->isFiles() || $property->type === CollectionProperty::TYPE_BUTTON)->values();
    }

    private static function column(Collection $collection, string $key): CollectionProperty
    {
        return $key === 'title' ? TitleColumn::property($collection) : self::properties($collection)->firstWhere('id', (int) $key) ?? abort(404);
    }

    /**
     * @param  list<int>|null  $ids
     * @return SupportCollection<int, Item>
     */
    private function entries(Collection $collection, ?array $ids = null): SupportCollection
    {
        $entries = Item::query()->forHousehold($this->householdId)->visibleTo($this->user)->where('collection_id', $collection->id)
            ->when($collection->isTasks(), fn ($query) => $query->inTaskLens(Space::CONTEXT_PERSONAL, $this->householdId))
            ->when($ids !== null, fn ($query) => $query->whereIn('items.id', $ids ?? []))
            ->orderBy('position')->orderBy('id')->get()
            // Formulas are worked out with the fields of the collection.
            ->each(fn (Item $entry) => $entry->setRelation('collection', $collection))->toBase();
        $properties = self::properties($collection);
        LookupResolver::prepare($properties, $entries);
        $refs = [];

        foreach ($properties->where('type', CollectionProperty::TYPE_RELATION) as $relation) {
            foreach ($entries as $entry) {
                array_push($refs, ...array_filter(array_map(Links::parseKey(...), (array) $entry->propertyValue($relation))));
            }
        }

        $this->nodes += $refs === [] ? [] : Links::nodes($refs, $this->user, $this->householdId);

        return $entries;
    }

    /**
     * @return Cell
     */
    private function cell(CollectionProperty $property, Item $entry): array
    {
        if (TitleColumn::is($property)) {
            return ['text' => (string) $entry->title, 'value' => TitleColumn::value($entry) ?? (string) $entry->title];
        }

        /** @var SupportCollection<int, CollectionProperty> $columns */
        $columns = $entry->collection instanceof Collection ? $entry->collection->properties->toBase() : collect();
        $value = ColumnSummary::value($property, $entry, $columns);
        $this->members ??= User::whereIn('id', HouseholdMember::where('household_id', $this->householdId)->pluck('user_id'))->pluck('name', 'id')->all();
        $shown = PropertyDisplay::format($property, $entry, $this->members, $this->nodes);
        $text = match ($property->type) {
            CollectionProperty::TYPE_CHECKBOX => $value ? __('Yes') : __('No'),
            CollectionProperty::TYPE_MULTI_SELECT => implode(', ', array_column($shown['options'] ?? [], 'name')),
            CollectionProperty::TYPE_RELATION => implode(', ', array_column($shown['nodes'] ?? [], 'title')),
            default => $shown['text'] ?? '',
        };

        return ['text' => $text, 'value' => match (true) {
            $value === null, $value === '', $value === [] => null,
            is_bool($value), $property->type === CollectionProperty::TYPE_CHECKBOX => $text,
            in_array($property->type, [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP], true) && is_numeric($value) => (float) $value,
            $property->type === CollectionProperty::TYPE_DATE => $entry->propertySpan($property),
            in_array($property->type, [CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true), $property->type === CollectionProperty::TYPE_FORMULA && is_string($value) => (string) $value,
            default => $text,
        }];
    }

    /** What an entry is found by: capitals and spaces around it do not matter. */
    private function key(CollectionProperty $property, Item $entry): string
    {
        $value = $this->cell($property, $entry)['value'];

        return is_float($value) ? (string) round($value, 6) : mb_strtolower(trim((string) $value));
    }

    /**
     * @param  Cell  $a
     * @param  Cell  $b
     */
    private static function same(array $a, array $b): bool
    {
        return is_float($a['value']) && is_float($b['value']) ? abs($a['value'] - $b['value']) < 0.000001 : (string) $a['value'] === (string) $b['value'];
    }

    private static function isDay(CollectionProperty $property, float|string|null $value): bool
    {
        return in_array($property->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT, CollectionProperty::TYPE_FORMULA], true) && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1;
    }

    private static function signed(float|int $number, string $text): string
    {
        return $number > 0 ? '+'.$text : $text;
    }

    private static function percent(float $from, float $by): ?string
    {
        if ($from === 0.0) {
            return null;
        }

        $percent = round($by / abs($from) * 100, 1);

        return self::signed($by, PropertyFormat::numberText($percent, 'percent', floor($percent) === $percent ? 0 : 1));
    }
}
