<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\JournalEntry;
use App\Models\OdysseyPlan;
use App\Models\ReflectionEntry;
use App\Models\User;
use App\Support\Birkenbihl;
use App\Support\Life\FocusWay;
use App\Support\Life\HabitTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Focus & future" for the app: the overview page, the member's guiding values and the learning
 * impulses with streak, notes and reminder. Everything belongs to the member alone.
 */
class GrowthController extends ApiController
{
    private const MAX_VALUES = 12;

    private const MAX_NOTES = 50;

    private const LOG_DAYS = 120;

    public function hub(): JsonResponse
    {
        $user = $this->user();
        $habits = HabitTracker::active($user)->filter(fn (Habit $habit) => $habit->isDueOn(today()));
        $logs = HabitTracker::logs($habits);
        $rows = $habits->map(fn (Habit $habit) => [
            'id' => $habit->id,
            'name' => $habit->name,
            'icon' => $habit->icon,
            'done' => $habit->isFulfilledBy($logs[$habit->id][today()->toDateString()] ?? 0),
        ])->values()->all();
        $impulse = Birkenbihl::impulseFor(now());

        return $this->ok([
            'impulse' => ['key' => $impulse['key'], 'icon' => $impulse['icon'], 'title' => $impulse['title'], 'tip' => $impulse['tip']],
            'way' => $this->way($user),
            'next_steps' => self::nextSteps($user),
            'habits' => $rows,
            'focus' => FocusEntry::where('user_id', $user->id)->whereDate('date', today()->toDateString())
                ->where(fn ($query) => $query->where('is_mit', true)->orWhereNotNull('start_minute'))
                ->orderByRaw('start_minute is null')->orderBy('start_minute')->orderBy('position')->get()
                ->map(fn (FocusEntry $entry) => ['id' => $entry->id, 'title' => $entry->title, 'time_range' => $entry->timeRange(), 'done' => (bool) $entry->done])->values()->all(),
            'journal' => JournalEntry::where('user_id', $user->id)->orderByDesc('date')->limit(3)->get()
                ->map(fn (JournalEntry $entry) => ['date' => $entry->date->toDateString(), 'mood' => $entry->mood, 'text' => mb_substr((string) (implode(' · ', array_filter($entry->successes ?? [])) ?: $entry->highlights ?: $entry->grateful ?: $entry->notes), 0, 160)])->values()->all(),
            'values' => $this->strings($user, 'values'),
            'reflections' => ReflectionEntry::query()->forUser($user)
                ->whereIn('kind', [ReflectionEntry::KIND_AUFREGER, ReflectionEntry::KIND_GRATITUDE, ReflectionEntry::KIND_RETRO, ReflectionEntry::KIND_ABC])
                ->latest()->limit(5)->get()
                ->map(fn (ReflectionEntry $entry) => ['id' => $entry->id, 'kind' => $entry->kind, 'title' => $entry->title, 'date' => $entry->created_at?->toDateString()] + $entry->badge())->values()->all(),
        ]);
    }

    /**
     * Day, week and goals as steps, each knowing whether it is done.
     *
     * @return list<array<string, mixed>>
     */
    private function way(User $user): array
    {
        $way = new FocusWay($user, $user->currentHousehold()?->id);

        return array_map(fn (string $key, array $part): array => ['key' => $key, 'icon' => $part['icon'], 'label' => $part['label'], 'steps' => $way->stations($key), 'next' => $way->next($key)['key'] ?? null], array_keys(FocusWay::parts()), FocusWay::parts());
    }

    /**
     * The next steps written down in the member's Odyssey plans.
     *
     * @return list<array{variant: string, label: string, step: string}>
     */
    public static function nextSteps(User $user): array
    {
        return array_values(OdysseyPlan::where('user_id', $user->id)->get()
            ->filter(fn (OdysseyPlan $plan) => trim((string) $plan->next_step) !== '')
            ->map(fn (OdysseyPlan $plan) => ['variant' => $plan->variant, 'label' => (string) (OdysseyPlan::variants()[$plan->variant]['label'] ?? $plan->variant), 'step' => (string) $plan->next_step])
            ->all());
    }

    public function addValue(Request $request): JsonResponse
    {
        $data = $request->validate(['value' => ['required', 'string', 'max:120']]);
        $values = $this->strings($this->user(), 'values');
        abort_if(count($values) >= self::MAX_VALUES, 422, __('Too many entries.'));
        $value = trim($data['value']);

        if ($value !== '' && ! in_array($value, $values, true)) {
            $this->save(['values' => [...$values, $value]]);
        }

        return $this->ok(['values' => $this->strings($this->user(), 'values')], 201);
    }

