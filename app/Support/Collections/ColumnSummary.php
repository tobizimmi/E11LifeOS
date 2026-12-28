<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\ExternalLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * What stands below a column of the table: a sum, how many are filled in, the earliest date …
 * The choice is kept in layout.summary; numbers chosen before have it in options.summary.
 */
class ColumnSummary
{
    public const NUMBERS = [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP];

    private const ROUNDING = '/^(up|down|near):(-[1-3]|[0-2])$/';

    private const DATES = [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT];

    /**
     * @return array<string, string> labels by key, for the column's kind
     */
    public static function choices(CollectionProperty $property): array
    {
        $always = ['none' => __('Nothing'), 'count' => __('Filled in'), 'empty' => __('Empty'), 'percent' => __('Filled in, in percent'), 'unique' => __('Different values')];

        return match (true) {
            $property->type === CollectionProperty::TYPE_BUTTON => ['none' => __('Nothing')],
            $property->type === CollectionProperty::TYPE_CHECKBOX => ['ticked' => __('Ticked of all'), 'ticked_percent' => __('Ticked, in percent'), 'unticked' => __('Not ticked'), 'none' => __('Nothing')],
            in_array($property->type, self::NUMBERS, true) => ['sum' => __('Sum'), 'avg' => __('Average'), 'median' => __('Median'), 'min' => __('Minimum'), 'max' => __('Maximum')] + $always,
            in_array($property->type, self::DATES, true) => ['earliest' => __('Earliest'), 'latest' => __('Latest')] + $always,
            default => $always,
        };
    }

    public static function current(CollectionProperty $property): string
    {
        $chosen = $property->layout['summary'] ?? null;

        if (is_string($chosen) && array_key_exists($chosen, self::choices($property))) {
            return $chosen;
        }

        return match ($property->type) {
            CollectionProperty::TYPE_CHECKBOX => 'ticked',
            CollectionProperty::TYPE_NUMBER => $property->summaryFunction(),
            default => 'none',
        };
    }

    /**
     * How the result is rounded: "up:0" to whole numbers, "down:-2" to hundreds; null = exactly.
     */
    public static function rounding(CollectionProperty $property): ?string
    {
        $round = $property->layout['round'] ?? null;

        return is_string($round) && preg_match(self::ROUNDING, $round) === 1 && self::canRound($property) ? $round : null;
    }

    public static function canRound(CollectionProperty $property): bool
    {
        return in_array($property->type, self::NUMBERS, true);
    }

    /**
     * @return array<string, string>
     */
    public static function roundingModes(): array
    {
        return ['up' => __('Round up'), 'down' => __('Round down'), 'near' => __('Round to the nearest')];
    }

    /**
     * @return array<int, string>
     */
    public static function roundingSteps(): array
    {
        return [2 => __('2 decimals'), 1 => __('1 decimal'), 0 => __('Whole numbers'), -1 => __('Tens'), -2 => __('Hundreds'), -3 => __('Thousands')];
    }

    /**
     * Rounds the way a spreadsheet does: "up" goes away from zero, "down" towards it.
     */
    public static function round(float $number, string $mode, int $digits): float
    {
        $factor = 10 ** abs($digits);
        // 0.1 + 0.2 is a little more than 0.3 for a computer; that must not count as a rest.
        $scaled = round($digits < 0 ? abs($number) / $factor : abs($number) * $factor, 6);
        $scaled = match ($mode) {
            'up' => ceil($scaled),
            'down' => floor($scaled),
            default => round($scaled),
        };

        return ($number < 0 ? -1 : 1) * ($digits < 0 ? $scaled * $factor : $scaled / $factor);
    }

    /**
     * The layout after a choice ("sum", "round:up:0", "round:" for exactly); null when it does not fit.
     *
     * @return array<string, mixed>|null
     */
    public static function layout(CollectionProperty $property, string $key): ?array
    {
        $layout = $property->layout ?? [];

        if (str_starts_with($key, 'round:')) {
            $round = substr($key, 6);
            unset($layout['round']);

            return ! self::canRound($property) || ($round !== '' && preg_match(self::ROUNDING, $round) !== 1) ? null : [...$layout, ...($round === '' ? [] : ['round' => $round])];
        }

        return array_key_exists($key, self::choices($property)) ? [...$layout, 'summary' => $key] : null;
    }

    public static function choose(CollectionProperty $property, string $key): bool
    {
        $layout = self::layout($property, $key);

        if ($layout === null) {
            return false;
        }

        $changes = ['layout' => $layout ?: null];

        // Older apps read it here.
        if ($property->type === CollectionProperty::TYPE_NUMBER && in_array($key, CollectionProperty::SUMMARY_FUNCTIONS, true)) {
            $changes['options'] = [...($property->options ?? []), 'summary' => $key];
        }

        return $property->update($changes);
    }

