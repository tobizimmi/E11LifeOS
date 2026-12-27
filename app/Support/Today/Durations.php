<?php

namespace App\Support\Today;

use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * How long tasks really take: what the member said about a task counts for the next one of the same name,
 * as long as that has no duration of its own.
 */
class Durations
{
    /**
     * Gives tasks without a duration the one from the last time.
     *
     * @param  Collection<int, Item>  $tasks
     */
    public static function teach(Collection $tasks, User $user, int $householdId): void
    {
        $unknown = $tasks->filter(fn (Item $task): bool => $task->estimate_minutes === null && $task->start_time === null);

        if ($unknown->isEmpty()) {
            return;
        }

        $known = [];

        // The latest one wins.
        foreach (Item::query()->forHousehold($householdId)->ofType(Item::TYPE_TODO)->visibleTo($user)->where('done', true)->whereNotNull('estimate_minutes')
            ->orderByDesc('completed_at')->limit(500)->toBase()->get(['title', 'estimate_minutes']) as $done) {
            $known[self::key((string) $done->title)] ??= (int) $done->estimate_minutes;
        }

        $unknown->each(function (Item $task) use ($known): void {
            $task->learnedMinutes = $known[self::key((string) $task->title)] ?? null;
        });
    }

    /**
     * Keeps how long a task took, also for its open siblings of the same name (the next one of a series).
     */
    public static function save(Item $task, User $user, int $minutes): void
    {
        $task->update(['estimate_minutes' => $minutes]);

        Item::query()->forHousehold($task->household_id)->ofType(Item::TYPE_TODO)->visibleTo($user)->where('done', false)->whereNull('start_time')
            ->whereRaw('LOWER(title) = ?', [mb_strtolower((string) $task->title)])->get()
            ->each(fn (Item $next) => $next->update(['estimate_minutes' => $minutes]));
    }

    private static function key(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)));
    }
}
