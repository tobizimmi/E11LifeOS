<?php

namespace App\Support\Today;

use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\User;
use App\Support\Addons;
use App\Support\CalendarEvents;
use App\Support\Life\HabitTracker;
use App\Support\Shopping\ShoppingTrip;
use App\Support\TaskContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One day in one place: appointments, tasks, shopping and blocks such as cooking or a way, against the
 * time the member has. The day of a task is its due date, so everything else in the app shows the same;
 * the most important ones and the blocks are kept with the focus of the day (FocusEntry).
 *
 * @phpstan-type Entry array{key: string, kind: string, id: ?int, title: string, time: ?string, minutes: int, done: bool, top: bool, hint: ?string, url: ?string, list_id: ?int}
 * @phpstan-type Block array{kind: string, ref_id: ?int, title: string, minutes: int, icon: string}
 * @phpstan-type Pick array{id: int, title: string, minutes: int, reason: string}
 * @phpstan-type Undo array{id: int, due: ?string, time: ?string, postponed: int}
 */
class DayPlan
{
    public const COOK = 'cook';

    public const HABIT = 'habit';

    public const WAY = 'way';

    public const OWN = 'own';

    public const KINDS = [self::COOK, self::HABIT, self::WAY, self::OWN];

    public const ICONS = [self::COOK => '🍳', self::HABIT => '🏃', self::WAY => '🚗', self::OWN => '📌'];

    /** Minutes offered for a block. */
    public const CHOICES = [10, 15, 20, 30, 45, 60, 90, 120];

    /** Up to here a task counts as something small for in between. */
    public const SMALL = 30;

    private const MAX_SMALL = 5;

    /** Tasks due within these days may be done ahead. */
    private const AHEAD = 2;

    private readonly OpenTasks $tasks;

    private readonly string $day;

    public function __construct(private readonly User $user, private readonly int $householdId, private readonly Carbon $date, private readonly string $lens = TaskContext::PERSONAL)
    {
        $this->tasks = new OpenTasks($user, $householdId, $lens);
        $this->day = $date->toDateString();
    }

    /**
     * The day as it stands: with a time in that order, then the most important, then the rest.
     *
     * @return array{date: string, load: array{planned: int, free: int, tasks: int, appointments: int}, timed: list<Entry>, open: list<Entry>, done: list<Entry>, blocks: list<Block>, errands: list<array{id: int, title: string}>}
     */
    public function show(): array
    {
        $entries = [...$this->events(), ...$this->ways(), ...$this->taskEntries(), ...$this->blockEntries()];
        $left = array_filter($entries, fn (array $entry): bool => ! $entry['done']);
        $timed = array_values(array_filter($left, fn (array $entry): bool => $entry['time'] !== null || $entry['kind'] === 'event'));
        usort($timed, fn (array $a, array $b): int => [$a['time'] ?? '', $a['title']] <=> [$b['time'] ?? '', $b['title']]);
        $open = array_filter($left, fn (array $entry): bool => $entry['time'] === null && $entry['kind'] !== 'event');

        return [
            'date' => $this->day,
            'load' => $this->load(),
            'timed' => $timed,
            'open' => [...array_values(array_filter($open, fn (array $entry): bool => $entry['top'])), ...array_values(array_filter($open, fn (array $entry): bool => ! $entry['top']))],
            'done' => array_values(array_filter($entries, fn (array $entry): bool => $entry['done'])),
            'blocks' => $this->offers(),
            'errands' => array_map(fn (Item $task): array => ['id' => $task->id, 'title' => (string) $task->title], Errands::for($this->tasks, $this->day)),
        ];
    }

    /**
     * @return array{planned: int, free: int, tasks: int, appointments: int}
     */
    private function load(): array
    {
        $days = (int) today()->diffInDays($this->date) + 1;

        return DayLoad::days($this->tasks, max(1, $days))[$this->day] ?? ['planned' => 0, 'free' => 0, 'tasks' => 0, 'appointments' => 0];
    }

    // ── Suggestion ───────────────────────────────────────────────────────

