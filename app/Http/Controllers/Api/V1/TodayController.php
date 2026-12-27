<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection as TaskCollection;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingListEntry;
use App\Support\Addons;
use App\Support\Finance\Budgets;
use App\Support\QuickCapture;
use App\Support\Security\ApiTaskLens;
use App\Support\Security\Vault;
use App\Support\SmartCapture;
use App\Support\SmartHome\EnergyRecorder;
use App\Support\Today\DayLoad;
use App\Support\Today\Decisions;
use App\Support\Today\Replan;
use App\Support\TodayView;
use App\Support\Weather;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mobile API for the start screen and the home screen widgets: "my day", the one input for
 * everything and a compact summary for widgets.
 */
class TodayController extends ApiController
{
    /**
     * "My day": timeline of today, what comes next, overdue and done tasks, tomorrow in the evening.
     */
    public function today(): JsonResponse
    {
        $user = $this->user();
        $today = TodayView::for($user, $this->household()->id, hiddenTaskIds: ApiTaskLens::workTaskIds($this->household()->id));

        return $this->ok([
            'mode' => $today['mode'],
            'title' => $today['title'],
            'next' => $today['next'] ? $this->event($today['next']) : null,
            'minutes_until_next' => $today['minutesUntilNext'],
            'overdue' => $today['overdue'],
            'done' => $today['done'],
            'events' => array_map(fn (array $event) => $this->event($event) + ['past' => $event['past']], $today['events']),
            'tomorrow' => array_map(fn (array $event) => $this->event($event), $today['tomorrow']),
            'decisions' => Decisions::for($user, $this->household()->id),
            'day_minutes' => DayLoad::minutes($user),
            'weather' => $this->weather(),
            'next_steps' => GrowthController::nextSteps($user),
            'budgets' => $this->tightBudgets(),
        ]);
    }

    /**
     * Carries out the ready-made action of a decision ("done", "tomorrow", "approve", "later").
     */
    public function decide(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40', 'regex:/^[a-z]+(:\\d+)?$/'], 'action' => ['required', 'in:done,today,tomorrow,saturday,approve,later,accept,back,along']]);

        if (preg_match('/^(?:task|given):(\\d+)$/', $data['key'], $match) && $task = $this->tasks([(int) $match[1]])->first()) {
            ApiTaskLens::guard($task);
        }

        $result = Decisions::decide($this->user(), $this->household()->id, $data['key'], $data['action']);
        abort_if($result === null, 404, __('This entry no longer exists.'));

        return $this->ok($result);
    }

    /**
     * The suggestion for everything that needs a new day.
     */
    public function plan(): JsonResponse
    {
        return $this->ok(Replan::suggest($this->user(), $this->household()->id)->map(fn (array $row): array => ['task_id' => $row['task']->id, 'title' => $row['task']->title, 'private' => $row['task']->isPrivate()] + array_diff_key($row, ['task' => true]))->all());
    }

    /**
     * Moves tasks to new days (date null: none); returns what "undo" needs.
     */
    public function replan(Request $request): JsonResponse
    {
        $data = $request->validate(['tasks' => ['required', 'array', 'max:50'], 'tasks.*.id' => ['required', 'integer'], 'tasks.*.date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']]);
        $items = $this->tasks(array_column($data['tasks'], 'id'));
        $items->each(ApiTaskLens::guard(...));
        $undo = [];

        foreach ($data['tasks'] as $row) {
            if ($task = $items->get($row['id'])) {
                $undo[] = Replan::move($task, $row['date'] ?? null);
            }
        }

