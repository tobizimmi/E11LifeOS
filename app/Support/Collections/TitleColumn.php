<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use Illuminate\Support\Carbon;
use Illuminate\View\ComponentAttributeBag;

/**
 * The first column of a collection. An entry's title is always kept as readable text ("28.12.2026",
 * "1234,5"), so links, the search and older apps keep working; what kind of value it holds only says
 * how it is entered, checked, sorted, filtered and summed up. Kept in collections.title_options.
 */
class TitleColumn
{
    public const TYPES = [CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_EMAIL, CollectionProperty::TYPE_URL];

    public const KEY = 'title';

    /** Name under which the types of this request are kept in the container. */
    private const MEMORY = 'collections.title-types';

    public static function type(?Collection $collection): string
    {
        $type = $collection?->title_options['type'] ?? null;

        return is_string($type) && in_array($type, self::TYPES, true) ? $type : CollectionProperty::TYPE_TEXT;
    }

    /**
     * Attributes of a field for the first column. A number stays a text field, so "1.234,5" can be typed.
     * Not a Blade partial: Livewire marks every condition in one with a comment, which would end the tag.
     */
    public static function inputAttributes(string $type): ComponentAttributeBag
    {
        return new ComponentAttributeBag(array_filter([
            'type' => [CollectionProperty::TYPE_DATE => 'date', CollectionProperty::TYPE_EMAIL => 'email', CollectionProperty::TYPE_PHONE => 'tel'][$type] ?? 'text',
            'inputmode' => [CollectionProperty::TYPE_NUMBER => 'decimal', CollectionProperty::TYPE_URL => 'url'][$type] ?? null,
        ]));
    }

    public static function typeOf(?int $collectionId): string
    {
        if ($collectionId === null) {
            return CollectionProperty::TYPE_TEXT;
        }

        $known = app()->bound(self::MEMORY) ? app(self::MEMORY) : [];

        if (! isset($known[$collectionId])) {
            $known[$collectionId] = self::type(Collection::query()->select(['id', 'title_options'])->find($collectionId));
            app()->scoped(self::MEMORY, fn (): array => $known);
        }

        return $known[$collectionId];
    }

    public static function forget(): void
    {
        app()->scoped(self::MEMORY, fn (): array => []);
    }

    /**
     * The first column as a column like any other (never saved), for filters and sums.
     */
    public static function property(Collection $collection): CollectionProperty
    {
        return new CollectionProperty([
            'collection_id' => $collection->id,
            'name' => $collection->titleName(),
            'type' => self::type($collection),
            'system_key' => self::KEY,
            'options' => ['format' => 'number', 'date_format' => 'short'],
            'layout' => array_intersect_key($collection->title_options ?? [], ['summary' => 0, 'round' => 0]),
        ]);
    }

    public static function is(CollectionProperty $property): bool
    {
        return $property->system_key === self::KEY && ! $property->exists;
    }

    /**
     * What the title of an entry means: a number, a day (Y-m-d) or simply its text. Null when it does not fit.
     */
    public static function value(Item $entry): float|string|null
    {
        return self::read(self::typeOf($entry->collection_id), (string) $entry->title);
    }

    public static function read(string $type, string $title): float|string|null
    {
        $title = trim($title);

        return match ($type) {
            CollectionProperty::TYPE_NUMBER => self::number($title),
            CollectionProperty::TYPE_DATE => self::date($title)?->toDateString(),
            CollectionProperty::TYPE_EMAIL => filter_var($title, FILTER_VALIDATE_EMAIL) === false ? null : $title,
            CollectionProperty::TYPE_PHONE => preg_match('/^\+?[\d\s()\/.-]{3,30}$/', $title) === 1 && preg_match_all('/\d/', $title) >= 3 ? $title : null,
            CollectionProperty::TYPE_URL => self::address($title),
            default => $title === '' ? null : $title,
        };
    }

    /**
     * The title as it is kept; null when it is not such a value.
     */
    public static function normalize(string $type, string $title): ?string
    {
        $value = self::read($type, $title);

        return match (true) {
            $value === null => null,
            is_float($value) => rtrim(rtrim(number_format($value, 6, ',', ''), '0'), ','),
            $type === CollectionProperty::TYPE_DATE => Carbon::parse($value)->format('d.m.Y'),
            default => $value,
        };
    }

    /**
     * The title the way the field in a form needs it.
     */
    public static function input(string $type, string $title): string
    {
        return $type === CollectionProperty::TYPE_DATE ? (string) self::read($type, $title) : $title;
    }

