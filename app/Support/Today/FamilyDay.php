<?php

namespace App\Support\Today;

use App\Models\FocusEntry;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\User;
use App\Support\CalendarEvents;
use App\Support\TaskContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "My day" of everybody in the household side by side: who has time, and who takes what. Nobody sees more
 * than elsewhere: what is private to a member is left out, unless that member shows it as "busy" – then
 * with its time and duration, never with a title.
 *
 * @phpstan-type Row array{key: string, kind: string, id: ?int, title: string, time: ?string, minutes: int, url: ?string}
 * @phpstan-type Column array{id: int, name: string, me: bool, planned: int, free: int, left: int, shares: bool, rows: list<Row>, busy: list<array{time: ?string, minutes: int}>}
 */
class FamilyDay
{
    private readonly string $day;

    public function __construct(private readonly User $viewer, private readonly int $householdId, private readonly Carbon $date)
    {
        $this->day = $date->toDateString();
    }

    public static function isPossible(int $householdId): bool
    {
        return HouseholdMember::where('household_id', $householdId)->count() > 1;
    }

    public static function showsBusy(User $user): bool
    {
        return (bool) (($user->nav_preferences ?? [])['family_busy'] ?? false);
    }

    public static function saveBusy(User $user, bool $on): void
    {
        $user->forceFill(['nav_preferences' => ['family_busy' => $on] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * @return array{date: string, members: list<Column>, open: list<Row>}
     */
    public function show(): array
    {
        $members = HouseholdMember::where('household_id', $this->householdId)->with('user')->get()->pluck('user')->filter()
            ->sortBy(fn (User $user): array => [$user->id === $this->viewer->id ? 0 : 1, $user->name])->values();
        $mine = new OpenTasks($this->viewer, $this->householdId, TaskContext::PERSONAL);
        $seen = $this->visible();
        $events = [];

        foreach ($this->eventsOf($this->viewer) as $event) {
            $events[$this->eventKey($event)] = $event['title'];
        }

        return [
            'date' => $this->day,
            'members' => array_values($members->map(fn (User $member): array => $this->column($member, $seen, $events))->all()),
            'open' => array_values($mine->on($this->day)->filter(fn (Item $task): bool => ! $task->isPrivate() && $this->assignee($task) === null)->map($this->taskRow(...))->all()),
        ];
    }

    /**
     * Gives a shared task to a member (null: open for everybody); returns who had it.
     */
    public function give(int $taskId, ?int $memberId): ?int
    {
        $task = $this->visible()->get($taskId) ?? abort(404);
        abort_if($memberId !== null && ! HouseholdMember::where('household_id', $this->householdId)->where('user_id', $memberId)->exists(), 422);
        $property = TaskHandover::assigneeProperty($task) ?? abort(422);
        $before = $this->assignee($task);

        if ($before !== $memberId) {
            // The observer tells the member and marks who gave it.
            $task->setPropertyValue($property, $memberId);
            $task->setPostponed(0);
            $task->save();
        }

        return $before;
    }

    /**
     * @param  Collection<int, Item>  $seen  shared tasks the viewer sees, by id
     * @param  array<string, string>  $events  titles of the appointments the viewer sees, as the viewer sees them
     * @return Column
     */
    private function column(User $member, Collection $seen, array $events): array
    {
        $isMe = $member->id === $this->viewer->id;
        $showsBusy = $isMe || self::showsBusy($member);
        $rows = [];
        $busy = [];
        $times = [];
        $planned = 0;

        foreach ($this->eventsOf($member) as $event) {
            if ($isMe || isset($events[$this->eventKey($event)])) {
                $rows[] = ['key' => 'event:'.md5($event['title'].$event['time']), 'kind' => 'event', 'id' => null, 'title' => $events[$this->eventKey($event)] ?? $event['title'], 'time' => $event['time'], 'minutes' => 0, 'url' => $isMe ? $event['url'] : null];
            } elseif ($event['time'] !== null && $showsBusy) {
                $busy[] = ['time' => $event['time'], 'minutes' => 0];
            } else {
                continue;
            }

            if ($event['time'] !== null) {
                $times[] = $event['time'];
            }
        }

        foreach ((new OpenTasks($member, $this->householdId, TaskContext::PERSONAL))->on($this->day) as $task) {
            // What nobody has is not anybody's time yet.
            if (! $task->isPrivate() && $this->assignee($task) === null) {
                continue;
            }

            if ($isMe || $seen->has($task->id)) {
                $rows[] = $this->taskRow($task);
            } elseif ($showsBusy) {
                $busy[] = ['time' => $task->start_time ?? $task->due_time, 'minutes' => DayLoad::of($task)];
            } else {
                continue;
            }

            $planned += DayLoad::of($task);
        }

        foreach ($showsBusy ? FocusEntry::query()->forDay($member, $this->householdId, $this->day)->whereNotNull('kind')->where('done', false)->orderBy('position')->get() : [] as $block) {
            $time = $block->start_minute !== null ? sprintf('%02d:%02d', intdiv($block->start_minute, 60), $block->start_minute % 60) : null;
            $planned += $block->duration_minutes;

            if ($isMe) {
                $rows[] = ['key' => 'block:'.$block->id, 'kind' => (string) $block->kind, 'id' => null, 'title' => $block->title, 'time' => $time, 'minutes' => $block->duration_minutes, 'url' => null];
            } else {
                $busy[] = ['time' => $time, 'minutes' => $block->duration_minutes];
            }
        }

        if ($showsBusy) {
            $planned += DayLoad::travel($this->date, TravelTimes::between($member, $this->householdId, $this->date, $this->date)[$this->day] ?? []);
        }

        usort($rows, fn (array $a, array $b): int => [$a['time'] ?? '99', $a['title']] <=> [$b['time'] ?? '99', $b['title']]);
        usort($busy, fn (array $a, array $b): int => ($a['time'] ?? '99') <=> ($b['time'] ?? '99'));
        $free = DayLoad::free($member, $this->date, $times);

        return ['id' => $member->id, 'name' => $member->name, 'me' => $isMe, 'planned' => $planned, 'free' => $free, 'left' => $free - $planned, 'shares' => $showsBusy, 'rows' => $rows, 'busy' => $busy];
    }

    /**
     * Shared open tasks of the private life the viewer sees, whoever has them.
     *
     * @return Collection<int, Item>
     */
    private function visible(): Collection
    {
        return Item::query()->forHousehold($this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->viewer)->where('visibility', Item::VISIBILITY_SHARED)
            ->inTaskLens(TaskContext::PERSONAL, $this->householdId)->where('done', false)->with('collection.properties')->limit(2000)->get()->toBase()->keyBy('id');
    }

    private function assignee(Item $task): ?int
    {
        $property = TaskHandover::assigneeProperty($task);

        return $property ? ((int) $task->propertyValue($property) ?: null) : null;
    }

    /**
     * @return Row
     */
    private function taskRow(Item $task): array
    {
        return ['key' => 'task:'.$task->id, 'kind' => $task->isPrivate() ? 'private' : 'task', 'id' => $task->id, 'title' => (string) $task->title, 'time' => $task->start_time ?? $task->due_time, 'minutes' => DayLoad::of($task), 'url' => route('tasks.index', ['task' => $task->id])];
    }

    /**
     * @return list<array{date: string, end: ?string, time: ?string, source: string, title: string, url: string, task_id: ?int, overdue: bool}>
     */
    private function eventsOf(User $member): array
    {
        $sources = array_values(array_diff(array_keys(CalendarEvents::sources($member)), [CalendarEvents::TASKS, CalendarEvents::MEALS, CalendarEvents::PORTFOLIO]));

        return CalendarEvents::between($member, $this->householdId, $this->date->copy(), $this->date->copy(), $sources);
    }

    /**
     * A shared calendar carries the name of its owner for the others, so only the appointment counts.
     *
     * @param  array{time: ?string, title: string, source: string}  $event
     */
    private function eventKey(array $event): string
    {
        return $event['source'].'|'.$event['time'].'|'.preg_replace('/ \([^()]*\)$/u', '', $event['title']);
    }
}
