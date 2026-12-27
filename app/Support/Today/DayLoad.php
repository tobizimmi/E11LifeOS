<?php

namespace App\Support\Today;

use App\Models\Item;
use App\Models\User;
use App\Support\CalendarEvents;
use Illuminate\Support\Carbon;

/**
 * Whether a day is full: the duration of its tasks against the time the member has for them. That
 * time is a figure of their own (weekday and weekend); appointments in the free time shorten it.
 */
class DayLoad
{
    /** Minutes a task without a duration counts. */
    public const DEFAULT_TASK = 30;

    /** Minutes an appointment takes from the free time (calendars rarely tell the end). */
    private const APPOINTMENT = 60;

    /** On weekdays only appointments from this hour on touch the time for tasks. */
    private const EVENING = '17:00';

    public const CHOICES = [30, 60, 90, 120, 180, 240, 360, 480];

    private const DEFAULTS = ['weekday' => 120, 'weekend' => 240];

    /**
     * @return array{weekday: int, weekend: int}
     */
    public static function minutes(User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['day_minutes'] ?? [];

        return ['weekday' => (int) ($stored['weekday'] ?? self::DEFAULTS['weekday']), 'weekend' => (int) ($stored['weekend'] ?? self::DEFAULTS['weekend'])];
    }

    public static function save(User $user, string $kind, int $minutes): void
    {
        if (isset(self::DEFAULTS[$kind]) && in_array($minutes, self::CHOICES, true)) {
            $user->forceFill(['nav_preferences' => ['day_minutes' => [$kind => $minutes] + self::minutes($user)] + ($user->nav_preferences ?? [])])->save();
        }
    }

    public static function of(Item $task): int
    {
        if ($task->estimate_minutes !== null) {
            return $task->estimate_minutes;
        }

        if ($task->start_time && $task->end_time) {
            return max(5, (int) Carbon::parse($task->start_time)->diffInMinutes(Carbon::parse($task->end_time)));
        }

        return $task->learnedMinutes ?? self::DEFAULT_TASK;
    }

    /**
     * Planned and free minutes per day, from today on.
     *
     * @return array<string, array{planned: int, free: int, tasks: int, appointments: int}>
     */
    public static function days(OpenTasks $tasks, int $days): array
    {
        $minutes = self::minutes($tasks->user);
        $sources = array_values(array_diff(array_keys(CalendarEvents::sources($tasks->user)), [CalendarEvents::TASKS, CalendarEvents::MEALS, CalendarEvents::PORTFOLIO]));
        $events = collect(CalendarEvents::between($tasks->user, $tasks->householdId, today(), today()->addDays($days - 1), $sources))->whereNotNull('time')->groupBy('date');
        // Blocks of the day plan (cooking, a way) take their time as well.
        $blocks = DayPlan::blockMinutes($tasks->user, $tasks->householdId, today(), today()->addDays($days - 1));
        $load = [];

        for ($offset = 0; $offset < $days; $offset++) {
            $day = today()->addDays($offset);
            $date = $day->toDateString();
            $weekend = $day->isWeekend();
            $appointments = $events->get($date, collect())->filter(fn (array $event): bool => $weekend || $event['time'] >= self::EVENING)->count();
            $onDay = $tasks->on($date);
            $load[$date] = [
                'planned' => (int) $onDay->sum(self::of(...)) + ($blocks[$date] ?? 0),
                'free' => max(0, $minutes[$weekend ? 'weekend' : 'weekday'] - $appointments * self::APPOINTMENT),
                'tasks' => $onDay->count(),
                'appointments' => $appointments,
            ];
        }

        return $load;
    }

    /**
     * "1 h 30 min"
     */
    public static function label(int $minutes): string
    {
        return trim(($minutes >= 60 ? intdiv($minutes, 60).' h ' : '').($minutes % 60 !== 0 || $minutes === 0 ? ($minutes % 60).' min' : ''));
    }
}
