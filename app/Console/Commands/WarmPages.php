<?php

namespace App\Console\Commands;

use App\Models\CalendarSubscription;
use App\Models\User;
use App\Support\IcsCalendar;
use App\Support\Today\TravelTimes;
use App\Support\Weather;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Fetches what pages show from other services before anyone opens them, so nobody waits for a slow one.
 */
#[Signature('pages:warm')]
#[Description('Fetches the weather, subscribed calendars and ways to appointments in advance')]
class WarmPages extends Command
{
    public function handle(): int
    {
        User::whereNotNull('weather_latitude')->whereNotNull('weather_longitude')->get(['weather_latitude', 'weather_longitude'])
            ->unique(fn (User $user): string => round($user->weather_latitude, 2).':'.round($user->weather_longitude, 2))
            ->each(fn (User $user) => Weather::refresh($user->weather_latitude, $user->weather_longitude));

        CalendarSubscription::query()->get()->each(IcsCalendar::refresh(...));

        User::query()->each(function (User $user): void {
            if (TravelTimes::settings($user)['on'] && $household = $user->currentHousehold()) {
                rescue(fn () => TravelTimes::warm($user, $household->id));
            }
        });

        return self::SUCCESS;
    }
}
