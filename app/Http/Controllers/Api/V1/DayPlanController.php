<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FocusEntry;
use App\Support\Life\TripRoutes;
use App\Support\Today\DayPlan;
use App\Support\Today\FamilyDay;
use App\Support\Today\Replan;
use App\Support\Today\TravelTimes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * "My day" in the app: what is on a day, a suggestion for it and blocks such as cooking or a way.
 */
class DayPlanController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        return $this->ok($this->forDay($request)->show());
    }

    /**
     * Three important and some small tasks to say yes to; `without` are tasks the member swapped out.
     */
    public function suggestion(Request $request): JsonResponse
    {
        $data = $request->validate(['without' => ['sometimes', 'array', 'max:100'], 'without.*' => ['integer']]);

        return $this->ok($this->forDay($request)->suggest(array_map(intval(...), $data['without'] ?? [])));
    }

    /**
     * Accepts a plan; answers the day and what `today/undo` needs to take it back.
     */
    public function plan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'top' => ['present', 'array', 'max:'.FocusEntry::MAX_MITS],
            'top.*' => ['integer'],
            'small' => ['present', 'array', 'max:20'],
            'small.*' => ['integer'],
            'clear' => ['sometimes', 'boolean'],
        ]);
        $undo = $this->forDay($request)->apply(array_map(intval(...), $data['top']), array_map(intval(...), $data['small']), (bool) ($data['clear'] ?? false));

        return $this->ok(['undo' => $undo, 'day' => $this->forDay($request)->show()]);
    }

    public function top(Request $request): JsonResponse
    {
        $data = $request->validate(['task' => ['required', 'integer'], 'on' => ['required', 'boolean']]);
        abort_unless($this->forDay($request)->setTop((int) $data['task'], (bool) $data['on']), 422, __('Three important tasks are enough for a day.'));

        return $this->show($request);
    }

    /**
     * Errands of the next days join the shopping of this one.
     */
    public function errands(Request $request): JsonResponse
    {
        $undo = $this->forDay($request)->takeErrands();

        return $this->ok(['undo' => $undo, 'day' => $this->forDay($request)->show()]);
    }

    /**
     * How long a task finished today really took.
     */
    public function duration(Request $request): JsonResponse
    {
        $data = $request->validate(['task' => ['required', 'integer'], 'minutes' => ['required', 'integer', 'between:5,480']]);
        $this->on(today())->setDuration((int) $data['task'], (int) $data['minutes']);

        return $this->ok($this->on(today())->show());
    }

    public function addBlock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(DayPlan::KINDS)],
            'title' => ['required', 'string', 'max:255'],
            'minutes' => ['required', 'integer', 'between:5,480'],
            'time' => ['nullable', 'date_format:H:i'],
            'ref_id' => ['nullable', 'integer'],
        ]);
        $this->forDay($request)->addBlock($data['kind'], $data['title'], (int) $data['minutes'], $data['time'] ?? null, isset($data['ref_id']) ? (int) $data['ref_id'] : null);

        return $this->ok($this->forDay($request)->show(), 201);
    }

    /**
     * Ticks a block off or gives it a time (null: in between).
     */
    public function updateBlock(Request $request, int $block): JsonResponse
    {
        $data = $request->validate(['done' => ['sometimes', 'boolean'], 'time' => ['sometimes', 'nullable', 'date_format:H:i']]);
        $entry = $this->block($block);
        $plan = $this->on($entry->date);

        if (isset($data['done']) && (bool) $data['done'] !== $entry->done) {
            $plan->toggleBlock($block);
        }

        if (array_key_exists('time', $data)) {
            $plan->setBlockTime($block, $data['time']);
        }

        return $this->ok($this->on($entry->date)->show());
    }

    public function removeBlock(int $block): JsonResponse
    {
        $entry = $this->block($block);
        $this->on($entry->date)->removeBlock($block);

        return $this->ok($this->on($entry->date)->show());
    }

    /**
     * Everybody's day side by side.
     */
    public function family(Request $request): JsonResponse
    {
        return $this->ok($this->familyOn($request)->show() + ['busy' => FamilyDay::showsBusy($this->user())]);
    }

    /**
     * Gives a shared task to a member (null: open for everybody); answers who had it before.
     */
    public function give(Request $request): JsonResponse
    {
        $data = $request->validate(['task' => ['required', 'integer'], 'member' => ['present', 'nullable', 'integer']]);
        $before = $this->familyOn($request)->give((int) $data['task'], $data['member'] !== null ? (int) $data['member'] : null);

        return $this->ok(['before' => $before]);
    }

    /**
     * Whether the others see private times as "busy".
     */
    public function busy(Request $request): JsonResponse
    {
        FamilyDay::saveBusy($this->user(), (bool) $request->validate(['on' => ['required', 'boolean']])['on']);

        return $this->ok();
    }

    /**
     * Whether the app looks up when to leave for appointments with an address.
     */
    public function travel(): JsonResponse
    {
        $settings = TravelTimes::settings($this->user());

        return $this->ok(['on' => $settings['on'], 'mode' => $settings['mode'], 'address' => $settings['home']['address'] ?? '', 'modes' => array_map(fn (array $mode): string => $mode['icon'].' '.$mode['label'], TripRoutes::modes())]);
    }

    public function saveTravel(Request $request): JsonResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean'], 'mode' => ['required', Rule::in(array_keys(TripRoutes::modes()))], 'address' => ['nullable', 'required_if_accepted:on', 'string', 'max:150']]);
        abort_unless(TravelTimes::save($this->user(), (bool) $data['on'], $data['mode'], (string) ($data['address'] ?? '')), 422, __('This address was not found. Try it with street, number and town.'));
        $this->warmLater();

        return $this->travel();
    }

    /**
     * Not while the app waits for the answer.
     */
    private function warmLater(): void
    {
        $user = $this->user();
        $householdId = $this->householdId();
        defer(fn () => TravelTimes::warm($user, $householdId));
    }

    private function familyOn(Request $request): FamilyDay
    {
        return new FamilyDay($this->user(), $this->householdId(), $this->day($request));
    }

    private function block(int $id): FocusEntry
    {
        return FocusEntry::where('user_id', $this->user()->id)->where('household_id', $this->householdId())->whereNotNull('kind')->findOrFail($id);
    }

    private function forDay(Request $request): DayPlan
    {
        return $this->on($this->day($request));
    }

    private function day(Request $request): Carbon
    {
        $date = (string) ($request->validate(['date' => ['sometimes', 'date_format:Y-m-d']])['date'] ?? today()->toDateString());
        abort_unless(Replan::isDay($date), 422);

        return Carbon::parse($date);
    }

    private function on(Carbon $date): DayPlan
    {
        return new DayPlan($this->user(), $this->householdId(), $date);
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }
}