    /**
     * A plan to say yes to: up to three important tasks and small ones that fit into the time left. What
     * has a time, the shopping of the day and blocks are settled and only take their time.
     *
     * @param  list<int>  $without  tasks the member does not want here
     * @return array{top: list<Pick>, small: list<Pick>, spare: list<Pick>, free: int, movable: list<int>}
     */
    public function suggest(array $without = []): array
    {
        $candidates = $this->candidates()->reject(fn (Item $task): bool => in_array($task->id, $without, true));
        $left = $free = $this->freeForPicks();
        $top = [];
        $small = [];

        foreach ($candidates as $task) {
            $minutes = DayLoad::of($task);

            // The first one always: a day without anything important is no plan.
            if (count($top) < FocusEntry::MAX_MITS && ($top === [] || $minutes <= $left) && ($this->tasks->rank($task) < 2 || $this->isDue($task))) {
                $top[] = $task;
                $left -= $minutes;
            }
        }

        foreach ($candidates as $task) {
            $minutes = DayLoad::of($task);

            if (count($small) < self::MAX_SMALL && $minutes <= self::SMALL && $minutes <= $left && ! in_array($task, $top, true)) {
                $small[] = $task;
                $left -= $minutes;
            }
        }

        $chosen = [...$top, ...$small];

        return [
            'top' => array_map($this->pick(...), $top),
            'small' => array_map($this->pick(...), $small),
            'spare' => array_values($candidates->reject(fn (Item $task): bool => in_array($task, $chosen, true))->take(20)->map($this->pick(...))->all()),
            'free' => $free,
            'movable' => array_values($this->movable()->pluck('id')->all()),
        ];
    }

    /**
     * Puts the chosen tasks on the day and stars the important ones; returns what "undo" needs.
     *
     * @param  list<int>  $top
     * @param  list<int>  $small
     * @param  bool  $clear  what else is due on the day moves to the next one
     * @return list<Undo>
     */
    public function apply(array $top, array $small, bool $clear = false): array
    {
        $undo = [];
        $open = $this->tasks->all->keyBy('id');
        $chosen = array_values(array_unique([...array_slice($top, 0, FocusEntry::MAX_MITS), ...$small]));

        foreach ($chosen as $id) {
            if (($task = $open->get($id)) && $this->tasks->dueOn($task) !== $this->day) {
                $undo[] = Replan::move($task, $this->day);
            }
        }

        if ($clear) {
            foreach ($this->movable()->reject(fn (Item $task): bool => in_array($task->id, $chosen, true)) as $task) {
                $undo[] = Replan::move($task, $this->date->copy()->addDay()->toDateString());
            }
        }

        $this->focus()->whereNotNull('item_id')->update(['is_mit' => false]);

        foreach (array_slice($top, 0, FocusEntry::MAX_MITS) as $id) {
            if ($task = $open->get($id)) {
                $this->star($task, true);
            }
        }

        return $undo;
    }

    /**
     * Marks a task as one of the three important ones of the day; false when there are three already.
     */
    public function setTop(int $taskId, bool $on): bool
    {
        $task = $this->tasks->all->firstWhere('id', $taskId);

        if (! $task || ($on && count($this->topIds(open: true)) >= FocusEntry::MAX_MITS)) {
            return false;
        }

        $this->star($task, $on);

        return true;
    }

    private function star(Item $task, bool $on): void
    {
        $entry = $this->focus()->where('item_id', $task->id)->first();

        if ($entry) {
            $entry->update(['is_mit' => $on]);
        } elseif ($on) {
            FocusEntry::create([
                'household_id' => $this->householdId, 'user_id' => $this->user->id, 'item_id' => $task->id, 'date' => $this->day,
                'title' => $task->title, 'is_mit' => true, 'duration_minutes' => DayLoad::of($task), 'position' => (int) $this->focus()->max('position') + 1,
            ]);
        }
    }

    /**
     * The errands of the next days join the shopping of this one.
     *
     * @return list<Undo>
     */
    public function takeErrands(): array
    {
        return Errands::takeAlong($this->tasks, $this->day);
    }

