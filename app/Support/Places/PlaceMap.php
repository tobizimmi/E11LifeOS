<?php

namespace App\Support\Places;

use App\Models\Household;
use App\Models\Place;
use App\Support\Life\PlaceFinder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The saved places on a map. Only after the household switched it on: name, address and city of each place then
 * go to OpenStreetMap once to find its position, never the hint, notes or rating. A position given by the phone
 * needs no question.
 */
class PlaceMap
{
    public static function isOn(int $householdId): bool
    {
        return (bool) Household::whereKey($householdId)->value('places_map');
    }

    public static function switch(int $householdId, bool $isOn): void
    {
        Household::whereKey($householdId)->update(['places_map' => $isOn]);
    }

    /**
     * @param  Collection<int, Place>  $places
     * @return array{waiting: int, unknown: Collection<int, Place>, without: int}
     */
    public static function state(Collection $places): array
    {
        $open = $places->whereNull('latitude');

        return [
            'waiting' => $open->filter(fn (Place $place): bool => $place->located_at === null && self::address($place) !== null)->count(),
            'unknown' => $open->whereNotNull('located_at')->values(),
            'without' => $open->filter(fn (Place $place): bool => $place->located_at === null && self::address($place) === null)->count(),
        ];
    }

    /**
     * Looks up the next place without a position; the service asks for no more than one question a second.
     *
     * @param  Collection<int, Place>  $places
     * @return bool false when the map service does not answer
     */
    public static function locateNext(Collection $places): bool
    {
        $place = $places->first(fn (Place $place): bool => $place->latitude === null && $place->located_at === null && self::address($place) !== null);

        // One turn together with everybody else who looks at a map at the moment.
        if (! $place || ! Cache::add('entry-map:turn', true, 1)) {
            return true;
        }

        $found = PlaceFinder::locate((string) self::address($place));

        if ($found === null && self::serviceFailed()) {
            return false;
        }

        $place->timestamps = false;
        $place->forceFill(['latitude' => $found['lat'] ?? null, 'longitude' => $found['lng'] ?? null, 'located_at' => now()])->save();
        $place->timestamps = true;

        return true;
    }

    private static function serviceFailed(): bool
    {
        return PlaceFinder::$failed;
    }

    /**
     * What is asked for: the address, or the name in the city. A name alone would find something anywhere.
     */
    private static function address(Place $place): ?string
    {
        $address = trim((string) $place->address);
        $city = trim((string) $place->city);

        return match (true) {
            $address !== '' => $city !== '' && ! str_contains(mb_strtolower($address), mb_strtolower($city)) ? $address.', '.$city : $address,
            $city !== '' => $place->name.', '.$city,
            default => null,
        };
    }
}
