<?php

namespace App\Support;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\Collections\ColumnSummary;
use App\Support\Collections\FormulaEvaluator;
use App\Support\Collections\LookupResolver;
use App\Support\Collections\TitleColumn;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Property filters of a collection view, e.g. "Due: overdue", "Assignee: me",
 * "Topics: contains Garden", "Amount > 50". A filter is array{property: string, operator: string, value: string}
 * where property is a property id or "title".
 */
class EntryFilters
{
    /**
     * Operators (with label) offered for a property type.
     *
     * @return array<string, string>
     */
    public static function operators(?CollectionProperty $property): array
    {
        return match ($property?->type) {
            null, CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT, CollectionProperty::TYPE_URL, CollectionProperty::TYPE_EMAIL, CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_ADDRESS => ['contains' => __('contains'), 'not_contains' => __('does not contain'), 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS, CollectionProperty::TYPE_AUTO_NUMBER => ['eq' => '=', 'gt' => '>', 'lt' => '<', 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT => ['today' => __('is today'), 'overdue' => __('is overdue'), 'next_7_days' => __('in the next 7 days'), 'this_month' => __('this month'), 'before' => __('before'), 'after' => __('after'), 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_SELECT => ['is' => __('is'), 'is_not' => __('is not'), 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_MULTI_SELECT => ['has' => __('contains'), 'has_not' => __('does not contain'), 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_CHECKBOX => ['checked' => __('is checked'), 'unchecked' => __('is not checked')],
            CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CREATED_BY => ['me' => __('is me'), 'is' => __('is'), 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP, CollectionProperty::TYPE_LOOKUP => ['contains' => __('contains'), 'not_contains' => __('does not contain'), 'eq' => '=', 'gt' => '>', 'lt' => '<', 'empty' => __('is empty'), 'not_empty' => __('is not empty')],
            CollectionProperty::TYPE_RELATION => ['has' => __('is linked with'), 'has_not' => __('is not linked with'), 'not_empty' => __('is not empty'), 'empty' => __('is empty')],
            CollectionProperty::TYPE_DOCUMENTS => ['not_empty' => __('is not empty'), 'empty' => __('is empty')],
            default => [],
        };
    }

    /**
     * The first column can hold texts, numbers or dates, see TitleColumn; one that does not fit finds nothing.
     *
     * @return array<string, string>
     */
    private static function titleOperators(): array
    {
        return self::operators(null) + self::operators(new CollectionProperty(['type' => CollectionProperty::TYPE_NUMBER])) + self::operators(new CollectionProperty(['type' => CollectionProperty::TYPE_DATE]));
    }

    /**
     * Operators that need a value typed or picked by the user.
     */
    public static function needsValue(string $operator): bool
    {
        return in_array($operator, ['contains', 'not_contains', 'eq', 'gt', 'lt', 'before', 'after', 'is', 'is_not', 'has', 'has_not'], true);
    }

    /**
     * Keeps only well-formed filters for existing properties.
     *
     * @param  array<int, mixed>  $filters
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return array<int, array{property: string, operator: string, value: string, group?: string}>
     */
    public static function sanitize(array $filters, SupportCollection $properties): array
    {
        return collect($filters)
            ->filter(fn ($filter) => is_array($filter))
            ->map(fn (array $filter) => [
                'property' => (string) ($filter['property'] ?? ''),
                'operator' => (string) ($filter['operator'] ?? ''),
                'value' => mb_substr((string) ($filter['value'] ?? ''), 0, 200),
                ...(self::groupOf($filter) === '' ? [] : ['group' => self::groupOf($filter)]),
            ])
            ->filter(function (array $filter) use ($properties) {
                if ($filter['property'] === 'title') {
                    return array_key_exists($filter['operator'], self::titleOperators());
                }

                $property = $properties->firstWhere('id', (int) $filter['property']);

                return $property && array_key_exists($filter['operator'], self::operators($property));
            })
            ->take(20)
            ->values()
            ->all();
    }

    /**
     * @param  array<int|string, mixed>  $filter
     */
    private static function groupOf(array $filter): string
    {
        $group = $filter['group'] ?? '';

        return is_string($group) && preg_match('/^[a-z0-9]{1,12}$/', $group) === 1 ? $group : '';
    }

    /**
     * How each group of filters is read: "any" of them or "all".
     *
     * @return array<string, string>
     */
    public static function sanitizeGroups(mixed $groups): array
    {
        $kept = [];

        foreach (is_array($groups) ? $groups : [] as $group => $match) {
            if (self::groupOf(['group' => (string) $group]) !== '') {
                $kept[(string) $group] = $match === 'all' ? 'all' : 'any';
            }
        }

        return array_slice($kept, 0, 10, true);
    }

    /**
     * Apply the filters. $conjunction "and" (default) keeps entries matching every active filter;
     * "or" keeps entries matching at least one. Filters with the same group count as one, see
     * {@see sanitizeGroups()}: "open AND (due today OR important)".
     *
     * @param  SupportCollection<int, Item>  $entries
     * @param  array<int, array{property: string, operator: string, value: string, group?: string}>  $filters
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @param  array<string, string>  $groups
     * @return SupportCollection<int, Item>
     */
    public static function apply(SupportCollection $entries, array $filters, SupportCollection $properties, int $userId, string $conjunction = 'and', array $groups = []): SupportCollection
    {
        $active = array_values(array_filter(
            $filters,
            fn (array $filter) => ! (self::needsValue($filter['operator']) && trim($filter['value']) === ''),
        ));

        if ($active === []) {
            return $entries->values();
        }

        LookupResolver::prepare($properties->whereIn('id', array_map(intval(...), array_column($active, 'property')))->where('type', CollectionProperty::TYPE_LOOKUP)->values(), $entries);

        // Each filter on its own, and each group as one step.
        $steps = [];

        foreach ($active as $index => $filter) {
            $group = $filter['group'] ?? '';
            $steps[$group === '' ? '#'.$index : $group][] = [$filter, $filter['property'] === 'title' ? null : $properties->firstWhere('id', (int) $filter['property'])];
        }

        return $entries->filter(function (Item $entry) use ($steps, $groups, $conjunction, $userId, $properties): bool {
            foreach ($steps as $group => $filters) {
                $any = ($groups[$group] ?? 'any') === 'any';
                $fits = ! $any;

                foreach ($filters as [$filter, $property]) {
                    if (self::matches($entry, $property, $filter['operator'], $filter['value'], $userId, $properties) === $any) {
                        $fits = $any;
                        break;
                    }
                }

                if ($fits === ($conjunction === 'or')) {
                    return $fits;
                }
            }

            return $conjunction !== 'or';
        })->values();
    }

    /**
     * @param  SupportCollection<int, CollectionProperty>  $properties
     */
    private static function matches(Item $entry, ?CollectionProperty $property, string $operator, string $value, int $userId, SupportCollection $properties): bool
    {
        $raw = $property ? ColumnSummary::value($property, $entry, $properties) : (in_array($operator, ['contains', 'not_contains', 'empty', 'not_empty'], true) ? $entry->title : TitleColumn::value($entry));
        // What is worked out is read as it is shown: "3,5", "Ja".
        $shown = $property?->type === CollectionProperty::TYPE_FORMULA ? (FormulaEvaluator::display($property, $entry, $properties) ?? '') : $raw;
        $isEmpty = $raw === null || $raw === '' || $raw === [] || $raw === false;
        $today = now()->toDateString();
        $end = $property ? $entry->propertyEnd($property) : null;
        $end = $end === null ? null : substr($end, 0, 10);

        return match ($operator) {
            'empty' => $isEmpty,
            'not_empty' => ! $isEmpty,
            'contains' => str_contains(mb_strtolower((string) $shown), mb_strtolower(trim($value))),
            'not_contains' => ! str_contains(mb_strtolower((string) $shown), mb_strtolower(trim($value))),
            'eq' => is_numeric($raw) && is_numeric(str_replace(',', '.', $value)) && (float) $raw == (float) str_replace(',', '.', $value),
            'gt' => is_numeric($raw) && is_numeric(str_replace(',', '.', $value)) && (float) $raw > (float) str_replace(',', '.', $value),
            'lt' => is_numeric($raw) && is_numeric(str_replace(',', '.', $value)) && (float) $raw < (float) str_replace(',', '.', $value),
            // A period counts as today on each of its days, and is only over after the last one.
            'today' => $raw === $today || (! $isEmpty && $raw < $today && ($end ?? $raw) >= $today),
            'overdue' => ! $isEmpty && ($end ?? $raw) < $today && ! $entry->done,
            'next_7_days' => ! $isEmpty && $raw >= $today && $raw <= now()->addDays(7)->toDateString(),
            'this_month' => ! $isEmpty && str_starts_with((string) $raw, now()->format('Y-m')),
            'before' => ! $isEmpty && $raw < $value,
            'after' => ! $isEmpty && $raw > $value,
            'is' => (string) $raw === $value,
            'is_not' => (string) $raw !== $value,
            'has' => in_array($value, (array) $raw, true),
            'has_not' => ! in_array($value, (array) $raw, true),
            'checked' => (bool) $raw,
            'unchecked' => ! $raw,
            'me' => (string) $raw === (string) $userId,
            default => true,
        };
    }
}