    /**
     * How long a finished task really took; the next one of that name knows it.
     */
    public function setDuration(int $taskId, int $minutes): void
    {
        abort_unless($minutes >= 5 && $minutes <= 480, 422);
        Durations::save($this->finished()->findOrFail($taskId), $this->user, $minutes);
    }

    /**
     * @return Builder<Item>
     */
    private function finished(): Builder
    {
        return Item::query()->forHousehold($this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->user)->inTaskLens($this->lens, $this->householdId)
            ->where('done', true)->where('completed_at', '>=', today());
    }

    // ── Blocks ───────────────────────────────────────────────────────────

    public function addBlock(string $kind, string $title, int $minutes, ?string $time = null, ?int $refId = null): FocusEntry
    {
        abort_unless(in_array($kind, self::KINDS, true) && trim($title) !== '', 422);

        // Only what is really there for this member.
        if ($refId !== null && ! collect($this->offers())->contains(fn (array $offer): bool => $offer['kind'] === $kind && $offer['ref_id'] === $refId)) {
            abort(422);
        }

        return FocusEntry::create([
            'household_id' => $this->householdId, 'user_id' => $this->user->id, 'date' => $this->day, 'kind' => $kind, 'ref_id' => $refId,
            'title' => mb_substr(trim($title), 0, 255), 'duration_minutes' => max(5, min(480, $minutes)), 'start_minute' => self::minute($time),
            'position' => (int) $this->focus()->max('position') + 1,
        ]);
    }

    public function toggleBlock(int $id): void
    {
        $block = $this->focus()->whereNotNull('kind')->findOrFail($id);
        $block->update(['done' => ! $block->done]);
        $habit = $block->kind === self::HABIT ? Habit::where('user_id', $this->user->id)->whereNull('archived_at')->find($block->ref_id) : null;

        // Ticking it off here ticks the habit as well.
        if ($habit && $block->done && ! $this->date->isFuture() && ! $habit->isFulfilledBy(HabitTracker::logs(new Collection([$habit]))[$habit->id][$this->day] ?? 0)) {
            HabitTracker::tap($habit, $this->date->copy());
        }
    }

    public function setBlockTime(int $id, ?string $time): void
    {
        $this->focus()->whereNotNull('kind')->findOrFail($id)->update(['start_minute' => self::minute($time)]);
    }

    public function removeBlock(int $id): void
    {
        $this->focus()->whereNotNull('kind')->findOrFail($id)->delete();
    }