    /**
     * What is wrong with a title, in words; null when it fits.
     */
    public static function problem(string $type, string $title): ?string
    {
        return self::read($type, $title) !== null ? null : match ($type) {
            CollectionProperty::TYPE_NUMBER => __('Please enter a number.'),
            CollectionProperty::TYPE_DATE => __('Please enter a date.'),
            CollectionProperty::TYPE_EMAIL => __('Please enter an email address.'),
            CollectionProperty::TYPE_PHONE => __('Please enter a phone number.'),
            CollectionProperty::TYPE_URL => __('Please enter a web address.'),
            default => __('Please enter a title.'),
        };
    }

    /**
     * Where a tap on the title leads: the phone, a new mail or the web page.
     */
    public static function href(Item $entry): ?string
    {
        $value = self::value($entry);

        return ! is_string($value) ? null : match (self::typeOf($entry->collection_id)) {
            CollectionProperty::TYPE_PHONE => 'tel:'.preg_replace('/[^\d+]/', '', $value),
            CollectionProperty::TYPE_EMAIL => 'mailto:'.$value,
            CollectionProperty::TYPE_URL => $value,
            default => null,
        };
    }

    /**
     * How many entries would not fit another kind; they keep their text.
     */
    public static function misfits(Collection $collection, string $type): int
    {
        return Item::where('collection_id', $collection->id)->pluck('title')->filter(fn (mixed $title): bool => self::read($type, (string) $title) === null)->count();
    }

    /**
     * Changes the kind of the first column and writes the titles that fit in its way.
     */
    public static function change(Collection $collection, string $type): bool
    {
        if ($collection->system_key !== null || ! in_array($type, self::TYPES, true)) {
            return false;
        }

        $options = array_diff_key($collection->title_options ?? [], ['type' => 0, 'summary' => 0, 'round' => 0]);
        $collection->update(['title_options' => ($type === CollectionProperty::TYPE_TEXT ? $options : [...$options, 'type' => $type]) ?: null]);

        Item::where('collection_id', $collection->id)->chunkById(200, function ($entries) use ($type): void {
            foreach ($entries as $entry) {
                $title = self::normalize($type, (string) $entry->title);

                if ($title !== null && $title !== $entry->title) {
                    $entry->update(['title' => $title]);
                }
            }
        });

        return true;
    }

    public static function setSummary(Collection $collection, string $key): bool
    {
        $layout = ColumnSummary::layout(self::property($collection), $key);

        return $layout !== null && $collection->update(['title_options' => array_filter([...array_diff_key($collection->title_options ?? [], ['round' => 0]), ...$layout]) ?: null]);
    }

    /**
     * @return array<string, string>
     */
    public static function choices(): array
    {
        return [
            CollectionProperty::TYPE_TEXT => __('Text'), CollectionProperty::TYPE_NUMBER => __('Number'), CollectionProperty::TYPE_DATE => __('Date'),
            CollectionProperty::TYPE_PHONE => __('Phone'), CollectionProperty::TYPE_EMAIL => __('Email'), CollectionProperty::TYPE_URL => __('Web address'),
        ];
    }

    private static function number(string $text): ?float
    {
        $text = str_replace([' ', "\u{a0}", "\u{202f}", '−'], ['', '', '', '-'], $text);

        if (str_contains($text, ',') || preg_match('/^-?\d{1,3}(\.\d{3})+$/', $text) === 1) {
            if (preg_match('/^-?(\d+|\d{1,3}(\.\d{3})+)(,\d+)?$/', $text) !== 1) {
                return null;
            }

            $text = str_replace(['.', ','], ['', '.'], $text);
        }

        return preg_match('/^-?\d{1,15}(\.\d+)?$/', $text) === 1 ? (float) $text : null;
    }

    private static function date(string $text): ?Carbon
    {
        [$year, $month, $day] = match (1) {
            preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m) => [(int) $m[1], (int) $m[2], (int) $m[3]],
            preg_match('/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})$/', $text, $m) => [strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3], (int) $m[2], (int) $m[1]],
            default => [0, 0, 0],
        };

        return $year > 0 && checkdate($month, $day, $year) ? Carbon::create($year, $month, $day) : null;
    }

    private static function address(string $text): ?string
    {
        $address = preg_match('#^[a-z][a-z0-9+.-]*:#i', $text) === 1 ? $text : 'https://'.$text;

        return preg_match('#^https?://[^\s/]+\.[^\s]+$#i', $address) === 1 && filter_var($address, FILTER_VALIDATE_URL) !== false ? $address : null;
    }
}