        return $this->ok(['moved' => count($undo), 'undo' => $undo]);
    }

    /**
     * Takes moves back; `tasks` is what `today/plan` or `today/decide` answered under `undo`.
     */
    public function undoMoves(Request $request): JsonResponse
    {
        $moves = $request->validate([
            'tasks' => ['required', 'array', 'max:200'],
            'tasks.*.id' => ['required', 'integer'],
            'tasks.*.due' => ['nullable', 'date_format:Y-m-d'],
            'tasks.*.time' => ['nullable', 'date_format:H:i'],
            'tasks.*.postponed' => ['required', 'integer', 'between:0,999'],
        ])['tasks'];
        $items = $this->tasks(array_column($moves, 'id'));
        $items->each(ApiTaskLens::guard(...));

        foreach ($moves as $move) {
            if ($task = $items->get($move['id'])) {
                Replan::back($task, ['id' => $task->id, 'due' => $move['due'] ?? null, 'time' => $move['time'] ?? null, 'postponed' => (int) $move['postponed']]);
            }
        }

        return $this->ok(['restored' => $items->count()]);
    }

    /**
     * Gives a task that keeps being postponed to somebody else in the household.
     */
    public function handOver(Request $request): JsonResponse
    {
        $data = $request->validate(['task' => ['required', 'integer'], 'member' => ['required', 'integer']]);
        $task = $this->tasks([$data['task']])->first() ?? abort(404, __('This entry no longer exists.'));
        ApiTaskLens::guard($task);
        $collection = $task->collection;
        $property = $collection instanceof TaskCollection ? $collection->systemProperty('assignee') : null;
        abort_if($property === null || $task->isPrivate() || ! isset(QuickCapture::members($this->household()->id)[$data['member']]), 422);

        $task->setPropertyValue($property, (int) $data['member']);
        $task->setPostponed(0);
        $task->save();

        return $this->ok();
    }

    /**
     * How much time the member has for tasks on a day.
     */
    public function dayMinutes(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:weekday,weekend'], 'minutes' => ['required', Rule::in(DayLoad::CHOICES)]]);
        DayLoad::save($this->user(), $data['kind'], (int) $data['minutes']);

        return $this->ok(DayLoad::minutes($this->user()->refresh()));
    }

    /**
     * What a text would become, without saving anything (for the hint while typing).
     */
    public function capturePreview(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);

        return $this->ok(SmartCapture::preview($this->user(), $this->household()->id, $data['text']));
    }

    /**
     * One line of text, filed where it belongs (shopping list, expense, device, task or inbox).
     */
    public function capture(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500'], 'private' => ['sometimes', 'boolean']]);
        $household = $this->household();
        $kind = SmartCapture::preview($this->user(), $household->id, $data['text']);
        $message = SmartCapture::capture($this->user(), $household->id, $data['text'], (bool) ($data['private'] ?? false));
        abort_if($message === null, 422, __('Please enter a title.'));

        return $this->ok(['kind' => $kind['kind'], 'label' => $kind['label'], 'message' => $message], 201);
    }

    /**
     * Small summary for home screen widgets (one request, few fields).
     */
    public function widgets(): JsonResponse
    {
        $user = $this->user();
        $household = $this->household();
        $today = TodayView::for($user, $household->id, hiddenTaskIds: ApiTaskLens::workTaskIds($household->id));
        $energy = $user->canUseAddon(Addons::SMART_HOME) && ! Vault::hidesArea($user, Vault::SMART_HOME) ? EnergyRecorder::latest($household->id) : [];

        return $this->ok([
            'next' => $today['next'] ? $this->event($today['next']) : null,
            'minutes_until_next' => $today['minutesUntilNext'],
            'events_today' => count($today['events']),
            'overdue' => $today['overdue'],
            'shopping_open' => ShoppingListEntry::where('household_id', $household->id)->where('checked', false)->count(),
            'energy' => $energy === [] ? null : ['pv' => $energy['pv'] ?? null, 'home' => $energy['home'] ?? null, 'grid' => $energy['grid'] ?? null, 'battery_soc' => $energy['batterySoc'] ?? null],
            'weather' => $this->weather(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{date: string, time: ?string, source: string, title: string, url: string, task_id: ?int, overdue: bool}
     */
    private function event(array $event): array
    {
        return ['date' => $event['date'], 'time' => $event['time'], 'source' => $event['source'], 'title' => $event['title'], 'url' => $event['url'], 'task_id' => $event['task_id'], 'overdue' => $event['overdue']];
    }

    /**
     * @return array{icon: string, label: string, min: mixed, max: mixed, rain: mixed}|null
     */
    private function weather(): ?array
    {
        $user = $this->user();

        if ($user->weather_latitude === null || $user->weather_longitude === null) {
            return null;
        }

        $weather = Weather::stored($user->weather_latitude, $user->weather_longitude);

        return $weather ? ['icon' => $weather['icon'], 'label' => $weather['label'], 'min' => $weather['min'], 'max' => $weather['max'], 'rain' => $weather['rain']] : null;
    }

    /**
     * Budgets of this month that are nearly used up (80 % or more) or overspent.
     *
     * @return list<array{label: string, icon: string, percent: float, remaining: float}>
     */
    private function tightBudgets(): array
    {
        if (! $this->user()->canUseAddon(Addons::FINANCE) || Vault::hidesArea($this->user(), Vault::FINANCE)) {
            return [];
        }

        $tight = array_filter(Budgets::status($this->user(), $this->household()->id), fn (array $row) => $row['percent'] >= 80 || $row['remaining'] < 0);

        return array_map(fn (array $row) => ['label' => $row['label'], 'icon' => $row['icon'], 'percent' => $row['percent'], 'remaining' => $row['remaining']], array_slice(array_values($tight), 0, 3));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Item>
     */
    private function tasks(array $ids): Collection
    {
        return Item::query()->forHousehold($this->household()->id)->ofType(Item::TYPE_TODO)->visibleTo($this->user())->with('collection.properties')->findMany($ids)->keyBy('id');
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
