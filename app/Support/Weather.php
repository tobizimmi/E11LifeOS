<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Today's weather from Open-Meteo (free, no API key) and place search for the user's location.
 */
class Weather
{
    /**
     * @return array{name: string, latitude: float, longitude: float}|null
     */
    public static function geocode(string $place): ?array
    {
        try {
            $result = Http::timeout(8)->get('https://geocoding-api.open-meteo.com/v1/search', [
                'name' => $place, 'count' => 1, 'language' => app()->getLocale(), 'format' => 'json',
            ])->json('results.0');
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! is_array($result) || ! isset($result['latitude'], $result['longitude'])) {
            return null;
        }

        return [
            'name' => trim(($result['name'] ?? $place).(isset($result['admin1']) && $result['admin1'] !== ($result['name'] ?? '') ? ', '.$result['admin1'] : '')),
            'latitude' => round((float) $result['latitude'], 5),
            'longitude' => round((float) $result['longitude'], 5),
        ];
    }

    /**
     * What a page shows: the forecast "pages:warm" fetched. A page never waits for the weather service;
     * without a forecast yet (a new place) it is fetched in the background.
     *
     * @return array{icon: string, label: string, min: int, max: int, rain: int}|null
     */
    public static function stored(float $latitude, float $longitude): ?array
    {
        $key = self::key($latitude, $longitude);

        if (! Cache::has($key) && ! Cache::has($key.':failed') && Cache::add($key.':asked', true, now()->addMinutes(5))) {
            dispatch(fn () => Weather::refresh($latitude, $longitude));
        }

        return Cache::get($key);
    }

    /**
     * The same for work in the background (briefing, automations): asks the service if need be.
     *
     * @return array{icon: string, label: string, min: int, max: int, rain: int}|null
     */
    public static function today(float $latitude, float $longitude): ?array
    {
        $key = self::key($latitude, $longitude);

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        return Cache::has($key.':failed') ? null : self::refresh($latitude, $longitude);
    }

    private static function key(float $latitude, float $longitude): string
    {
        return 'weather:'.round($latitude, 2).':'.round($longitude, 2).':'.today()->toDateString();
    }