    /**
     * Minutes of the open blocks per day, for the load of the days.
     *
     * @return array<string, int>
     */
    public static function blockMinutes(User $user, int $householdId, Carbon $from, Carbon $until): array
    {
        return FocusEntry::where('user_id', $user->id)->where('household_id', $householdId)->whereNotNull('kind')->where('done', false)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $until->toDateString())->get()
            ->groupBy(fn (FocusEntry $entry): string => $entry->date->toDateString())
            ->map(fn (Collection $entries): int => (int) $entries->sum('duration_minutes'))->all();
    }

    /**
     * What could be added with one tap: cooking what is on the meal plan, habits of the day, a way.
     *
     * @return list<Block>
     */
    private function offers(): array
    {
        $there = $this->focus()->whereNotNull('kind')->get();
        $isThere = fn (string $kind, int $refId): bool => $there->contains(fn (FocusEntry $entry): bool => $entry->kind === $kind && (int) $entry->ref_id === $refId);
        $offers = [];

        if ($this->user->canUseAddon(Addons::RECIPES)) {
            $meals = MealPlan::query()->visibleTo($this->user, $this->householdId)->with('recipe')->whereDate('date', $this->day)->whereIn('meal_type', ['lunch', 'dinner'])->get();

            foreach (MealPlan::withVisibleRecipes($meals, $this->user, $this->householdId) as $meal) {
                if (! $isThere(self::COOK, $meal->id)) {
                    $minutes = (int) $meal->recipe?->prep_time + (int) $meal->recipe?->cook_time;
                    $offers[] = ['kind' => self::COOK, 'ref_id' => $meal->id, 'title' => __('Cooking: :meal', ['meal' => $meal->recipe !== null ? $meal->recipe->title : $meal->title]), 'minutes' => $minutes > 0 ? min(240, $minutes) : 45, 'icon' => self::ICONS[self::COOK]];
                }
            }
        }

        foreach (HabitTracker::active($this->user)->filter(fn (Habit $habit): bool => $habit->isDueOn($this->date))->take(6) as $habit) {
            if (! $isThere(self::HABIT, $habit->id)) {
                $offers[] = ['kind' => self::HABIT, 'ref_id' => $habit->id, 'title' => $habit->name, 'minutes' => 30, 'icon' => $habit->icon ?: self::ICONS[self::HABIT]];
            }
        }

        $offers[] = ['kind' => self::WAY, 'ref_id' => null, 'title' => __('Way'), 'minutes' => 20, 'icon' => self::ICONS[self::WAY]];

        return $offers;
    }

    // ── What is on the day ───────────────────────────────────────────────

    /**
     * @return list<Entry>
     */
    private function events(): array
    {
        $sources = array_values(array_diff(array_keys(CalendarEvents::sources($this->user)), [CalendarEvents::TASKS, CalendarEvents::MEALS, CalendarEvents::PORTFOLIO]));

        return array_map(fn (array $event): array => [
            'key' => 'event:'.md5($event['title'].$event['time']), 'kind' => 'event', 'id' => null, 'title' => $event['title'], 'time' => $event['time'], 'minutes' => 0,
            'done' => false, 'top' => false, 'hint' => null, 'url' => $event['url'], 'list_id' => null,
        ], CalendarEvents::between($this->user, $this->householdId, $this->date->copy(), $this->date->copy(), $sources));
    }

    /**
     * When to leave for appointments with an address.
     *
     * @return list<Entry>
     */
    private function ways(): array
    {
        return array_map(fn (array $way): array => [
            'key' => 'leave:'.md5($way['title'].$way['time']), 'kind' => 'event', 'id' => null, 'title' => '🚗 '.__('Leave for: :title', ['title' => $way['title']]), 'time' => $way['leave'], 'minutes' => $way['minutes'],
            'done' => false, 'top' => false, 'hint' => $way['location'], 'url' => null, 'list_id' => null,
        ], TravelTimes::between($this->user, $this->householdId, $this->date, $this->date)[$this->day] ?? []);
    }

    /**
     * @return list<Entry>
     */
    private function taskEntries(): array
    {
        $top = $this->topIds();
        $tasks = $this->tasks->on($this->day);

        if ($this->date->isToday()) {
            $finished = $this->finished()->orderBy('completed_at')->limit(30)->get()->toBase();
            Durations::teach($finished, $this->user, $this->householdId);
            $tasks = $tasks->concat($finished);
        }

        $toBuy = ShoppingTrip::counts($tasks->pluck('shopping_list_id'));

        return array_values($tasks->map(fn (Item $task): array => [
            'key' => 'task:'.$task->id, 'kind' => 'task', 'id' => $task->id, 'title' => $task->title, 'time' => $task->start_time ?? $task->due_time, 'minutes' => DayLoad::of($task),
            'done' => (bool) $task->done, 'top' => in_array($task->id, $top, true),
            'hint' => $task->shopping_list_id ? trans_choice(':count item on the list|:count items on the list', $toBuy[$task->shopping_list_id] ?? 0) : null,
            'url' => $task->shopping_list_id ? route('shopping-list.index', ['list' => $task->shopping_list_id]) : route('tasks.index', ['task' => $task->id]),
            'list_id' => $task->shopping_list_id,
        ])->all());
    }

    /**
     * @return list<Entry>
     */
    private function blockEntries(): array
    {
        return array_values($this->focus()->whereNotNull('kind')->orderBy('position')->get()->map(fn (FocusEntry $entry): array => [
            'key' => 'block:'.$entry->id, 'kind' => (string) $entry->kind, 'id' => $entry->id, 'title' => $entry->title, 'time' => $entry->start_minute !== null ? sprintf('%02d:%02d', intdiv($entry->start_minute, 60), $entry->start_minute % 60) : null,
            'minutes' => $entry->duration_minutes, 'done' => $entry->done, 'top' => false, 'hint' => null, 'url' => null, 'list_id' => null,
        ])->all());
    }

    /**
     * @return list<int>
     */
    private function topIds(bool $open = false): array
    {
        $ids = $this->focus()->where('is_mit', true)->whereNotNull('item_id')->pluck('item_id')->map(fn (mixed $id): int => (int) $id);

        return array_values(($open ? $ids->intersect($this->tasks->on($this->day)->pluck('id')) : $ids)->all());
    }

    // ── Choosing ─────────────────────────────────────────────────────────

    /**
     * Tasks one can choose for the day, best first: importance, then what presses, then what was put off.
     *
     * @return Collection<int, Item>
     */
    private function candidates(): Collection
    {
        $until = $this->date->copy()->addDays(self::AHEAD)->toDateString();

        return $this->tasks->all
            ->filter(fn (Item $task): bool => ! $this->isSettled($task) && TaskHandover::giver($task) === null && $this->tasks->dueOn($task) <= $until)
            ->sortBy(fn (Item $task): array => [$this->tasks->rank($task), $this->press($task), -$task->postponed(), $this->tasks->dueOn($task), $task->position])->values();
    }

    /**
     * Has its place in the day already: a time, or the shopping planned for it.
     */
    private function isSettled(Item $task): bool
    {
        $time = $task->start_time ?? $task->due_time;

        return $task->shopping_list_id !== null || ($time !== null && $this->tasks->dueOn($task) >= $this->day);
    }

    /**
     * Due on the day without a fixed place in it.
     *
     * @return Collection<int, Item>
     */
    private function movable(): Collection
    {
        return $this->tasks->on($this->day)->reject($this->isSettled(...))->values();
    }

    private function freeForPicks(): int
    {
        $settled = $this->tasks->on($this->day)->filter($this->isSettled(...))->sum(DayLoad::of(...));

        return max(0, $this->load()['free'] - (int) $settled - (self::blockMinutes($this->user, $this->householdId, $this->date, $this->date)[$this->day] ?? 0));
    }

    private function isDue(Item $task): bool
    {
        return $this->tasks->dueOn($task) !== '' && $this->tasks->dueOn($task) <= $this->day;
    }

    /** 0 on the day, 1 late, 2 soon, 3 without a date. */
    private function press(Item $task): int
    {
        $due = $this->tasks->dueOn($task);

        return match (true) {
            $due === '' => 3,
            $due === $this->day => 0,
            $due < $this->day => 1,
            default => 2,
        };
    }

    /**
     * @return Pick
     */
    private function pick(Item $task): array
    {
        $due = $this->tasks->dueOn($task);
        $day = $due !== '' ? Carbon::parse($due)->translatedFormat('j. M') : '';

        return ['id' => $task->id, 'title' => $task->title, 'minutes' => DayLoad::of($task), 'reason' => implode(' · ', array_filter([
            $this->tasks->rank($task) === 0 ? __('important') : null,
            match ($this->press($task)) {
                0 => __('due on this day'),
                1 => $due < today()->toDateString() ? __('overdue since :date', ['date' => $day]) : __('due :date', ['date' => $day]),
                2 => __('due :date', ['date' => $day]),
                default => __('without a date'),
            },
            $task->postponed() >= Replan::ASK_AT ? trans_choice('postponed :count time|postponed :count times', $task->postponed()) : null,
        ]))];
    }

    /**
     * @return Builder<FocusEntry>
     */
    private function focus(): Builder
    {
        return FocusEntry::query()->forDay($this->user, $this->householdId, $this->day);
    }

    private static function minute(?string $time): ?int
    {
        return $time !== null && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $match) === 1 ? (int) $match[1] * 60 + (int) $match[2] : null;
    }
}
