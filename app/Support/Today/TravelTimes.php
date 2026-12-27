<?php

namespace App\Support\Today;

use App\Models\CalendarConnection;
use App\Models\CalendarSubscription;
use App\Models\User;
use App\Support\IcsCalendar;
use App\Support\Life\PlaceFinder;
use App\Support\Life\TripRoutes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * When to leave for an appointment with an address. Off until the member switches it on, because the
 * addresses (never titles or names) then go to the map services of OpenStreetMap. Pages only read what was
 * looked up in the background and never wait for these services.
 *
 * @phpstan-type Home array{address: string, lat: float, lng: float}
 * @phpstan-type Leave array{time: string, leave: string, minutes: int, title: string, location: string}
 */
class TravelTimes
{
    /** To find a parking space or the door. */
    private const BUFFER = 5;

    /** Farther away it is a trip, not a way. */
    private const MAX_MINUTES = 240;

    private const DAYS = 7;

    /** New addresses per run; the services ask for one request a second. */
    private const PER_RUN = 10;

    /**
     * @return array{on: bool, mode: string, home: ?Home}
     */
    public static function settings(User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['travel'] ?? [];

        return ['on' => (bool) ($stored['on'] ?? false), 'mode' => (string) ($stored['mode'] ?? 'car'), 'home' => $stored['home'] ?? null];
    }

    /**
     * Switches it on with the address to start from; false when that is not found.
     */
    public static function save(User $user, bool $on, string $mode, string $address): bool
    {
        abort_unless(isset(TripRoutes::modes()[$mode]), 422);
        $address = mb_substr(trim($address), 0, 150);
        $home = self::settings($user)['home'];

        if (! $on) {
            // Nothing is kept that is not needed any more.
            self::store($user, ['on' => false, 'mode' => $mode]);

            return true;
        }

        if ($home === null || $home['address'] !== $address) {
            $found = $address !== '' ? PlaceFinder::locate($address) : null;

            if ($found === null) {
                return false;
            }

            $home = ['address' => $address] + $found;
        }

        self::store($user, ['on' => true, 'mode' => $mode, 'home' => $home]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $travel
     */
    private static function store(User $user, array $travel): void
    {
        $user->forceFill(['nav_preferences' => ['travel' => $travel] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * Looks up the ways to the appointments of the next days (in the background).
     */
    public static function warm(User $user, int $householdId): int
    {
        $settings = self::settings($user);
        $home = $settings['home'];

        if (! $settings['on'] || $home === null) {
            return 0;
        }

        $looked = 0;

        foreach (self::appointments($user, $householdId, today(), today()->addDays(self::DAYS)) as $appointment) {
            $key = self::key($settings['mode'], $home, $appointment['location']);

            if (Cache::has($key)) {
                continue;
            }

            if ($looked >= self::PER_RUN) {
                break;
            }

            if ($looked > 0) {
                Sleep::for(1)->second();
            }

            $looked++;
            $place = PlaceFinder::locate($appointment['location']);
            $route = $place ? TripRoutes::route([['lat' => $home['lat'], 'lng' => $home['lng']], $place], $settings['mode']) : null;
            $minutes = is_array($route) ? (int) ceil($route['duration'] / 60) : 0;
            Cache::put($key, $minutes <= self::MAX_MINUTES ? $minutes : 0, $minutes > 0 ? now()->addDays(30) : now()->addHours(12));
        }

        return $looked;
    }

    /**
     * When to leave, per day; only ways that are known already.
     *
     * @return array<string, list<Leave>>
     */
    public static function between(User $user, int $householdId, Carbon $from, Carbon $until): array
    {
        $settings = self::settings($user);
        $home = $settings['home'];

        if (! $settings['on'] || $home === null) {
            return [];
        }

        $days = [];

        foreach (self::appointments($user, $householdId, $from, $until) as $appointment) {
            $minutes = (int) Cache::get(self::key($settings['mode'], $home, $appointment['location']), 0);

            if ($minutes > 0) {
                $start = Carbon::parse($appointment['date'].' '.$appointment['time']);
                $leave = $start->copy()->subMinutes($minutes + self::BUFFER);
                $days[$appointment['date']][] = [
                    'time' => $appointment['time'], 'leave' => $leave->isSameDay($start) ? $leave->format('H:i') : '00:00', 'minutes' => $minutes,
                    'title' => $appointment['title'], 'location' => $appointment['location'],
                ];
            }
        }

        return $days;
    }

    /**
     * Only what looks like an address leaves the house: no meeting links, no "Room 4".
     */
    public static function isAddress(string $text): bool
    {
        return mb_strlen($text) >= 6 && ! preg_match('#https?://|www\.|\b(?:zoom|teams|meet|webex|online|telefon|phone)\b#i', $text)
            && preg_match('/\b\d{4,5}\s+\p{L}{2,}|(?:straße|strasse|str\.|weg|platz|allee|gasse|ring|damm|ufer|street|road|avenue)\s*\d+/iu', $text) === 1;
    }

    /**
     * Appointments with a time and an address from the member's calendars.
     *
     * @return list<array{date: string, time: string, title: string, location: string}>
     */
    private static function appointments(User $user, int $householdId, Carbon $from, Carbon $until): array
    {
        $events = [];

        foreach (CalendarSubscription::query()->visibleTo($user, $householdId)->get() as $subscription) {
            array_push($events, ...IcsCalendar::eventsBetween($subscription, $from, $until));
        }

        foreach (CalendarConnection::where('user_id', $user->id)->where('provider', 'google')->get() as $connection) {
            array_push($events, ...array_values($connection->cached_events ?? []));
        }

        $found = [];

        foreach ($events as $event) {
            $location = trim((string) preg_replace('/\s+/u', ' ', (string) ($event['location'] ?? '')));

            if ($event['time'] !== null && $event['date'] >= $from->toDateString() && $event['date'] <= $until->toDateString() && self::isAddress($location)) {
                // The same appointment may come from two calendars.
                $found[$event['date'].$event['time'].$location] = ['date' => $event['date'], 'time' => $event['time'], 'title' => $event['title'], 'location' => mb_substr($location, 0, 150)];
            }
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * @param  Home  $home
     */
    private static function key(string $mode, array $home, string $location): string
    {
        return 'travel:'.md5($mode.'|'.round($home['lat'], 4).'|'.round($home['lng'], 4).'|'.mb_strtolower($location));
    }
}
