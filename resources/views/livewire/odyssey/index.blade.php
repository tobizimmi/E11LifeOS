<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\OdysseyPlan;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The Odyssey plan from "Designing Your Life": three different five-year life designs – the obvious
 * path, the alternative and the wildcard. Each one gets a title, a short description, a five-year
 * timeline, up to three open questions and the four gauges (resources, liking, confidence,
 * coherence). The overview compares the gauges of all three plans. Personal – only the member sees it.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /**
     * @var array{title: string, summary: string, years: array<int, string>, questions: array<int, string>, gauges: array<string, int>}
     */
    public array $form = [];

    /**
     * Snapshot of the form as last loaded/saved, so auto-save can skip writes when nothing changed.
     *
     * @var array<string, mixed>
     */
    public array $original = [];

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->tab = $this->tab === 'overview' || in_array($this->tab, OdysseyPlan::VARIANTS, true) ? $this->tab : 'overview';

        if ($this->tab !== 'overview') {
            $this->loadForm($this->tab);
        }
    }

    /**
     * Fires when the tab changes via the URL (#[Url]); in-page clicks go through switchTo().
     */
    public function updatedTab(string $value): void
    {
        if (in_array($value, OdysseyPlan::VARIANTS, true)) {
            $this->loadForm($value);
        } else {
            $this->tab = 'overview';
            $this->form = [];
            $this->original = [];
        }
    }

    /**
     * Switch tab from within the page: save the plan we are leaving first, so nothing is lost.
     */
    public function switchTo(string $to): void
    {
        if (in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->persist($this->tab);
        }

        $this->tab = $to === 'overview' || in_array($to, OdysseyPlan::VARIANTS, true) ? $to : 'overview';

        if (in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->loadForm($this->tab);
        } else {
            $this->form = [];
            $this->original = [];
        }
    }

    private function planFor(string $variant): OdysseyPlan
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        return OdysseyPlan::firstOrCreate(
            ['user_id' => Auth::id(), 'variant' => $variant],
            ['household_id' => $this->householdId],
        );
    }

    private function loadForm(string $variant): void
    {
        $plan = $this->planFor($variant);

        $this->form = [
            'title' => (string) $plan->title,
            'summary' => (string) $plan->summary,
            'years' => array_map(fn (int $number) => $plan->year($number), range(1, OdysseyPlan::YEARS)),
            'questions' => array_map(fn (int $index) => (string) ($plan->questions[$index] ?? ''), range(0, OdysseyPlan::QUESTIONS - 1)),
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => $plan->gauge($key)])->all(),
        ];
        $this->original = $this->form;
    }

    /**
     * Auto-save on every field blur (wire:model.blur) so edits are never lost – not on tab switch
     * and not when leaving the page.
     */
    public function updatedForm(): void
    {
        if (in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->persist($this->tab);
        }
    }

    /**
     * Write the current form into the plan, trimming and clamping defensively. Skips the write when
     * nothing changed, so it never throws and never bumps "last saved" on mere navigation.
     */
    private function persist(string $variant): void
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        if ($this->form === $this->original || $this->form === []) {
            return;
        }

        $form = $this->form;
        $years = is_array($form['years'] ?? null) ? $form['years'] : [];
        $questions = is_array($form['questions'] ?? null) ? $form['questions'] : [];
        $gauges = is_array($form['gauges'] ?? null) ? $form['gauges'] : [];

        $title = mb_substr(trim((string) ($form['title'] ?? '')), 0, 255);
        $summary = mb_substr(trim((string) ($form['summary'] ?? '')), 0, 5000);

        $this->planFor($variant)->update([
            'title' => $title !== '' ? $title : null,
            'summary' => $summary !== '' ? $summary : null,
            'years' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 500), $years),
            'questions' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 1000), $questions),
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => max(0, min(OdysseyPlan::GAUGE_MAX, (int) ($gauges[$key] ?? 0)))])->all(),
        ]);

        $this->original = $this->form;
    }

    public function save(): void
    {
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        $this->persist($this->tab);
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * Empty the current plan (keeps the slot, clears all content).
     */
    public function clear(): void
    {
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        $this->planFor($this->tab)->update([
            'title' => null,
            'summary' => null,
            'years' => [],
            'questions' => [],
            'gauges' => [],
        ]);

        $this->loadForm($this->tab);
        $this->dispatch('toast', message: __('Plan cleared.'));
    }

    public function with(): array
    {
        $variants = OdysseyPlan::variants();
        $plans = OdysseyPlan::where('user_id', Auth::id())->get()->keyBy('variant');

        return [
            'variants' => $variants,
            'gaugeMeta' => OdysseyPlan::gauges(),
            'gaugeMax' => OdysseyPlan::GAUGE_MAX,
            'plans' => collect(OdysseyPlan::VARIANTS)->mapWithKeys(fn (string $variant) => [$variant => $plans->get($variant)])->all(),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $accent = [
        'current' => 'text-emerald-600 dark:text-emerald-400',
        'alternative' => 'text-sky-600 dark:text-sky-400',
        'wildcard' => 'text-violet-600 dark:text-violet-400',
    ];
    $bar = [
        'current' => 'bg-emerald-500',
        'alternative' => 'bg-sky-500',
        'wildcard' => 'bg-violet-500',
    ];
@endphp

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Odyssey plan') }}</h2>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <x-section-nav :label="__('Odyssey plan')" :active="$tab" :groups="['' => array_merge(
                ['overview' => ['🧭', __('Overview'), null, null, 'switchTo(\'overview\')']],
                collect($variants)->map(fn ($variant, $key) => [$variant['icon'], $variant['label'], null, null, 'switchTo(\''.$key.'\')'])->all(),
            )]" />

            @if ($tab === 'overview')
                <section class="{{ $card }}">
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('From the book “Designing Your Life”: sketch three very different versions of the next five years. There is no single right life – comparing the three makes your options visible.') }}</p>
                </section>

                <div class="grid gap-4 sm:grid-cols-3">
                    @foreach ($variants as $key => $variant)
                        @php($plan = $plans[$key])
                        <button type="button" wire:click="switchTo('{{ $key }}')" class="{{ $card }} flex flex-col text-start transition hover:shadow-md">
                            <span class="text-2xl" aria-hidden="true">{{ $variant['icon'] }}</span>
                            <span class="mt-1 text-xs font-semibold uppercase tracking-wide {{ $accent[$key] }}">{{ $variant['label'] }}</span>
                            <span class="mt-1 font-medium text-gray-900 dark:text-gray-100">{{ $plan && $plan->isStarted() ? ($plan->title ?: __('(untitled)')) : __('Not filled in yet') }}</span>
                            @if ($plan && $plan->isStarted())
                                <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('Last saved :time', ['time' => $plan->updated_at->diffForHumans()]) }}</span>
                            @endif
                            <dl class="mt-3 space-y-1.5">
                                @foreach ($gaugeMeta as $gaugeKey => $gauge)
                                    <div class="flex items-center gap-2">
                                        <dt class="w-20 shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $gauge['label'] }}</dt>
                                        <dd class="flex-1">
                                            <span class="block h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700">
                                                <span class="block h-full rounded-full {{ $bar[$key] }}" style="width: {{ ($plan?->gauge($gaugeKey) ?? 0) / $gaugeMax * 100 }}%"></span>
                                            </span>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                            <span class="mt-3 text-sm font-medium {{ $accent[$key] }}">{{ __('Open & edit') }} →</span>
                        </button>
                    @endforeach
                </div>
            @else
                @php($variant = $variants[$tab])
                @php($plan = $plans[$tab] ?? null)
                <section class="rounded-2xl p-4 text-sm {{ $accent[$tab] }} bg-gray-50 dark:bg-gray-800/60">
                    <span class="font-semibold">{{ $variant['icon'] }} {{ $variant['label'] }}</span>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $variant['prompt'] }}</p>
                    <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('Changes are saved automatically.') }}@if ($plan && $plan->isStarted()) · {{ __('Last saved :time', ['time' => $plan->updated_at->diffForHumans()]) }}@endif</p>
                </section>

                <form wire:submit="save" class="space-y-5">
                    <div class="{{ $card }} space-y-3">
                        <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('A headline for this life') }}
                            <input type="text" wire:model.blur="form.title" maxlength="255" class="{{ $input }}" placeholder="{{ __('e.g. “The craft studio by the lake”') }}">
                        </label>
                        <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('What does this life look like?') }}
                            <textarea wire:model.blur="form.summary" rows="4" maxlength="5000" class="{{ $input }}" placeholder="{{ __('A few sentences: where you live, what you work on, who is around you, how a day feels.') }}"></textarea>
                        </label>
                    </div>

                    <div class="{{ $card }} space-y-3">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">🗓 {{ __('Five-year timeline') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('One line per year – the milestones and turning points that get you there.') }}</p>
                        @for ($i = 0; $i < count($form['years'] ?? []); $i++)
                            <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-300">
                                <span class="w-14 shrink-0 font-medium {{ $accent[$tab] }}">{{ __('Year :n', ['n' => $i + 1]) }}</span>
                                <input type="text" wire:model.blur="form.years.{{ $i }}" maxlength="500" class="mt-0 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" placeholder="{{ __('What happens in year :n?', ['n' => $i + 1]) }}">
                            </label>
                        @endfor
                    </div>

                    <div class="{{ $card }} space-y-3">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">❓ {{ __('Open questions') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Two or three questions this plan raises – things you would need to find out or try.') }}</p>
                        @for ($i = 0; $i < count($form['questions'] ?? []); $i++)
                            <input type="text" wire:model.blur="form.questions.{{ $i }}" maxlength="1000" class="block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" placeholder="{{ __('Question :n', ['n' => $i + 1]) }}">
                        @endfor
                    </div>

                    <div class="{{ $card }} space-y-4">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">📊 {{ __('Dashboard') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Rate this plan honestly – 0 (empty) to :max (full).', ['max' => $gaugeMax]) }}</p>
                        @foreach ($gaugeMeta as $gaugeKey => $gauge)
                            <div x-data="{ v: {{ (int) ($form['gauges'][$gaugeKey] ?? 0) }} }">
                                <div class="flex items-baseline justify-between">
                                    <span class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ $gauge['label'] }}</span>
                                    <span class="text-sm tabular-nums {{ $accent[$tab] }}"><span x-text="v"></span> / {{ $gaugeMax }}</span>
                                </div>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $gauge['hint'] }}</p>
                                <input type="range" min="0" max="{{ $gaugeMax }}" step="1" wire:model.blur="form.gauges.{{ $gaugeKey }}" x-on:input="v = $event.target.value" class="mt-2 w-full accent-indigo-600" aria-label="{{ $gauge['label'] }}" aria-valuemin="0" aria-valuemax="{{ $gaugeMax }}" x-bind:aria-valuenow="v">
                            </div>
                        @endforeach
                    </div>

                    <div class="flex items-center gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="switchTo('overview')">{{ __('Back to overview') }}</x-secondary-button>
                        @if ($plan && $plan->isStarted())
                            <button type="button" wire:click="clear" wire:confirm="{{ __('Clear this plan? This cannot be undone.') }}" class="ms-auto text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Clear plan') }}</button>
                        @endif
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
