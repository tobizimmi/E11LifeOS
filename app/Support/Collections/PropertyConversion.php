<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\Import\CollectionImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

/**
 * Turns a column into another type and takes the values along: "12,50 €" becomes a number, "Ja" a
 * tick, every different text an option. {@see self::plan()} says before what would not fit.
 */
class PropertyConversion
{
    private const MAX_OPTIONS = 50;

    private const TYPES = [
        CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE,
        CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_URL,
        CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS, CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_EMAIL,
        CollectionProperty::TYPE_ADDRESS,
    ];

    /** @var array<int, array{id: string, name: string, color: string}> */
    private array $options = [];

    /** @var array<string, int> */
    private array $units = [];

    /** @var array<string, true> */
    private array $precisions = [];

    private function __construct(private CollectionProperty $property, private string $type)
    {
        if (in_array($type, [CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT], true)) {
            $this->options = $property->selectOptions();
        }
    }

    /**
     * The types this column can become. Built-in, calculated, linked and file columns stay as they are.
     *
     * @return array<int, string>
     */
    public static function targets(CollectionProperty $property): array
    {
        if ($property->isSystem() || ! in_array($property->type, [...self::TYPES, CollectionProperty::TYPE_PERSON], true)) {
            return [];
        }

        return array_values(array_diff(self::TYPES, [$property->type]));
    }

    /**
     * @return array{lost: int, examples: array<int, string>} how many values would not fit, with some of them
     */
    public static function plan(CollectionProperty $property, string $type): array
    {
        $plan = (new self($property, $type))->work();

        return ['lost' => $plan['lost'], 'examples' => $plan['examples']];
    }

    public static function apply(CollectionProperty $property, string $type): void
    {
        DB::transaction(function () use ($property, $type): void {
            $conversion = new self($property, $type);
            $plan = $conversion->work();
            $isText = array_diff([$property->type, $type], [CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT]) === [];

            $property->update(['type' => $type, 'options' => $conversion->newOptions(), 'default_value' => $isText ? $property->default_value : null]);

            foreach (self::items($property) as $item) {
                if (array_key_exists($item->id, $plan['values'])) {
                    $item->setPropertyValue($property, null);
                    $item->setPropertyValue($property, $plan['values'][$item->id]);
                    $item->saveQuietly();
                }
            }
        });
    }

    /**
     * @return array{values: array<int, mixed>, lost: int, examples: array<int, string>}
     */
    private function work(): array
    {
        $values = [];
        $lost = 0;
        $examples = [];
        $names = $this->property->type === CollectionProperty::TYPE_PERSON ? User::whereIn('id', self::items($this->property)->map(fn (Item $item) => (int) $item->propertyValue($this->property))->filter()->unique()->all())->pluck('name', 'id')->all() : [];

        foreach (self::items($this->property) as $item) {
            $value = $item->propertyValue($this->property);

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            [$values[$item->id], $fits] = $this->convert($value, $this->text($item, $value, $names));

            if (! $fits) {
                $lost++;
                $examples[] = Str::limit($this->text($item, $value, $names), 40);
            }
        }

        return ['values' => $values, 'lost' => $lost, 'examples' => array_slice(array_values(array_unique($examples)), 0, 3)];
    }

    /**
     * @return array{0: mixed, 1: bool} the new value, and whether nothing of the old one gets lost
     */
    private function convert(mixed $value, string $text): array
    {
        $new = match ($this->type) {
            CollectionProperty::TYPE_TEXT => mb_substr(trim((string) preg_replace('/\s*\R\s*/u', ' ', $text)), 0, 1000),
            CollectionProperty::TYPE_LONG_TEXT => $text,
            CollectionProperty::TYPE_NUMBER => $this->toNumber($text),
            CollectionProperty::TYPE_RATING => $this->toWholeNumber($text, 1, 5),
            CollectionProperty::TYPE_PROGRESS => $this->toWholeNumber($text, 0, 100),
            CollectionProperty::TYPE_DATE => $this->toDate($text),
            CollectionProperty::TYPE_SELECT => is_array($value) ? ($value[0] ?? null) : $this->toOption($text),
            CollectionProperty::TYPE_MULTI_SELECT => $this->property->type === CollectionProperty::TYPE_SELECT ? [(string) $value] : $this->toOptions($text),
            CollectionProperty::TYPE_CHECKBOX => $this->toTick($text),
            CollectionProperty::TYPE_URL => $this->toUrl($text),
            CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_EMAIL, CollectionProperty::TYPE_ADDRESS => (new CollectionProperty(['type' => $this->type]))->normalizeValue($text),
            default => null,
        };

        return match ($this->type) {
            CollectionProperty::TYPE_TEXT => [$new, mb_strlen($text) <= 1000],
            CollectionProperty::TYPE_CHECKBOX => [$new ?: null, $new !== null],
            CollectionProperty::TYPE_SELECT => [$new, $new !== null && (! is_array($value) || count($value) === 1)],
            default => [$new, $new !== null],
        };
    }

    /**
     * The old value the way somebody would write it down.
     *
     * @param  array<int, string>  $names
     */
    private function text(Item $item, mixed $value, array $names): string
    {
        $property = $this->property;

        return trim(match ($property->type) {
            CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS => str_replace('.', ',', (string) $value),
            CollectionProperty::TYPE_DATE => match (PropertyFormat::precision($property)) {
                'year' => substr((string) $value, 0, 4),
                'month' => substr((string) $value, 5, 2).'.'.substr((string) $value, 0, 4),
                default => implode('.', array_reverse(explode('-', (string) $value))).(($time = $item->propertyTime($property)) === null ? '' : ' '.$time).(($end = $item->propertyEnd($property)) === null ? '' : ' – '.implode('.', array_reverse(explode('-', substr($end, 0, 10)))).(strlen($end) > 10 ? ' '.substr($end, 11) : '')),
            },
            CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT => implode(', ', array_filter(array_map(fn ($id) => $property->option((string) $id)['name'] ?? '', (array) $value))),
            CollectionProperty::TYPE_CHECKBOX => __('Yes'),
            CollectionProperty::TYPE_PERSON => $names[(int) $value] ?? '',
            default => (string) $value,
        });
    }