    /**
     * Asks for today's forecast; when that fails the last one stays.
     *
     * @return array{icon: string, label: string, min: int, max: int, rain: int}|null
     */
    public static function refresh(float $latitude, float $longitude): ?array
    {
        $key = self::key($latitude, $longitude);
        $daily = null;

        try {
            $daily = Http::connectTimeout(4)->timeout(8)->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
                'timezone' => config('app.timezone'),
                'forecast_days' => 1,
            ])->json('daily');
        } catch (Throwable $exception) {
            report($exception);
        }

        if (! is_array($daily) || ! isset($daily['weather_code'][0], $daily['temperature_2m_max'][0], $daily['temperature_2m_min'][0])) {
            Cache::put($key.':failed', true, now()->addMinutes(10));

            return null;
        }

        [$icon, $label] = self::describe((int) $daily['weather_code'][0]);
        $weather = [
            'icon' => $icon,
            'label' => $label,
            'min' => (int) round((float) $daily['temperature_2m_min'][0]),
            'max' => (int) round((float) $daily['temperature_2m_max'][0]),
            'rain' => (int) ($daily['precipitation_probability_max'][0] ?? 0),
        ];

        // Fresh every half hour (pages:warm); kept longer in case the service is away for a while.
        Cache::put($key, $weather, now()->addHours(6));

        return $weather;
    }

    /**
     * Forecast per day for the days of a period that lie within the next 16 days (the forecast
     * range), cached for three hours; empty if none do or the service is not reachable.
     *
     * @return array<string, array{icon: string, label: string, min: int, max: int, rain: int}> keyed by Y-m-d
     */
    public static function days(float $latitude, float $longitude, Carbon $from, Carbon $until): array
    {
        $first = $from->copy()->max(today());
        $last = $until->copy()->min(today()->addDays(15));

        if ($first->gt($last)) {
            return [];
        }

        $key = 'weather:days:'.round($latitude, 2).':'.round($longitude, 2).':'.$first->toDateString().':'.$last->toDateString();

        return Cache::remember($key, now()->addHours(3), function () use ($latitude, $longitude, $first, $last) {
            try {
                $daily = Http::timeout(8)->get('https://api.open-meteo.com/v1/forecast', [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
                    'timezone' => 'auto',
                    'start_date' => $first->toDateString(),
                    'end_date' => $last->toDateString(),
                ])->json('daily');
            } catch (Throwable $exception) {
                report($exception);

                return [];
            }

            $days = [];

            foreach ((array) ($daily['time'] ?? []) as $index => $date) {
                if (! isset($daily['weather_code'][$index], $daily['temperature_2m_max'][$index], $daily['temperature_2m_min'][$index])) {
                    continue;
                }

                [$icon, $label] = self::describe((int) $daily['weather_code'][$index]);
                $days[(string) $date] = [
                    'icon' => $icon,
                    'label' => $label,
                    'min' => (int) round((float) $daily['temperature_2m_min'][$index]),
                    'max' => (int) round((float) $daily['temperature_2m_max'][$index]),
                    'rain' => (int) ($daily['precipitation_probability_max'][$index] ?? 0),
                ];
            }

            return $days;
        });
    }

    /**
     * The weather outside right now, for the moving background of the family screen: fetched in the background
     * every quarter of an hour, and forgotten when it is too old to be true.
     *
     * @return array{kind: string, level: float, temperature: int, icon: string, label: string}|null
     */
    public static function storedNow(float $latitude, float $longitude): ?array
    {
        $key = 'weather:now:'.round($latitude, 2).':'.round($longitude, 2);
        $stored = Cache::get($key);

        if ((! is_array($stored) || $stored['at'] < now()->subMinutes(15)->timestamp) && Cache::add($key.':asked', true, now()->addMinutes(4))) {
            dispatch(function () use ($key, $latitude, $longitude): void {
                try {
                    $current = Http::connectTimeout(4)->timeout(8)->get('https://api.open-meteo.com/v1/forecast', [
                        'latitude' => $latitude, 'longitude' => $longitude, 'current' => 'weather_code,temperature_2m,is_day', 'timezone' => config('app.timezone'),
                    ])->json('current');
                } catch (Throwable) {
                    // The last one stays for a while; the next try comes in a few minutes.
                    return;
                }

                if (is_array($current) && isset($current['weather_code'], $current['temperature_2m'])) {
                    Cache::put($key, ['at' => now()->timestamp, 'now' => self::scene((int) $current['weather_code'], (bool) ($current['is_day'] ?? true)) + ['temperature' => (int) round((float) $current['temperature_2m'])]], now()->addHours(2));
                }
            });
        }

        return is_array($stored) ? $stored['now'] : null;
    }

    /**
     * What the family screen lets happen for a WMO weather code, and how strongly.
     *
     * @return array{kind: string, level: float, icon: string, label: string}
     */
    public static function scene(int $code, bool $isDay): array
    {
        [$icon, $label] = self::describe($code);
        [$kind, $level] = match (true) {
            $code <= 1 => [$isDay ? 'sun' : 'stars', 1.0],
            $code <= 3 => ['clouds', $code === 3 ? 1.3 : 0.9],
            $code <= 48 => ['fog', 1.0],
            $code <= 57 => ['rain', 0.35],
            in_array($code, [61, 66, 80], true) => ['rain', 0.7],
            in_array($code, [63, 81], true) => ['rain', 1.0],
            $code <= 67, $code === 82 => ['rain', 1.6],
            in_array($code, [71, 77, 85], true) => ['snow', 0.7],
            $code <= 77, $code === 86 => ['snow', $code === 73 ? 1.0 : 1.5],
            default => ['storm', 1.2],
        };

        return ['kind' => $kind, 'level' => $level, 'icon' => $code <= 1 && ! $isDay ? '🌙' : $icon, 'label' => $label];
    }

    /**
     * The next days for a page that must not wait for the weather service: fetched in the background, and the
     * last forecast stays while the service is away.
     *
     * @return array<string, array{icon: string, label: string, min: int, max: int, rain: int}> keyed by Y-m-d
     */
    public static function storedDays(float $latitude, float $longitude): array
    {
        $key = 'weather:ahead:'.round($latitude, 2).':'.round($longitude, 2);
        $stored = Cache::get($key);

        if ((! is_array($stored) || $stored['at'] < now()->subHours(2)->timestamp) && Cache::add($key.':asked', true, now()->addMinutes(10))) {
            dispatch(function () use ($key, $latitude, $longitude): void {
                if (($days = Weather::days($latitude, $longitude, today(), today()->addDays(4))) !== []) {
                    Cache::put($key, ['at' => now()->timestamp, 'days' => $days], now()->addDays(2));
                }
            });
        }

        return is_array($stored) ? $stored['days'] : [];
    }

    /**
     * "☀️ Sunny, 12–21 °C, rain 10 %".
     *
     * @param  array{icon: string, label: string, min: int, max: int, rain: int}  $weather
     */
    public static function summary(array $weather): string
    {
        return $weather['icon'].' '.$weather['label'].', '.$weather['min'].'–'.$weather['max'].' °C'
            .($weather['rain'] >= 20 ? ', '.__('rain :percent %', ['percent' => $weather['rain']]) : '');
    }

    /**
     * WMO weather code → icon and label.
     *
     * @return array{0: string, 1: string}
     */
    private static function describe(int $code): array
    {
        return match (true) {
            $code === 0 => ['☀️', __('Sunny')],
            $code <= 2 => ['🌤️', __('Partly cloudy')],
            $code === 3 => ['☁️', __('Cloudy')],
            $code <= 48 => ['🌫️', __('Fog')],
            $code <= 57 => ['🌦️', __('Drizzle')],
            $code <= 67 || ($code >= 80 && $code <= 82) => ['🌧️', __('Rain')],
            $code <= 77 || ($code >= 85 && $code <= 86) => ['🌨️', __('Snow')],
            default => ['⛈️', __('Thunderstorms')],
        };
    }
}
