<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;
use App\Models\Item;
use App\Support\Life\PlaceFinder;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;

/**
 * Entries of a collection on a map. Only after somebody switched it on for the collection: the addresses
 * (never titles or other fields) then go to OpenStreetMap once, one by one, and are remembered here.
 */
class EntryMap
{
    private const UNKNOWN = 'unknown';

    /**
     * @param  SupportCollection<int, Item>  $entries
     * @param  array<int, string>  $colors
     * @return array{pins: list<array{id: int, title: string, address: string, lat: float, lng: float, color: ?string}>, waiting: int, unknown: list<Item>, without: int}
     */
    public static function of(SupportCollection $entries, CollectionProperty $property, array $colors = []): array
    {
        $map = ['pins' => [], 'waiting' => 0, 'unknown' => [], 'without' => 0];

        foreach ($entries as $entry) {
            $address = trim((string) $entry->propertyValue($property));
            $place = $address === '' ? null : Cache::get(self::key($address));

            if ($address === '') {
                $map['without']++;
            } elseif (is_array($place)) {
                $map['pins'][] = ['id' => $entry->id, 'title' => $entry->title, 'address' => $address, 'lat' => (float) $place['lat'], 'lng' => (float) $place['lng'], 'color' => $colors[$entry->id] ?? null];
            } elseif ($place === self::UNKNOWN) {
                $map['unknown'][] = $entry;
            } else {
                $map['waiting']++;
            }
        }

        return $map;
    }

    /**
     * Looks up the next unknown address; the service asks for no more than one a second.
     *
     * @param  SupportCollection<int, Item>  $entries
     * @return bool false when the map service does not answer
     */
    public static function locateNext(SupportCollection $entries, CollectionProperty $property): bool
    {
        foreach ($entries as $entry) {
            $address = trim((string) $entry->propertyValue($property));

            if ($address === '' || Cache::has(self::key($address))) {
                continue;
            }

            // Together with everybody else who looks at a map at the moment.
            if (! Cache::add('entry-map:turn', true, 1)) {
                return true;
            }

            $place = PlaceFinder::locate($address);

            if ($place === null && self::serviceFailed()) {
                return false;
            }

            Cache::put(self::key($address), $place ?? self::UNKNOWN, $place ? now()->addYear() : now()->addDays(7));

            return true;
        }

        return true;
    }

    private static function serviceFailed(): bool
    {
        return PlaceFinder::$failed;
    }

    private static function key(string $address): string
    {
        return 'entry-map:'.sha1(mb_strtolower($address));
    }
}
