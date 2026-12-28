<?php

namespace App\Support;

use App\Models\CalendarSubscription;
use App\Support\Security\PrivateNetwork;
use App\Support\Security\UrlGuard;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Reads external calendars (ICS links from Google, iCloud, Outlook …): events with their date or
 * time, including simple repetitions (daily, weekly, monthly, yearly with COUNT/UNTIL/INTERVAL).
 * Parsed events are cached for two hours and fetched anew in advance (pages:warm).
 */
class IcsCalendar
{
    /** The last copy stays this long when the service does not answer. */
    private const KEEP_DAYS = 30;

    private const MAX_BYTES = 5_000_000;

    /**
     * Checks a calendar link: http(s) or webcal, no credentials, never the server itself.
     */
    public static function validUrl(string $url): bool
    {
        $parts = parse_url(trim($url));

        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https', 'webcal'], true) || empty($parts['host']) || isset($parts['user'])) {
            return false;
        }

        return ! UrlGuard::isLocalHost(strtolower(trim($parts['host'], '[]')));
    }

    /**
     * Events of a subscription between two days (inclusive).
     *
     * @return list<array{date: string, time: ?string, end: ?string, title: string, location: ?string}>
     */
    public static function eventsBetween(CalendarSubscription $subscription, Carbon $from, Carbon $until): array
    {
        $events = self::stored($subscription);
        $fromDate = $from->toDateString();
        $untilDate = $until->toDateString();
        $result = [];

        foreach ($events as $event) {
            foreach (self::occurrences($event, $from, $until) as $start) {
                $date = $start->toDateString();

                if ($date >= $fromDate && $date <= $untilDate) {
                    $result[] = ['date' => $date, 'time' => $event['all_day'] ? null : $start->format('H:i'), 'end' => null, 'title' => $event['title'], 'location' => $event['location'] ?? null];
                }
            }
        }

        return $result;
    }

    /**
     * The last copy. Pages never wait for the service: what was never fetched is left to the background.
     *
     * @return list<array{start: string, all_day: bool, title: string, location?: ?string, rrule: ?array<string, string>, exdates: list<string>}>
     */
    private static function stored(CalendarSubscription $subscription): array
    {
        $key = self::key($subscription);

        // Several parts of a page ask for the same calendar.
        return RequestMemo::remember($key, function () use ($subscription, $key): array {
            $events = self::store()->get($key);

            if ($events === null && self::store()->add($key.':asked', true, now()->addMinutes(5))) {
                dispatch(fn () => IcsCalendar::refresh($subscription));
                $events = self::store()->get($key);
            }

            return $events ?? [];
        });
    }

    /**
     * Fetches the calendar again; when that fails the last events stay.
     */
    public static function refresh(CalendarSubscription $subscription): void
    {
        $events = self::fetch($subscription);

        if ($subscription->error === null) {
            self::store()->put(self::key($subscription), $events, now()->addDays(self::KEEP_DAYS));
            RequestMemo::forget();
        }
    }

    /**
     * Not the usual cache: that is emptied with every update, and then every page would be without its events.
     */
    private static function store(): Repository
    {
        return Cache::store('monitoring');
    }

    /**
     * By address: another one is another calendar. Nothing that changes with fetching belongs in here.
     */
    private static function key(CalendarSubscription $subscription): string
    {
        return 'ics-calendar:'.$subscription->id.':'.md5($subscription->url);
    }

    /**
     * Downloads and parses the calendar; remembers errors on the subscription.
     *
     * @return list<array{start: string, all_day: bool, title: string, location?: ?string, rrule: ?array<string, string>, exdates: list<string>}>
     */
    public static function fetch(CalendarSubscription $subscription): array
    {
        $url = preg_replace('#^webcal://#i', 'https://', trim($subscription->url));

        try {
            if (! self::validUrl($url)) {
                throw new RuntimeException(__('Enter the calendar address (ICS link, starts with https:// or webcal://).'));
            }

            $response = Http::timeout(15)->withOptions(PrivateNetwork::httpOptions($url, $subscription->household_id) + UrlGuard::redirects(
                fn (string $target): bool => self::validUrl($target) && PrivateNetwork::refusal($target, $subscription->household_id) === null))->get($url)->throw();
            $body = substr($response->body(), 0, self::MAX_BYTES);
            $events = self::parse($body);
            $subscription->forceFill(['fetched_at' => now(), 'error' => null])->saveQuietly();

            return $events;
        } catch (Throwable $exception) {
            $subscription->forceFill(['error' => mb_substr($exception->getMessage(), 0, 250)])->saveQuietly();

            return [];
        }
    }

    /**
     * @return list<array{start: string, all_day: bool, title: string, location?: ?string, rrule: ?array<string, string>, exdates: list<string>}>
     */
    public static function parse(string $ics): array
    {
        // Unfold continuation lines (RFC 5545 §3.1).
        $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $ics));
        $events = [];
        $current = null;

        foreach ($lines as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $current = ['start' => null, 'all_day' => false, 'title' => '', 'location' => null, 'rrule' => null, 'exdates' => [], 'cancelled' => false];

                continue;
            }

            if ($line === 'END:VEVENT') {
                if ($current && $current['start'] && ! $current['cancelled']) {
                    unset($current['cancelled']);
                    $events[] = $current;
                }

                $current = null;

                continue;
            }

            if ($current === null || ! str_contains($line, ':')) {
                continue;
            }

            [$nameAndParams, $value] = explode(':', $line, 2);
            $params = explode(';', $nameAndParams);
            $name = strtoupper(array_shift($params));
            $paramMap = [];

            foreach ($params as $param) {
                [$key, $paramValue] = array_pad(explode('=', $param, 2), 2, '');
                $paramMap[strtoupper($key)] = trim($paramValue, '"');
            }

            match ($name) {
                'DTSTART' => [$current['start'], $current['all_day']] = self::parseDate($value, $paramMap),
                'SUMMARY' => $current['title'] = self::text($value),
                'LOCATION' => $current['location'] = self::text($value) ?: null,
                'RRULE' => $current['rrule'] = collect(explode(';', $value))->mapWithKeys(fn (string $part) => [strtoupper(strtok($part, '=')) => (string) substr($part, strpos($part, '=') + 1)])->all(),
                'EXDATE' => $current['exdates'] = [...$current['exdates'], ...array_map(fn (string $date) => substr(self::parseDate($date, $paramMap)[0] ?? '', 0, 10), explode(',', $value))],
                'STATUS' => $current['cancelled'] = strtoupper($value) === 'CANCELLED',
                default => null,
            };
        }

        return $events;
    }

    private static function text(string $value): string
    {
        return mb_substr(str_replace(['\\,', '\\;', '\\n', '\\N', '\\\\'], [',', ';', ' ', ' ', '\\'], $value), 0, 255);
    }

    /**
     * @param  array<string, string>  $params
     * @return array{0: ?string, 1: bool} local start time (ISO) and whether it is a whole day
     */
    private static function parseDate(string $value, array $params): array
    {
        $value = trim($value);

        try {
            if (($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
                return [Carbon::createFromFormat('!Ymd', substr($value, 0, 8))->toDateTimeString(), true];
            }

            $timezone = str_ends_with($value, 'Z') ? 'UTC' : ($params['TZID'] ?? config('app.timezone'));
            $date = Carbon::createFromFormat('Ymd\THis', rtrim($value, 'Z'), self::timezone($timezone));

            return [$date->setTimezone(config('app.timezone'))->toDateTimeString(), false];
        } catch (Throwable) {
            return [null, false];
        }
    }

    private static function timezone(string $name): string
    {
        return in_array($name, timezone_identifiers_list(), true) ? $name : (string) config('app.timezone');
    }

    /**
     * Start times of an event (and its repetitions) that may fall into the range.
     *
     * @param  array{start: string, all_day: bool, rrule: ?array<string, string>, exdates: list<string>}  $event
     * @return list<Carbon>
     */
    private static function occurrences(array $event, Carbon $from, Carbon $until): array
    {
        $start = Carbon::parse($event['start']);
        $rule = $event['rrule'];

        if (! $rule) {
            return [$start];
        }

        $step = match ($rule['FREQ'] ?? '') {
            'DAILY' => 'addDays',
            'WEEKLY' => 'addWeeks',
            'MONTHLY' => 'addMonthsNoOverflow',
            'YEARLY' => 'addYearsNoOverflow',
            default => null,
        };

        if (! $step) {
            return [$start];
        }

        $interval = max(1, (int) ($rule['INTERVAL'] ?? 1));
        $count = isset($rule['COUNT']) ? (int) $rule['COUNT'] : null;
        $ruleUntil = isset($rule['UNTIL']) ? Carbon::parse(substr($rule['UNTIL'], 0, 8))->endOfDay() : null;
        $end = $ruleUntil ? $ruleUntil->min($until->copy()->endOfDay()) : $until->copy()->endOfDay();
        $result = [];
        $current = $start->copy();

        for ($index = 0; $index < 2000 && $current->lte($end) && ($count === null || $index < $count); $index++) {
            if ($current->gte($from->copy()->startOfDay()) && ! in_array($current->toDateString(), $event['exdates'], true)) {
                $result[] = $current->copy();
            }

            $current = $start->copy()->{$step}($interval * ($index + 1));
        }

        return $result;
    }
}
