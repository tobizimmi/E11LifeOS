<?php

namespace App\Support\Today;

use App\Models\Item;
use App\Models\ItemActivity;
use App\Models\User;
use App\Support\Life\HabitTracker;
use App\Support\TaskContext;
use App\Support\WebPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Looking back on Sunday and ahead to the new week: what got done, what keeps being put off, and a plan
 * that spreads what is left over the days with time. Nothing moves before the member accepts it.
 *
 * @phpstan-type Row array{id: int, title: string, minutes: int, due: ?string, postponed: int, date: string, reason: string}
 */
class WeekReview
{
    private const PER_DAY = 3;

    /** Important tasks without a date that get a day in the new week. */
    private const MAX_UNDATED = 3;

    private const MAX_ROWS = 15;

    /** From this many times on something "keeps being put off". */
    private const OFTEN = 2;

    private readonly OpenTasks $tasks;

    public function __construct(private readonly User $user, private readonly int $householdId, private readonly string $lens = TaskContext::PERSONAL)
    {
        $this->tasks = new OpenTasks($user, $householdId, $lens);
    }

    // ── When ─────────────────────────────────────────────────────────────

    /**
     * On Sunday, and on Monday for whoever missed it; once a week.
     */
    public static function due(User $user): bool
    {
        $last = ($user->nav_preferences ?? [])['week_review'] ?? null;

        return in_array(today()->isoWeekday(), [1, 7], true) && ($last === null || $last < today()->subDays(2)->toDateString());
    }

    public static function finish(User $user): void
    {
        $user->forceFill(['nav_preferences' => ['week_review' => today()->toDateString()] + ($user->nav_preferences ?? [])])->save();
    }

    public static function reminds(User $user): bool
    {
        return (bool) (($user->nav_preferences ?? [])['week_review_push'] ?? true);
    }

