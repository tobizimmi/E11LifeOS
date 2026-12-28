<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\Csv;
use App\Support\PropertyDisplay;

/**
 * The entries as a table for Excel, Numbers and others: semicolons, decimal commas and a marker
 * that makes umlauts come out right.
 */
class EntryExport
{
    /**
     * @param  iterable<int, Item>  $entries
     * @param  iterable<int, CollectionProperty>  $properties
     * @param  array<int, string>  $members
     * @param  array<string, array<string, mixed>>  $nodes
     */
    public static function csv(Collection $collection, iterable $entries, iterable $properties, array $members = [], array $nodes = []): string
    {
        $columns = [];

        foreach ($properties as $property) {
            if (! $property->isFiles()) {
                $columns[] = $property;
            }
        }

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        $write = fn (array $cells) => fputcsv($handle, array_map(Csv::sanitizeCell(...), $cells), ';', '"', '');
        fwrite($handle, "\u{FEFF}");
        $write([$collection->titleName(), ...array_map(self::heading(...), $columns), __('Tags')]);

        foreach ($entries as $entry) {
            $cells = [$entry->title];

            foreach ($columns as $property) {
                $cells[] = self::cell($property, $entry, $members, $nodes);
            }

            fputcsv($handle, [...array_map(fn (array|string $cell): string => is_array($cell) ? $cell[0] : Csv::sanitizeCell($cell), $cells), Csv::sanitizeCell($entry->tags->pluck('name')->implode(', '))], ';', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /** The unit goes into the heading, so that the column stays a column of numbers. */
    private static function heading(CollectionProperty $property): string
    {
        $suffix = $property->type === CollectionProperty::TYPE_NUMBER ? PropertyFormat::suffix($property) : '';

        return $suffix === '' || str_contains($property->name, $suffix) ? $property->name : $property->name.' ('.$suffix.')';
    }

    /**
     * @param  array<int, string>  $members
     * @param  array<string, array<string, mixed>>  $nodes
     * @return array{0: string}|string a number in brackets needs no guard against formulas ("-5")
     */
    private static function cell(CollectionProperty $property, Item $entry, array $members, array $nodes): array|string
    {
        $value = $property->isFiles() ? null : $entry->propertyValue($property);

        return match (true) {
            $property->type === CollectionProperty::TYPE_CHECKBOX => $value ? __('Yes') : __('No'),
            in_array($property->type, [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS], true) => is_numeric($value) ? [str_replace('.', ',', (string) $value)] : '',
            $property->type === CollectionProperty::TYPE_URL => (string) $value,
            default => PropertyDisplay::format($property, $entry, $members, $nodes)['text'] ?? '',
        };
    }
}
