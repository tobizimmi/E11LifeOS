<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use Illuminate\Support\Carbon;

/**
 * How a column shows its numbers and dates. The choice is kept in the options of the column
 * (format, unit, decimals / date_format, time) and only changes the presentation, never the value.
 */
class PropertyFormat
{
    public const NUMBER_FORMATS = ['number', 'plain', 'eur', 'usd', 'gbp', 'chf', 'percent', 'unit'];

    public const DATE_FORMATS = ['medium', 'short', 'weekday', 'long', 'month', 'year'];

    /** Signs behind the number; "unit" brings its own. */
    private const SUFFIXES = ['eur' => '€', 'usd' => '$', 'gbp' => '£', 'chf' => 'CHF', 'percent' => '%'];

    private const CURRENCIES = ['eur', 'usd', 'gbp', 'chf'];

    /**
     * The chosen format, or a guess for columns that never got one: names like "Preis" are euro.
     */
    public static function numberFormat(CollectionProperty $property): string
    {
        $format = data_get($property->options, 'format');

        if (is_string($format) && in_array($format, self::NUMBER_FORMATS, true)) {
            return $format;
        }

        return self::looksLikeMoney($property->name) ? 'eur' : 'number';
    }

    public static function looksLikeMoney(string $name): bool
    {
        return (bool) preg_match('/€|eur\b|euro|kosten|betrag|preis|cost|amount|price/i', $name);
    }

    /**
     * Fixed number of decimals, or null to show as many as the value has.
     */
    public static function decimals(CollectionProperty $property): ?int
    {
        $decimals = data_get($property->options, 'decimals');

        return is_int($decimals) ? max(0, min(4, $decimals)) : null;
    }

    public static function unit(CollectionProperty $property): string
    {
        $unit = data_get($property->options, 'unit');

        return is_string($unit) ? $unit : '';
    }

    /**
     * What stands behind the number: "€", "%", "km" … or nothing.
     */
    public static function suffix(CollectionProperty $property): string
    {
        $format = self::numberFormat($property);

        return $format === 'unit' ? self::unit($property) : (self::SUFFIXES[$format] ?? '');
    }

    public static function number(CollectionProperty $property, float $value): string
    {
        return self::numberText($value, self::numberFormat($property), self::decimals($property), self::unit($property));
    }

    public static function numberText(float $value, string $format, ?int $decimals = null, string $unit = ''): string
    {
        $decimals ??= in_array($format, self::CURRENCIES, true) || floor($value) !== $value ? 2 : 0;
        $suffix = $format === 'unit' ? $unit : (self::SUFFIXES[$format] ?? '');

        return number_format($value, $decimals, ',', $format === 'plain' ? '' : '.').($suffix === '' ? '' : ' '.$suffix);
    }

    public static function dateFormat(CollectionProperty $property): string
    {
        $format = data_get($property->options, 'date_format');

        return is_string($format) && in_array($format, self::DATE_FORMATS, true) ? $format : 'medium';
    }

    /**
     * How exact the dates of the column are: a whole "year", a "month" or a "day".
     */
    public static function precision(CollectionProperty $property): string
    {
        $format = self::dateFormat($property);

        return in_array($format, ['year', 'month'], true) ? $format : 'day';
    }

    /**
     * Whether the dates may carry a time of day. Built-in dates (task due) never do.
     */
    public static function hasTime(CollectionProperty $property): bool
    {
        return in_array($property->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true) && ! $property->isSystem()
            && data_get($property->options, 'time') === true && self::precision($property) === 'day';
    }

    /**
     * Whether the dates may be periods ("from – to").
     */
    public static function hasEnd(CollectionProperty $property): bool
    {
        return $property->type === CollectionProperty::TYPE_DATE && ! $property->isSystem()
            && data_get($property->options, 'range') === true && self::precision($property) === 'day';
    }

    /**
     * The date of an entry with its time and end, or null when it has none.
     */
    public static function entryDate(CollectionProperty $property, Item $entry): ?string
    {
        $date = $entry->propertyValue($property);

        return is_string($date) && $date !== '' ? self::date($property, $date, $entry->propertyTime($property), $entry->propertyEnd($property)) : null;
    }