    public static function saveReminds(User $user, bool $on): void
    {
        $user->forceFill(['nav_preferences' => ['week_review_push' => $on] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * Sunday evening; nothing for members who do not work with tasks.
     */
    public static function remind(User $user, WebPush $webPush): bool
    {
        $household = $user->currentHousehold();

        if (! $household || ! self::reminds($user) || ! self::due($user) || WebPush::inQuietHours($user)) {
            return false;
        }

        $review = new self($user, $household->id);
        $done = count($review->done());
        $open = count($review->plan());

        if ($done + $open === 0) {
            return false;
        }

        $webPush->send($user, '🗓️ '.__('Your week in review'), implode(' · ', array_filter([
            $done > 0 ? trans_choice(':count task done|:count tasks done', $done) : null,
            $open > 0 ? trans_choice(':count wants a day in the new week|:count want a day in the new week', $open) : null,
        ])), route('tasks.week'), onTime: true);

        return true;
    }

    // ── Looking back ─────────────────────────────────────────────────────

    /**
     * What this member finished in the last seven days, latest first; a repeating task counts each time.
     *
     * @return list<array{title: string, day: string}>
     */
    public function done(int $weeksAgo = 0): array
    {
        $until = now()->subDays(7 * $weeksAgo);
        $from = $until->copy()->subDays(7);
        $own = Item::query()->forHousehold($this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->user)->inTaskLens($this->lens, $this->householdId);
        $finished = (clone $own)->where('done', true)->where('completed_at', '>', $from)->where('completed_at', '<=', $until)->with('collection.properties')->limit(500)->get()->toBase()
            ->filter(function (Item $task): bool {
                $property = TaskHandover::assigneeProperty($task);

                return (int) (($property ? $task->propertyValue($property) : null) ?: $task->created_by) === $this->user->id;
            })
            ->map(fn (Item $task): array => ['title' => (string) $task->title, 'at' => (string) $task->completed_at]);
        $repeated = ItemActivity::query()->where('user_id', $this->user->id)->where('action', 'completed')->where('created_at', '>', $from)->where('created_at', '<=', $until)
            ->whereNotNull('details')->with('item')->whereIn('item_id', (clone $own)->select('id'))->limit(500)->get()->toBase()
            ->filter(fn (ItemActivity $activity): bool => (bool) ($activity->details['repeating'] ?? false))
            ->map(fn (ItemActivity $activity): array => ['title' => (string) $activity->item?->title, 'at' => (string) $activity->created_at]);

        return array_values($finished->concat($repeated)->sortByDesc('at')->map(fn (array $row): array => ['title' => $row['title'], 'day' => Carbon::parse($row['at'])->translatedFormat('D')])->all());
    }

    /**
     * Open tasks that got a later day again and again, the worst first.
     *
     * @return list<array{id: int, title: string, postponed: int}>
     */
    public function postponed(): array
    {
        return array_values($this->tasks->all->filter(fn (Item $task): bool => $task->postponed() >= self::OFTEN)
            ->sortByDesc(fn (Item $task): int => $task->postponed())->take(5)
            ->map(fn (Item $task): array => ['id' => $task->id, 'title' => (string) $task->title, 'postponed' => $task->postponed()])->all());
    }

    /**
     * @return list<string>
     */
    public function habits(): array
    {
        return HabitTracker::weekLines($this->user);
    }

    // ── Looking ahead ────────────────────────────────────────────────────

    /**
     * The days of the plan: tomorrow and the six after it.
     *
     * @return array<string, array{planned: int, free: int, tasks: int, appointments: int}>
     */
    public function days(): array
    {
        return array_slice(DayLoad::days($this->tasks, 8), 1, 7, true);
    }

    /**
     * What is overdue or left from today and the most important undated tasks, each with a day that has time.
     *
     * @return list<Row>
     */
    public function plan(): array
    {
        $left = $this->tasks->overdue()->concat($this->tasks->on(today()->toDateString()))->reject($this->isSettled(...));
        $undated = $this->tasks->all->filter(fn (Item $task): bool => $this->tasks->dueOn($task) === '' && $this->tasks->rank($task) === 0)->take(self::MAX_UNDATED);
        /** @var Collection<int, Item> $candidates */
        $candidates = $left->concat($undated)->reject(fn (Item $task): bool => TaskHandover::giver($task) !== null)
            ->sortBy(fn (Item $task): array => [$this->tasks->rank($task), -$task->postponed(), $this->tasks->dueOn($task) ?: '9999'])->take(self::MAX_ROWS)->values();
        $days = $this->days();
        $added = array_fill_keys(array_keys($days), 0);
        $rows = [];

        foreach ($candidates as $task) {
            $minutes = DayLoad::of($task);
            $fits = array_filter($days, fn (array $day, string $date): bool => $added[$date] < self::PER_DAY && $minutes <= $day['free'] - $day['planned'], ARRAY_FILTER_USE_BOTH);

            // Every day is full: the one with the most room, so nothing is dropped silently.
            if ($fits === []) {
                $fits = $days;
                uksort($fits, fn (string $a, string $b): int => [$added[$a], $days[$a]['planned'] - $days[$a]['free']] <=> [$added[$b], $days[$b]['planned'] - $days[$b]['free']]);
            }

            $date = (string) array_key_first($fits);
            $days[$date]['planned'] += $minutes;
            $added[$date]++;
            $due = $this->tasks->dueOn($task);
            $rows[] = [
                'id' => $task->id, 'title' => (string) $task->title, 'minutes' => $minutes, 'due' => $due ?: null, 'postponed' => $task->postponed(), 'date' => $date,
                'reason' => match (true) {
                    $due === '' => __('important, without a date'),
                    $due < today()->toDateString() => __('overdue since :date', ['date' => Carbon::parse($due)->translatedFormat('j. M')]),
                    default => __('left from today'),
                },
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows;
    }

    /**
     * Shopping and what has a time today still happens today.
     */
    private function isSettled(Item $task): bool
    {
        return $this->tasks->dueOn($task) === today()->toDateString() && ($task->start_time !== null || $task->due_time !== null || $task->shopping_list_id !== null);
    }

    /**
     * Puts the tasks on their days (null: leave it as it is) and closes the review; returns what "undo" needs.
     *
     * @param  array<int, ?string>  $days  by task id
     * @return list<array{id: int, due: ?string, time: ?string, postponed: int}>
     */
    public function accept(array $days): array
    {
        $undo = [];
        $open = $this->tasks->all->keyBy('id');

        foreach (array_slice($days, 0, 50, true) as $id => $date) {
            $task = $open->get($id);

            if ($task && $date !== null && Replan::isDay($date) && $this->tasks->dueOn($task) !== $date) {
                $undo[] = Replan::move($task, $date);
            }
        }

        self::finish($this->user);

        return $undo;
    }
}
