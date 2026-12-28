<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Entries of a collection as a chart: how many there are, or what a number column adds up to, by the
 * values of another column. Settings: type, by (column), measure (column, "" = count), calc, step (dates).
 */
class EntryChart
{
    public const TYPES = ['bar', 'line', 'share'];

    public const CALCS = ['sum', 'avg', 'median', 'min', 'max'];

    public const STEPS = ['day', 'week', 'month', 'quarter', 'year'];

    /** More bars than this say nothing any more. */
    private const MOST = 60;

    /** More parts than this cannot be told apart; the smallest become one. */
    private const PARTS = 7;

    private const DATES = [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT];

    /** Can be told apart with colour blindness too; the last one is for "everything else". */
    private const PALETTE = ['#0072b2', '#e69f00', '#009e73', '#cc79a7', '#56b4e9', '#d55e00', '#8b8b94'];

    /**
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return SupportCollection<int, CollectionProperty> columns the entries can be divided by
     */
    public static function dividers(SupportCollection $properties): SupportCollection
    {
        return $properties->filter(fn (CollectionProperty $property): bool => in_array($property->type, [...EntryList::GROUPABLE, CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_LOOKUP, CollectionProperty::TYPE_FORMULA], true))->values();
    }

    /**
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return SupportCollection<int, CollectionProperty> columns with numbers
     */
    public static function measures(SupportCollection $properties): SupportCollection
    {
        return $properties->filter(fn (CollectionProperty $property): bool => in_array($property->type, ColumnSummary::NUMBERS, true))->values();
    }

    public static function isDate(?CollectionProperty $property): bool
    {
        return $property !== null && in_array($property->type, self::DATES, true);
    }

    /**
     * Complete, valid settings; columns that are gone fall back to the first fitting one.
     *
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return array{type: string, by: string, measure: string, calc: string, step: string}
     */
    public static function sanitize(mixed $settings, SupportCollection $properties): array
    {
        $given = is_array($settings) ? $settings : [];
        $dividers = self::dividers($properties);
        $text = fn (string $key): string => is_scalar($given[$key] ?? null) ? (string) $given[$key] : '';
        $by = $dividers->first(fn (CollectionProperty $property): bool => (string) $property->id === $text('by'))
            ?? $dividers->first(fn (CollectionProperty $property): bool => $property->type === CollectionProperty::TYPE_SELECT)
            ?? $dividers->first();
        $measure = self::measures($properties)->first(fn (CollectionProperty $property): bool => (string) $property->id === $text('measure'));
        $type = in_array($text('type'), self::TYPES, true) ? $text('type') : 'bar';

        return [
            // A line only makes sense along time.
            'type' => $type === 'line' && ! self::isDate($by) ? 'bar' : $type,
            'by' => (string) $by?->id,
            'measure' => (string) $measure?->id,
            'calc' => in_array($text('calc'), self::CALCS, true) ? $text('calc') : 'sum',
            'step' => in_array($text('step'), self::STEPS, true) ? $text('step') : 'month',
        ];
    }

