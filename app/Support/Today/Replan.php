<?php

namespace App\Support\Today;

use App\Models\Collection as TaskCollection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\TaskContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns a pile of overdue tasks into a plan for the week, and relieves a day that is too full.
 * Nothing changes before the member accepts it, and everything can be taken back.
 */
class Replan
{
    /** Days the plan reaches ahead. */
    public const DAYS = 7;

    /** So the plan does not become the next pile. */
    private const PER_DAY = 3;

    /** From this many postponements on the app asks what to do with the task. */
    public const ASK_AT = 3;

    /**
     * The tasks that need a new day, each with a suggestion.
     *
     * @return Collection<int, array{task: Item, due: string, minutes: int, postponed: int, date: string}>
     */
    public static function suggest(User $user, int $householdId, string $lens = TaskContext::PERSONAL): Collection
    {
        $tasks = new OpenTasks($user, $householdId, $lens);
        $load = DayLoad::days($tasks, self::DAYS);
        $today = today()->toDateString();
        $move = $tasks->overdue();

        // Too much for today: the least important tasks without a fixed time move as well.
        $candidates = $tasks->on($today)->reverse()->filter(fn (Item $task): bool => $task->start_time === null && $task->due_time === null && $tasks->rank($task) > 0);

        foreach ($candidates as $task) {
            if ($load[$today]['planned'] <= $load[$today]['free']) {
                break;
            }

            $move->push($task);
            $load[$today]['planned'] -= DayLoad::of($task);
            $load[$today]['full'] = true;
        }

        $added = [];

        return $move->take(50)->map(function (Item $task) use (&$load, &$added, $tasks): array {
            $minutes = DayLoad::of($task);
            $best = '';

            foreach ($load as $date => $day) {
                if (! isset($day['full']) && ($added[$date] ?? 0) < self::PER_DAY && ($day['free'] >= $day['planned'] + $minutes || ($day['planned'] === 0 && $day['free'] > 0))) {
                    $best = (string) $date;
                    break;
                }
            }

            // Every day is full: the least full one that is not today.
            $best = $best !== '' ? $best : (string) collect($load)->slice(1)->sortBy(fn (array $day, string $date): array => [$added[$date] ?? 0, $day['planned'] - $day['free']])->keys()->first();
            $load[$best]['planned'] += $minutes;
            $added[$best] = ($added[$best] ?? 0) + 1;

            return ['task' => $task, 'due' => $tasks->dueOn($task), 'minutes' => $minutes, 'postponed' => $task->postponed(), 'date' => $best];
        })->values();
    }

    /**
     * Gives a task another day (null: none) and returns what is needed to take it back.
     *
     * @return array{id: int, due: ?string, time: ?string, postponed: int}
     */
    public static function move(Item $task, ?string $date): array
    {
        $undo = ['id' => $task->id, 'due' => $task->dueDate(), 'time' => $task->due_time, 'postponed' => $task->postponed()];
        $property = self::dueProperty($task);

        if ($property) {
            $task->setPropertyValue($property, $date);

            if ($date === null) {
                $task->due_time = null;
            }

            $task->save();
        }

        return $undo;
    }

    /**
     * @param  array{id: int, due: ?string, time: ?string, postponed: int}  $undo
     */
    public static function back(Item $task, array $undo): void
    {
        $property = self::dueProperty($task);

        if ($property) {
            $task->setPropertyValue($property, $undo['due']);
            $task->due_time = $undo['time'];
            $task->save();
            $task->setPostponed($undo['postponed']);
            $task->save();
        }
    }

    private static function dueProperty(Item $task): ?CollectionProperty
    {
        $collection = $task->collection;

        return $collection instanceof TaskCollection ? $collection->systemProperty('due') : null;
    }

    public static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && Carbon::hasFormat($date, 'Y-m-d') && $date >= today()->toDateString() && $date <= today()->addYears(2)->toDateString();
    }
}
