<?php

namespace App\Support\Calendar;

use App\Models\CalendarConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Google Calendar integration over the REST API (no SDK dependency). Handles the OAuth consent flow,
 * refreshing the access token, and pulling the upcoming events into the connection's cache so they
 * appear in the LifeOS calendar. {@see GoogleExport} writes the member's own dates back.
 *
 * It stays dormant until the Google OAuth credentials are configured (config/services.php).
 */
class GoogleCalendar
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /** Pages of 250 events read per run. */
    private const MAX_PAGES = 6;

    private const SCOPE = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/userinfo.email';

    public static function configured(): bool
    {
        return filled(config('services.google_calendar.client_id'))
            && filled(config('services.google_calendar.client_secret'))
            && filled(config('services.google_calendar.redirect'));
    }

    public static function authorizeUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google_calendar.client_id'),
            'redirect_uri' => config('services.google_calendar.redirect'),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    /**
     * Exchanges the OAuth code for tokens.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_at: Carbon}
     */
    public static function exchangeCode(string $code): array
    {
        $response = Http::asForm()->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
            'redirect_uri' => config('services.google_calendar.redirect'),
            'grant_type' => 'authorization_code',
        ])->throw()->json();

        return [
            'access_token' => (string) ($response['access_token'] ?? ''),
            'refresh_token' => $response['refresh_token'] ?? null,
            'expires_at' => now()->addSeconds((int) ($response['expires_in'] ?? 3600)),
        ];
    }

    /**
     * A valid access token for the connection, refreshing it with the refresh token when expired.
     */
    public static function freshAccessToken(CalendarConnection $connection): ?string
    {
        if ($connection->token_expires_at && $connection->token_expires_at->isFuture()) {
            return $connection->access_token;
        }

        if (! $connection->refresh_token) {
            return null;
        }

        $response = Http::asForm()->post(self::TOKEN_URL, [
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
            'refresh_token' => $connection->refresh_token,
            'grant_type' => 'refresh_token',
        ])->throw()->json();

        $connection->forceFill([
            'access_token' => (string) ($response['access_token'] ?? ''),
            'token_expires_at' => now()->addSeconds((int) ($response['expires_in'] ?? 3600)),
        ])->save();

        return $connection->access_token;
    }

    /**
     * Reads the events of the next weeks into the connection cache and writes the member's own dates
     * back, if they want that ({@see GoogleExport}). Returns how many foreign events were stored.
     */
    public static function sync(CalendarConnection $connection, int $days = GoogleExport::DAYS): int
    {
        // The hourly run and "Sync now" must not work on the same calendar at once.
        $lock = Cache::lock('google-calendar:'.$connection->id, 300);

        if (! $lock->get()) {
            return count($connection->cached_events ?? []);
        }

        try {
            $token = self::freshAccessToken($connection);

            if (! $token) {
                return 0;
            }

            [$items, $complete] = self::fetch($connection, $token, $days);
            $events = collect($items)
                ->reject(fn (array $item): bool => isset($item['extendedProperties']['private'][GoogleExport::MARK]))
                ->map(fn (array $item): ?array => ($start = self::startOf($item)) ? $start + ['title' => (string) ($item['summary'] ?? '—'), 'location' => isset($item['location']) ? mb_substr((string) $item['location'], 0, 255) : null] : null)
                ->filter()->values()->all();
            $connection->forceFill(['cached_events' => $events, 'last_synced_at' => now(), 'last_error' => null])->save();
            GoogleExport::run($connection, $token, $items, $complete);

            return count($events);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ends the connection: what was written from today on disappears from Google, the access is given back.
     */
    public static function disconnect(CalendarConnection $connection): void
    {
        rescue(function () use ($connection): void {
            if ($token = self::freshAccessToken($connection)) {
                GoogleExport::clear($connection, $token);
                Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $connection->refresh_token ?: $token]);
            }
        });
        $connection->delete();
    }

    public static function eventsUrl(CalendarConnection $connection): string
    {
        return 'https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($connection->calendar_id).'/events';
    }

    /**
     * Day and time an event starts, in the app's time zone.
     *
     * @param  array<string, mixed>  $item
     * @return array{date: string, time: ?string}|null
     */
    public static function startOf(array $item): ?array
    {
        if (isset($item['start']['dateTime'])) {
            $start = Carbon::parse($item['start']['dateTime'])->setTimezone(config('app.timezone'));

            return ['date' => $start->toDateString(), 'time' => $start->format('H:i')];
        }

        return isset($item['start']['date']) ? ['date' => Carbon::parse($item['start']['date'])->toDateString(), 'time' => null] : null;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool} the events and whether these are all
     */
    private static function fetch(CalendarConnection $connection, string $token, int $days): array
    {
        $items = [];
        $page = null;

        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $response = Http::withToken($token)->timeout(20)->get(self::eventsUrl($connection), array_filter([
                'timeMin' => now()->startOfDay()->toRfc3339String(),
                'timeMax' => now()->addDays($days)->endOfDay()->toRfc3339String(),
                'singleEvents' => 'true',
                'orderBy' => 'startTime',
                'maxResults' => 250,
                'pageToken' => $page,
            ]))->throw()->json();
            array_push($items, ...array_values($response['items'] ?? []));
            $page = $response['nextPageToken'] ?? null;

            if ($page === null) {
                return [$items, true];
            }
        }

        return [$items, false];
    }
}
