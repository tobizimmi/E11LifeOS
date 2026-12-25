<?php

namespace App\Support\Life;

use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\CalendarEvents;
use Illuminate\Support\Carbon;

/**
 * The weekly talk of a household: ten minutes through dates, meals, open tasks and responsibilities.
 */
class WeekSync
{
    public const DAYS = 7;

    /** Offered again when the last talk is so many days ago. */
    private const REPEAT_DAYS = 5;

    /**
     * Due from Friday to Sunday, for households of at least two.
     */
    public static function due(User $user, Household $household): bool
    {
        $last = ($user->nav_preferences ?? [])['week_sync'] ?? null;

        return today()->isoWeekday() >= 5 && $household->members()->count() > 1
            && ($last === null || Carbon::parse($last)->lte(today()->subDays(self::REPEAT_DAYS)));
    }

    /**
     * Done together, so it counts for every member.
     */
    public static function finish(Household $household): void
    {
        foreach ($household->members()->with('user')->get() as $member) {
            if ($member->user instanceof User) {
                $member->user->forceFill(['nav_preferences' => ['week_sync' => today()->toDateString()] + ($member->user->nav_preferences ?? [])])->save();
            }
        }
    }

    /**
     * Appointments of the next days this member sees, by day.
     *
     * @return array<string, list<array{date: string, end: ?string, time: ?string, source: string, title: string, url: string, task_id: ?int, overdue: bool}>>
     */
    public static function dates(User $user, int $householdId): array
    {
        $sources = array_values(array_diff(array_keys(CalendarEvents::sources($user)), [CalendarEvents::TASKS, CalendarEvents::MEALS, CalendarEvents::PORTFOLIO]));
        $days = array_fill_keys(array_map(fn (int $offset): string => today()->addDays($offset)->toDateString(), range(0, self::DAYS - 1)), []);

        foreach (CalendarEvents::between($user, $householdId, today(), today()->addDays(self::DAYS - 1), $sources) as $event) {
            if (isset($days[$event['date']])) {
                $days[$event['date']][] = $event;
            }
        }

        return $days;
    }

    /**
     * Shared tasks to talk about: due within the week or overdue, then the ones nobody has.
     *
     * @return list<array{task: Item, due: string, person: ?int}>
     */
    public static function tasks(int $householdId, int $limit = 15): array
    {
        $collection = Collection::tasksFor($householdId)->load('properties');
        $due = $collection->systemProperty('due');
        $assignee = $collection->systemProperty('assignee');
        $until = today()->addDays(self::DAYS)->toDateString();

        return array_values(Item::query()->where('household_id', $householdId)->where('collection_id', $collection->id)->ofType(Item::TYPE_TODO)
            ->where('visibility', Item::VISIBILITY_SHARED)->where('done', false)->orderBy('position')->limit(1000)->get()
            ->map(fn (Item $task): array => ['task' => $task, 'due' => $due ? (string) $task->propertyValue($due) : '', 'person' => $assignee ? ((int) $task->propertyValue($assignee) ?: null) : null])
            ->filter(fn (array $row): bool => ($row['due'] !== '' && $row['due'] <= $until) || $row['person'] === null)
            ->sortBy(fn (array $row): string => ($row['due'] ?: '9999').($row['person'] === null ? '0' : '1'))
            ->take($limit)->all());
    }
}