    /**
     * @param  SupportCollection<int, Item>  $entries
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @param  array<int, string>  $members
     * @return array{settings: array{type: string, by: string, measure: string, calc: string, step: string}, bars: list<array{key: string, label: string, value: float, text: string, start: float, width: float, share: int, color: ?string, hex: string, entries: list<Item>}>, total: ?string, cut: bool}
     */
    public static function of(SupportCollection $entries, SupportCollection $properties, mixed $settings, array $members = []): array
    {
        $settings = self::sanitize($settings, $properties);
        $by = $properties->first(fn (CollectionProperty $property): bool => (string) $property->id === $settings['by']);
        $measure = $properties->first(fn (CollectionProperty $property): bool => (string) $property->id === $settings['measure']);

        // Parts of a whole are only right for sums.
        if ($settings['type'] === 'share') {
            $settings['calc'] = 'sum';
        }

        $groups = $by === null ? [] : self::groups($entries, $by, $settings['step'], $members, $properties);
        $bars = [];

        foreach ($groups as $group) {
            $value = self::value($group['entries'], $measure, $settings['calc'], $properties);

            if ($value !== null) {
                $bars[] = ['value' => $value] + $group;
            }
        }

        if ($settings['type'] === 'share') {
            $bars = self::parts($bars);
        }

        $cut = count($bars) > self::MOST;
        $bars = self::isDate($by) ? array_slice($bars, -self::MOST) : array_slice($bars, 0, self::MOST);
        $low = min(0.0, ...array_column($bars, 'value'), ...[0.0]);
        $high = max(0.0, ...array_column($bars, 'value'), ...[0.0]);
        $span = $high - $low ?: 1.0;
        $whole = array_sum(array_column($bars, 'value')) ?: 1.0;
        $text = fn (float $value): string => $measure === null ? number_format($value, 0, ',', '.') : ColumnSummary::format($measure, $value);
        $total = in_array($settings['calc'], ['sum'], true) || $measure === null ? self::value($entries, $measure, 'sum', $properties) : null;

        return [
            'settings' => $settings,
            'bars' => array_map(fn (array $bar, int $at): array => [
                'key' => $bar['key'],
                'label' => $bar['label'],
                'value' => $bar['value'],
                'text' => $text($bar['value']),
                'start' => round((min(0.0, $bar['value']) - $low) / $span * 100, 2),
                'width' => round(abs($bar['value']) / $span * 100, 2),
                'share' => (int) round($bar['value'] / $whole * 100),
                'color' => $bar['color'],
                'hex' => $bar['key'] === 'rest' ? self::PALETTE[self::PARTS - 1] : self::PALETTE[$at % (self::PARTS - 1)],
                'entries' => $bar['entries']->all(),
            ], $bars, array_keys($bars)),
            'total' => $total === null ? null : $text($total),
            'cut' => $cut,
        ];
    }

    /**
     * @param  SupportCollection<int, Item>  $entries
     * @param  array<int, string>  $members
     * @param  SupportCollection<int, CollectionProperty>  $properties
     * @return list<array{key: string, label: string, color: ?string, entries: SupportCollection<int, Item>}>
     */
    private static function groups(SupportCollection $entries, CollectionProperty $by, string $step, array $members, SupportCollection $properties): array
    {
        if (self::isDate($by)) {
            return self::periods($entries, $by, $step);
        }

        $groups = [];

        if ($by->type === CollectionProperty::TYPE_MULTI_SELECT) {
            foreach ($by->selectOptions() as $option) {
                $groups[] = ['key' => $option['id'], 'label' => $option['name'], 'color' => $option['color'], 'entries' => $entries->filter(fn (Item $entry): bool => in_array($option['id'], (array) $entry->propertyValue($by), true))->values()];
            }
        } elseif (in_array($by->type, [CollectionProperty::TYPE_LOOKUP, CollectionProperty::TYPE_FORMULA], true)) {
            foreach ($entries->groupBy(fn (Item $entry): string => (string) ($by->type === CollectionProperty::TYPE_LOOKUP ? LookupResolver::forItem($by, $entry, $properties) : FormulaEvaluator::display($by, $entry, $properties))) as $text => $own) {
                $groups[] = ['key' => 'text:'.md5((string) $text), 'label' => (string) $text === '' ? __('No :name', ['name' => $by->name]) : (string) $text, 'color' => null, 'entries' => $own->values()];
            }
        } else {
            foreach (EntryList::groups($entries, $by, $members) as $group) {
                $groups[] = ['key' => $group['id'] === '' ? 'none' : $group['id'], 'label' => $group['label'], 'color' => $group['option']['color'] ?? null, 'entries' => $group['entries']];
            }
        }

        return array_values(array_filter($groups, fn (array $group): bool => $group['entries']->isNotEmpty()));
    }