    /**
     * @param  SupportCollection<int, Item>  $entries
     * @param  SupportCollection<int, CollectionProperty>  $columns  the columns of the collection, for formulas
     */
    public static function text(CollectionProperty $property, SupportCollection $entries, SupportCollection $columns): ?string
    {
        $key = self::current($property);

        if ($key === 'none' || $entries->isEmpty()) {
            return null;
        }

        $values = $entries->map(fn (Item $entry): mixed => self::value($property, $entry, $columns));
        $filled = $values->reject(fn (mixed $value): bool => $value === null || $value === '' || $value === [] || $value === false);
        $share = fn (int $part): string => round($part / $entries->count() * 100).' %';

        return match ($key) {
            'ticked' => $filled->count().' / '.$entries->count(),
            'ticked_percent' => __(':share ticked', ['share' => $share($filled->count())]),
            'unticked' => __(':count not ticked', ['count' => $entries->count() - $filled->count()]),
            'count' => __(':count filled in', ['count' => $filled->count()]),
            'empty' => __(':count empty', ['count' => $entries->count() - $filled->count()]),
            'percent' => __(':share filled in', ['share' => $share($filled->count())]),
            'unique' => __(':count different', ['count' => $filled->map(fn (mixed $value): string => is_scalar($value) ? (string) $value : (string) json_encode($value))->unique()->count()]),
            'earliest', 'latest' => self::date($property, $entries, $key === 'latest'),
            default => self::number($property, $filled->filter(fn (mixed $value): bool => is_numeric($value))->map(fn (mixed $value): float => (float) $value), $key),
        };
    }

    /**
     * @param  SupportCollection<int, float>  $numbers
     */
    private static function number(CollectionProperty $property, SupportCollection $numbers, string $key): ?string
    {
        if ($numbers->isEmpty()) {
            return null;
        }

        [$sign, $result] = match ($key) {
            'avg' => ['Ø', $numbers->avg()],
            'median' => [__('Median'), $numbers->median()],
            'min' => ['↓', $numbers->min()],
            'max' => ['↑', $numbers->max()],
            default => ['Σ', $numbers->sum()],
        };

        $rounding = self::rounding($property);

        if ($rounding === null) {
            return $sign.' '.self::format($property, (float) $result);
        }

        [$mode, $digits] = explode(':', $rounding);
        $rounded = self::round((float) $result, $mode, (int) $digits);
        $exact = clone $property;
        $exact->options = [...($property->options ?? []), 'decimals' => max(0, (int) $digits)];

        return $sign.' '.self::format($exact, $rounded);
    }

    /**
     * A number the way the column shows its values.
     */
    public static function format(CollectionProperty $property, float $number): string
    {
        $suffix = $property->type === CollectionProperty::TYPE_PROGRESS ? ' %' : ($property->type === CollectionProperty::TYPE_RATING ? ' ★' : '');

        return $suffix === '' ? PropertyFormat::number($property, $number) : PropertyFormat::numberText(round($number, 1), 'number', floor($number) === $number ? 0 : 1).$suffix;
    }

    /**
     * The value of an entry, worked out where the column calculates.
     *
     * @param  SupportCollection<int, CollectionProperty>  $columns
     */
    public static function value(CollectionProperty $property, Item $entry, SupportCollection $columns): mixed
    {
        return match ($property->type) {
            CollectionProperty::TYPE_FORMULA => ($result = FormulaEvaluator::result($property, $entry, $columns)) instanceof Carbon ? $result->toDateString() : $result,
            CollectionProperty::TYPE_BUTTON => null,
            CollectionProperty::TYPE_DOCUMENTS => ExternalLinks::count('item', $entry->id) ?: null,
            CollectionProperty::TYPE_ROLLUP => RollupResolver::forItem($property, $entry, $columns),
            CollectionProperty::TYPE_LOOKUP => LookupResolver::forItem($property, $entry, $columns),
            default => $entry->propertyValue($property),
        };
    }

    /**
     * The first or last day; a period counts with its end for the last one.
     *
     * @param  SupportCollection<int, Item>  $entries
     */
    private static function date(CollectionProperty $property, SupportCollection $entries, bool $last): ?string
    {
        $dates = $entries->map(fn (Item $entry): string => substr((string) (($last ? $entry->propertyEnd($property) : null) ?? $entry->propertyValue($property)), 0, 10))->filter(fn (string $date): bool => $date !== '')->sort()->values();
        $date = $last ? $dates->last() : $dates->first();

        return $date === null ? null : __($last ? 'latest :date' : 'earliest :date', ['date' => PropertyFormat::dateText(Carbon::createFromFormat('!Y-m-d', $date), PropertyFormat::dateFormat($property))]);
    }

    /**
     * The sums of the number columns in one line, for the heading of a group.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @param  SupportCollection<int, CollectionProperty>  $shown
     * @param  SupportCollection<int, CollectionProperty>  $columns
     */
    public static function line(SupportCollection $entries, SupportCollection $shown, SupportCollection $columns): string
    {
        $parts = [];

        foreach ($shown as $property) {
            $text = in_array($property->type, self::NUMBERS, true) ? self::text($property, $entries, $columns) : null;

            if ($text !== null) {
                $parts[] = $property->name.' '.$text;
            }
        }

        return implode(' · ', $parts);
    }
}