    /**
     * @param  string  $date  Y-m-d
     * @param  ?string  $time  H:i
     * @param  ?string  $end  Y-m-d or Y-m-dTH:i
     */
    public static function date(CollectionProperty $property, string $date, ?string $time = null, ?string $end = null): string
    {
        $text = self::dateText(Carbon::createFromFormat('!Y-m-d', $date), self::dateFormat($property));

        $text = $time !== null && self::hasTime($property) ? $text.', '.$time : $text;

        if ($end === null || ! self::hasEnd($property)) {
            return $text;
        }

        [$endDate, $endTime] = [...explode('T', $end, 2), ''];
        $parts = [];

        // "10:00 – 12:00" on the same day needs no second date.
        if ($endDate !== $date) {
            $parts[] = self::dateText(Carbon::createFromFormat('!Y-m-d', $endDate), self::dateFormat($property));
        }

        if ($endTime !== '' && self::hasTime($property)) {
            $parts[] = $endTime;
        }

        return $parts === [] ? $text : $text.' – '.implode(', ', $parts);
    }

    public static function dateText(Carbon $date, string $format): string
    {
        return $date->translatedFormat(match ($format) {
            'short' => 'd.m.Y',
            'weekday' => 'D, d.m.Y',
            'long' => 'j. F Y',
            'month' => 'F Y',
            'year' => 'Y',
            default => 'j. M Y',
        });
    }

    /**
     * The options after one setting changed, or null when the setting does not fit the column.
     *
     * @return array<int|string, mixed>|null
     */
    public static function change(CollectionProperty $property, string $key, mixed $value): ?array
    {
        $isNumber = in_array($property->type, [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP], true);
        $isDate = in_array($property->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true);
        $options = $property->options ?? [];

        $new = match (true) {
            $isNumber && $key === 'format' => in_array($value, self::NUMBER_FORMATS, true) ? $value : null,
            $isNumber && $key === 'unit' => mb_substr(trim((string) $value), 0, 12),
            $isNumber && $key === 'decimals' => $value === null || $value === '' ? '' : max(0, min(4, (int) $value)),
            $isDate && $key === 'date_format' => in_array($value, self::DATE_FORMATS, true) ? $value : null,
            $isDate && $key === 'time' && ! $property->isSystem() => (bool) $value,
            $property->type === CollectionProperty::TYPE_DATE && $key === 'range' && ! $property->isSystem() => (bool) $value,
            $property->type === CollectionProperty::TYPE_AUTO_NUMBER && $key === 'prefix' => mb_substr(trim((string) $value), 0, 12),
            default => null,
        };

        if ($new === null) {
            return null;
        }

        unset($options[$key]);

        return $new === '' || $new === false ? $options : [...$options, $key => $new];
    }

    /**
     * Choices with an example, for the settings of a column.
     *
     * @return array<int, array{key: string, label: string, example: string}>
     */
    public static function numberChoices(): array
    {
        return [
            ['key' => 'number', 'label' => __('Number'), 'example' => '1.234,5'],
            ['key' => 'plain', 'label' => __('Without thousands dot'), 'example' => '2026'],
            ['key' => 'eur', 'label' => __('Euro'), 'example' => '1.234,50 €'],
            ['key' => 'chf', 'label' => __('Swiss francs'), 'example' => '1.234,50 CHF'],
            ['key' => 'usd', 'label' => __('US dollar'), 'example' => '1.234,50 $'],
            ['key' => 'gbp', 'label' => __('Pound'), 'example' => '1.234,50 £'],
            ['key' => 'percent', 'label' => __('Percent'), 'example' => '19 %'],
            ['key' => 'unit', 'label' => __('Own unit'), 'example' => '12 kg'],
        ];
    }

    /**
     * @return array<int, array{key: string, label: string, example: string}>
     */
    public static function dateChoices(): array
    {
        $labels = ['medium' => __('Standard'), 'short' => __('Short'), 'weekday' => __('With weekday'), 'long' => __('Written out'), 'month' => __('Month and year only'), 'year' => __('Year only')];

        return array_map(fn (string $format): array => ['key' => $format, 'label' => $labels[$format], 'example' => self::dateText(today(), $format)], self::DATE_FORMATS);
    }
}