    /**
     * The value comes in the body, so it never ends up in an address or a server log.
     */
    public function removeValue(Request $request): JsonResponse
    {
        $data = $request->validate(['value' => ['required', 'string', 'max:255']]);
        $this->save(['values' => array_values(array_diff($this->strings($this->user(), 'values'), [$data['value']]))]);

        return $this->ok(['values' => $this->strings($this->user(), 'values')]);
    }

    public function impulses(): JsonResponse
    {
        $user = $this->user();
        $read = $this->strings($user, 'read');
        $kept = $this->strings($user, 'kept');
        $log = $this->strings($user, 'impulse_log');

        return $this->ok([
            'intro' => Birkenbihl::intro(),
            'today' => Birkenbihl::impulseFor(now())['key'],
            'seen_today' => in_array(today()->toDateString(), $log, true),
            'streak' => $this->streak($log),
            'reminder' => $user->wantsImpulseReminder(),
            'methods' => array_map(fn (array $method) => $method + [
                'example' => Birkenbihl::extras($method['key'])['example'] ?? null,
                'pitfall' => Birkenbihl::extras($method['key'])['pitfall'] ?? null,
                'diagram' => Birkenbihl::diagram($method['key']),
                'read' => in_array($method['key'], $read, true),
                'kept' => in_array($method['key'], $kept, true),
            ], Birkenbihl::methods()),
            'notes' => array_reverse($this->notes($user)),
        ]);
    }

    /**
     * Marks (or unmarks) today's impulse as seen; drives the learning streak.
     */
    public function toggleSeen(): JsonResponse
    {
        $log = $this->strings($this->user(), 'impulse_log');
        $today = today()->toDateString();
        $log = in_array($today, $log, true) ? array_values(array_diff($log, [$today])) : array_slice([...$log, $today], -self::LOG_DAYS);
        $this->save(['impulse_log' => $log]);

        return $this->ok(['seen_today' => in_array($today, $log, true), 'streak' => $this->streak($log)]);
    }

    /**
     * Marks a method as read or keeps it as a favourite (list = read|kept).
     */
    public function toggleMethod(string $method, string $list): JsonResponse
    {
        abort_if(Birkenbihl::method($method) === null, 404);
        $current = $this->strings($this->user(), $list);
        $active = ! in_array($method, $current, true);
        $this->save([$list => $active ? [...$current, $method] : array_values(array_diff($current, [$method]))]);

        return $this->ok(['active' => $active]);
    }

    public function setReminder(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->save(['impulse_reminder' => (bool) $data['enabled']]);

        return $this->ok(['reminder' => $this->user()->wantsImpulseReminder()]);
    }

    public function addNote(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);
        abort_if(count($this->notes($this->user())) >= self::MAX_NOTES, 422, __('Too many entries.'));
        $this->user()->addFocusNote($data['text']);

        return $this->ok(['notes' => array_reverse($this->notes($this->user()))], 201);
    }

    public function removeNote(string $note): JsonResponse
    {
        $this->save(['notes' => array_values(array_filter($this->notes($this->user()), fn (array $entry) => ($entry['id'] ?? null) !== $note))]);

        return $this->ok(['notes' => array_reverse($this->notes($this->user()))]);
    }

    /**
     * Consecutive days (ending today or yesterday) the impulse was marked as seen.
     *
     * @param  list<string>  $log
     */
    private function streak(array $log): int
    {
        $seen = array_flip($log);
        $cursor = today();

        if (! isset($seen[$cursor->toDateString()])) {
            $cursor = $cursor->subDay();
        }

        $streak = 0;

        while (isset($seen[$cursor->toDateString()])) {
            $streak++;
            $cursor = $cursor->subDay();
        }

        return $streak;
    }

    /**
     * @return list<string>
     */
    private function strings(User $user, string $key): array
    {
        return array_values(array_filter((array) (($user->focus_data ?? [])[$key] ?? []), 'is_string'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function notes(User $user): array
    {
        return array_values(array_filter((array) (($user->focus_data ?? [])['notes'] ?? []), 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function save(array $patch): void
    {
        $user = $this->user();
        $user->forceFill(['focus_data' => [...($user->focus_data ?? []), ...$patch]])->save();
    }
}
