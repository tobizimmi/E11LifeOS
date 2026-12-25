<?php

namespace App\Support\Life;

use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\HabitBreak;
use App\Models\JournalEntry;
use App\Models\OdysseyPlan;
use App\Models\ReflectionEntry;
use App\Models\User;
use App\Support\Birkenbihl;
use App\Support\Navigation;
use App\Support\TaskContext;
use App\Support\Today\OpenTasks;

/**
 * "Focus & future" as one guided way instead of eight separate tools: a few steps for the day, the
 * week and the goals. Each step knows whether it is done and leads to the next open one.
 *
 * @phpstan-type Station array{key: string, module: string, icon: string, title: string, hint: string, url: string, done: bool}
 */
class FocusWay
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const GOALS = 'goals';

    /** Which part of the way a tool belongs to. */
    private const PART_OF = ['routine' => self::DAY, 'impulses' => self::DAY, 'focus' => self::DAY, 'journal' => self::DAY, 'reflect' => self::WEEK, 'odyssey' => self::GOALS, 'mandala' => self::GOALS];

    public function __construct(private readonly User $user, private readonly ?int $householdId) {}

    /**
     * @return array<string, array{icon: string, label: string}>
     */
    public static function parts(): array
    {
        return [
            self::DAY => ['icon' => '☀️', 'label' => __('Day')],
            self::WEEK => ['icon' => '🗓️', 'label' => __('Week')],
            self::GOALS => ['icon' => '🎯', 'label' => __('Goals')],
        ];
    }

    public static function partOf(string $module): string
    {
        return self::PART_OF[$module] ?? self::DAY;
    }

    /**
     * The steps of a part in their order; tools the member has hidden are left out.
     *
     * @return list<Station>
     */
    public function stations(string $part): array
    {
        $modules = array_diff_key(Navigation::modules($this->user), array_flip(Navigation::preferences($this->user)['hidden']));

        return array_values(array_filter(match ($part) {
            self::WEEK => $this->week(),
            self::GOALS => $this->goals(),
            default => $this->day(),
        }, fn (array $station): bool => $station['module'] === 'focus_hub' || isset($modules[$station['module']])));
    }

    /**
     * The first open step after the given tool, or the first open one at all.
     *
     * @return Station|null
     */
    public function next(string $part, string $after = ''): ?array
    {
        $stations = collect($this->stations($part));
        $position = $stations->search(fn (array $station): bool => $station['module'] === $after);
        $open = $stations->reject(fn (array $station): bool => $station['done'] || $station['module'] === $after);

        return $open->first(fn (array $station, int $index): bool => $position !== false && $index > $position) ?? $open->first();
    }

    /**
     * @return list<Station>
     */
    private function day(): array
    {
        $today = today()->toDateString();
        $overdue = $this->householdId ? (new OpenTasks($this->user, $this->householdId, TaskContext::PERSONAL))->overdue()->count() : 0;
        $impulse = Birkenbihl::impulseFor(now());
        $entries = FocusEntry::where('user_id', $this->user->id)->whereDate('date', $today)->where(fn ($query) => $query->where('is_mit', true)->orWhereNotNull('start_minute'))->get(['done']);
        $habits = HabitTracker::active($this->user)->filter(fn (Habit $habit): bool => $habit->isDueOn(today()));
        $logs = HabitTracker::logs($habits);
        $kept = $habits->filter(fn (Habit $habit): bool => $habit->isFulfilledBy($logs[$habit->id][$today] ?? 0))->count();
        $break = HabitBreak::covering($this->user->id, today());
        $mood = JournalEntry::where('user_id', $this->user->id)->whereDate('date', $today)->value('mood');

        return [
            ['key' => 'tidy', 'module' => 'routine', 'icon' => '🧹', 'title' => __('Clear what is overdue'), 'hint' => $overdue > 0 ? trans_choice(':count thing is overdue|:count things are overdue', $overdue) : __('Nothing is overdue'), 'url' => route('routine.index'), 'done' => $overdue === 0],
            ['key' => 'impulse', 'module' => 'impulses', 'icon' => $impulse['icon'], 'title' => __('Read the impulse of the day'), 'hint' => $impulse['title'], 'url' => route('impulses.index'), 'done' => in_array($today, (array) (($this->user->focus_data ?? [])['impulse_log'] ?? []), true)],
            ['key' => 'plan', 'module' => 'focus', 'icon' => '⏱️', 'title' => __('Choose the three most important things'), 'hint' => $entries->isEmpty() ? __('Nothing planned yet for today.') : __(':done of :total done', ['done' => $entries->where('done', true)->count(), 'total' => $entries->count()]), 'url' => route('focus.index'), 'done' => $entries->isNotEmpty()],
            ['key' => 'habits', 'module' => 'journal', 'icon' => '✅', 'title' => __('Keep your habits'), 'hint' => match (true) {
                $break !== null => $break->label().' · '.__('Your habits pause today.'),
                $habits->isEmpty() => __('No habits for today.'),
                default => __(':done of :total done', ['done' => $kept, 'total' => $habits->count()]),
            }, 'url' => route('journal.index'), 'done' => $break !== null || ($habits->isNotEmpty() && $kept === $habits->count())],
            ['key' => 'mood', 'module' => 'journal', 'icon' => $mood ? Journal::moods()[$mood]['icon'] : '📔', 'title' => __('Close the day with a sentence'), 'hint' => $mood ? __('Mood noted') : __('How was your day?'), 'url' => route('journal.index'), 'done' => $mood !== null],
        ];
    }

    /**
     * @return list<Station>
     */
    private function week(): array
    {
        $since = now()->startOfWeek();
        $written = ReflectionEntry::query()->forUser($this->user)->where('created_at', '>=', $since)->whereIn('kind', [ReflectionEntry::KIND_RETRO, ReflectionEntry::KIND_GRATITUDE])->pluck('kind');
        $steps = $this->nextSteps();
        $touched = OdysseyPlan::where('user_id', $this->user->id)->where('updated_at', '>=', $since)->exists();

        return [
            ['key' => 'good', 'module' => 'reflect', 'icon' => '🙏', 'title' => __('Write down three good things'), 'hint' => __('Once a week is enough to begin with.'), 'url' => route('reflect.index', ['tab' => 'gratitude']), 'done' => $written->contains(ReflectionEntry::KIND_GRATITUDE)],
            ['key' => 'retro', 'module' => 'reflect', 'icon' => '🔄', 'title' => __('Look back on the week'), 'hint' => __('What went well, what will you do differently?'), 'url' => route('reflect.index', ['tab' => 'retro']), 'done' => $written->contains(ReflectionEntry::KIND_RETRO)],
            ['key' => 'step', 'module' => 'odyssey', 'icon' => '👣', 'title' => __('Set the next small step'), 'hint' => $steps[0]['step'] ?? __('No next step set. Define one in your goal plan.'), 'url' => route('odyssey.index'), 'done' => $steps !== [] && $touched],
        ];
    }

    /**
     * @return list<Station>
     */
    private function goals(): array
    {
        $values = count(array_filter((array) (($this->user->focus_data ?? [])['values'] ?? []), 'is_string'));
        $plans = OdysseyPlan::where('user_id', $this->user->id)->whereNotNull('title')->where('title', '!=', '')->count();
        $charts = ReflectionEntry::query()->forUser($this->user)->where('kind', ReflectionEntry::KIND_MANDALA)->count();

        return [
            ['key' => 'values', 'module' => 'focus_hub', 'icon' => '🧭', 'title' => __('Name what matters to you'), 'hint' => $values > 0 ? trans_choice(':count value noted|:count values noted', $values) : __('No values yet – add what you want to stand for.'), 'url' => route('focus-hub.index', ['way' => self::GOALS]).'#values', 'done' => $values > 0],
            ['key' => 'odyssey', 'module' => 'odyssey', 'icon' => '🗺️', 'title' => __('Sketch your next five years'), 'hint' => $plans > 0 ? trans_choice(':count of 3 ways sketched|:count of 3 ways sketched', $plans) : __('Three ways your life could go'), 'url' => route('odyssey.index'), 'done' => $plans > 0],
            ['key' => 'mandala', 'module' => 'mandala', 'icon' => '🌸', 'title' => __('Break one goal into steps'), 'hint' => $charts > 0 ? trans_choice(':count goal plan|:count goal plans', $charts) : __('One goal, eight sub-goals, concrete actions'), 'url' => route('mandala.index'), 'done' => $charts > 0],
        ];
    }

    /**
     * @return list<array{label: string, step: string}>
     */
    public function nextSteps(): array
    {
        return OdysseyPlan::where('user_id', $this->user->id)->get()
            ->filter(fn (OdysseyPlan $plan): bool => trim((string) $plan->next_step) !== '')
            ->map(fn (OdysseyPlan $plan): array => ['label' => OdysseyPlan::variants()[$plan->variant]['label'] ?? $plan->variant, 'step' => (string) $plan->next_step])
            ->values()->all();
    }
}