    /**
     * "1.234,50 €", "12 kg", "-3" → the number; what stands behind it becomes the format of the column.
     */
    private function toNumber(string $text): int|float|null
    {
        if (! preg_match('/^(-?[\d.,]*\d)\s*([^\d\s]\D{0,11})?$/u', $text, $match)) {
            return null;
        }

        $number = CollectionImporter::number($match[1]);
        $unit = trim($match[2] ?? '');

        if ($number === null) {
            return null;
        }

        // Kilometres and hours in one column would be numbers nobody can add up any more.
        if ($unit !== '' && $this->units !== [] && ! isset($this->units[$unit])) {
            return null;
        }

        $unit !== '' && $this->units[$unit] = ($this->units[$unit] ?? 0) + 1;

        return $number === floor($number) && abs($number) < 1e15 ? (int) $number : $number;
    }

    private function toWholeNumber(string $text, int $from, int $to): ?int
    {
        $number = preg_match('/^★+☆*$/u', $text) ? (float) mb_substr_count($text, '★') : CollectionImporter::number($text);

        return $number !== null && $number === floor($number) && $number >= $from && $number <= $to ? (int) $number : null;
    }

    private function toDate(string $text): ?string
    {
        if (preg_match('/^[12]\d{3}$/', $text)) {
            $this->precisions['year'] = true;

            return $text.'-01-01';
        }

        if (preg_match('/^(\d{1,2})[.\/-]([12]\d{3})$/', $text, $match) && (int) $match[1] >= 1 && (int) $match[1] <= 12) {
            $this->precisions['month'] = true;

            return sprintf('%s-%02d-01', $match[2], $match[1]);
        }

        $time = preg_match('/^(\S+)[,\sT]+([01]?\d|2[0-3]):([0-5]\d)(:\d\d)?( Uhr)?$/u', $text, $match) ? sprintf('%02d:%s', $match[2], $match[3]) : null;
        $date = preg_match('/^\d+$/', $text) ? null : CollectionImporter::date(rtrim($time === null ? $text : $match[1], ','));

        if ($date === null) {
            return null;
        }

        $this->precisions[$time === null ? 'day' : 'time'] = true;

        return $time === null ? $date : $date.'T'.$time;
    }

    private function toOption(string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > 100) {
            return null;
        }

        foreach ($this->options as $option) {
            if (mb_strtolower($option['name']) === mb_strtolower($name)) {
                return $option['id'];
            }
        }

        if (count($this->options) >= self::MAX_OPTIONS) {
            return null;
        }

        $this->options[] = ['id' => $id = Str::lower(Str::random(8)), 'name' => $name, 'color' => CollectionProperty::COLORS[count($this->options) % count(CollectionProperty::COLORS)]];

        return $id;
    }

    /**
     * @return array<int, string>|null
     */
    private function toOptions(string $text): ?array
    {
        $ids = array_map($this->toOption(...), array_filter(array_map(trim(...), preg_split('/[,;\n]/', $text) ?: []), fn (string $name): bool => $name !== ''));

        return $ids === [] || in_array(null, $ids, true) ? null : array_values(array_unique($ids));
    }

    private function toTick(string $text): ?bool
    {
        return match (mb_strtolower($text)) {
            'ja', 'yes', 'true', 'wahr', '1', 'x', '✓', '✔', 'erledigt', 'done' => true,
            'nein', 'no', 'false', 'falsch', '0', '-', '–' => false,
            default => null,
        };
    }

    private function toUrl(string $text): ?string
    {
        $url = preg_match('#^www\.\S+\.\S+$#i', $text) ? 'https://'.$text : $text;

        return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? mb_substr($url, 0, 2000) : null;
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function newOptions(): ?array
    {
        if (in_array($this->type, [CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT], true)) {
            return $this->options;
        }

        if ($this->type === CollectionProperty::TYPE_NUMBER) {
            $unit = (string) array_key_first($this->units);
            $format = match (mb_strtolower($unit)) {
                '' => null, '€', 'eur', 'euro' => 'eur', '$', 'usd' => 'usd', '£', 'gbp' => 'gbp', 'chf' => 'chf', '%' => 'percent', default => 'unit',
            };

            return match ($format) {
                null => $this->property->type === CollectionProperty::TYPE_PROGRESS ? ['format' => 'percent'] : null,
                'unit' => ['format' => 'unit', 'unit' => $unit],
                default => ['format' => $format],
            };
        }

        if ($this->type === CollectionProperty::TYPE_DATE) {
            return match (true) {
                isset($this->precisions['time']) => ['time' => true],
                isset($this->precisions['day']), $this->precisions === [] => null,
                isset($this->precisions['month']) => ['date_format' => 'month'],
                default => ['date_format' => 'year'],
            };
        }

        return null;
    }

    /**
     * @return LazyCollection<int, Item>
     */
    private static function items(CollectionProperty $property): LazyCollection
    {
        return Item::where('collection_id', $property->collection_id)->whereNotNull('properties')->lazyById(200);
    }
}