    /**
     * By day, week, month …; a period without entries is shown as empty instead of being skipped.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @return list<array{key: string, label: string, color: null, entries: SupportCollection<int, Item>}>
     */
    private static function periods(SupportCollection $entries, CollectionProperty $by, string $step): array
    {
        $start = fn (string $day): Carbon => match ($step) {
            'day' => Carbon::parse($day)->startOfDay(),
            'week' => Carbon::parse($day)->startOfWeek(Carbon::MONDAY),
            'quarter' => Carbon::parse($day)->startOfQuarter(),
            'year' => Carbon::parse($day)->startOfYear(),
            default => Carbon::parse($day)->startOfMonth(),
        };
        $own = [];

        foreach ($entries as $entry) {
            $day = substr((string) $entry->propertyValue($by), 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                $own[$start($day)->toDateString()][] = $entry;
            }
        }

        if ($own === []) {
            return [];
        }

        ksort($own);
        $days = array_keys($own);
        $last = Carbon::parse(end($days));

        // Backwards from the latest one, as far as it can be shown.
        for ($at = $last->copy(), $count = 0; $count <= self::MOST && $at->toDateString() >= $days[0]; $count++) {
            $own[$at->toDateString()] ??= [];
            $at = match ($step) {
                'day' => $at->subDay(),
                'week' => $at->subWeek(),
                'quarter' => $at->subMonthsNoOverflow(3),
                'year' => $at->subYear(),
                default => $at->subMonthNoOverflow(),
            };
        }

        ksort($own);

        return array_map(function (string $day, array $inside) use ($step): array {
            $date = Carbon::parse($day);

            return ['key' => $day, 'label' => match ($step) {
                'day' => $date->translatedFormat('j. M Y'),
                'week' => __('Week :week, :year', ['week' => $date->isoWeek(), 'year' => $date->isoWeekYear()]),
                'quarter' => 'Q'.$date->quarter.' '.$date->year,
                'year' => (string) $date->year,
                default => $date->translatedFormat('M Y'),
            }, 'color' => null, 'entries' => collect($inside)];
        }, array_keys($own), array_values($own));
    }

    /**
     * @param  SupportCollection<int, Item>  $entries
     * @param  SupportCollection<int, CollectionProperty>  $properties
     */
    private static function value(SupportCollection $entries, ?CollectionProperty $measure, string $calc, SupportCollection $properties): ?float
    {
        if ($measure === null) {
            return (float) $entries->count();
        }

        $numbers = $entries->map(fn (Item $entry): mixed => ColumnSummary::value($measure, $entry, $properties))->filter(fn (mixed $value): bool => is_numeric($value))->map(fn (mixed $value): float => (float) $value);

        return match (true) {
            $calc === 'sum' => (float) $numbers->sum(),
            $numbers->isEmpty() => null,
            $calc === 'avg' => (float) $numbers->avg(),
            $calc === 'median' => (float) $numbers->median(),
            $calc === 'min' => (float) $numbers->min(),
            default => (float) $numbers->max(),
        };
    }

    /**
     * The parts of a whole, the largest first; the smallest become one when there are too many.
     *
     * @param  list<array{value: float, key: string, label: string, color: ?string, entries: SupportCollection<int, Item>}>  $bars
     * @return list<array{value: float, key: string, label: string, color: ?string, entries: SupportCollection<int, Item>}>
     */
    private static function parts(array $bars): array
    {
        $bars = array_values(array_filter($bars, fn (array $bar): bool => $bar['value'] > 0));
        usort($bars, fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        if (count($bars) <= self::PARTS - 1) {
            return $bars;
        }

        $rest = array_splice($bars, self::PARTS - 1);
        $bars[] = ['value' => (float) array_sum(array_column($rest, 'value')), 'key' => 'rest', 'label' => __('Everything else'), 'color' => null, 'entries' => collect($rest)->flatMap(fn (array $bar) => $bar['entries'])->unique('id')->values()];

        return $bars;
    }
}
