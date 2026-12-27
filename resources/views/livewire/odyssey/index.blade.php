<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\OdysseyPlan;
use App\Models\OdysseyShare;
use App\Models\OdysseySnapshot;
use App\Models\User;
use App\Support\AiException;
use App\Support\Life\OdysseyAssistant;
use App\Support\QuickCapture;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The Odyssey plan from "Designing Your Life": three five-year life designs with a timeline (with
 * optional dates that reach the calendar), open questions, the four gauges, a "next small step"
 * that can become a task, a reflection line, AI help, yearly snapshots, a PDF export and read-only
 * sharing with household members. Personal – a member only sees their own plans and those shared
 * with them (read-only).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /** The user whose plans are shown (own id, or an owner who shared with the member). */
    #[Locked]
    public int $viewing = 0;

    /**
     * @var array{title: string, summary: string, years: array<int, string>, year_dates: array<int, string>, questions: array<int, string>, next_step: string, weather: string, gauges: array<string, int>}
     */
    public array $form = [];

    /** @var array<string, mixed> */
    public array $original = [];

    public ?int $viewingSnapshot = null;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->viewing = (int) Auth::id();

        if (! in_array($this->tab, [...OdysseyPlan::VARIANTS, 'overview', 'history'], true)) {
            $this->tab = 'overview';
        }

        if (in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->loadForm($this->tab);
        }
    }

    private function isOwnView(): bool
    {
        return $this->viewing === (int) Auth::id();
    }

    /**
     * @return list<int>
     */
    private function viewableUserIds(): array
    {
        return [(int) Auth::id(), ...OdysseyShare::where('viewer_user_id', Auth::id())->pluck('owner_user_id')->map(fn ($id) => (int) $id)->all()];
    }

    public function viewOf(int $userId): void
    {
        abort_unless(in_array($userId, $this->viewableUserIds(), true), 403);

        $this->viewing = $userId;
        $this->tab = 'overview';
        $this->form = [];
        $this->original = [];
        $this->viewingSnapshot = null;
    }

    public function updatedTab(string $value): void
    {
        if (in_array($value, OdysseyPlan::VARIANTS, true)) {
            $this->loadForm($value);
        } else {
            $this->form = [];
            $this->original = [];
        }
    }

    public function switchTo(string $to): void
    {
        if ($this->isOwnView() && in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->persist($this->tab);
        }

        $this->tab = in_array($to, [...OdysseyPlan::VARIANTS, 'overview', 'history'], true) ? $to : 'overview';
        $this->viewingSnapshot = null;

        if (in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->loadForm($this->tab);
        } else {
            $this->form = [];
            $this->original = [];
        }
    }

    private function planFor(string $variant): ?OdysseyPlan
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        if ($this->isOwnView()) {
            return OdysseyPlan::firstOrCreate(['user_id' => Auth::id(), 'variant' => $variant], ['household_id' => $this->householdId]);
        }

        return OdysseyPlan::where('user_id', $this->viewing)->where('variant', $variant)->first();
    }

    private function loadForm(string $variant): void
    {
        $plan = $this->planFor($variant);

        $this->form = [
            'title' => (string) $plan?->title,
            'summary' => (string) $plan?->summary,
            'years' => array_map(fn (int $number) => $plan?->year($number) ?? '', range(1, OdysseyPlan::YEARS)),
            'year_dates' => array_map(fn (int $number) => $plan?->yearDate($number) ?? '', range(1, OdysseyPlan::YEARS)),
            'questions' => array_map(fn (int $index) => (string) ($plan?->questions[$index] ?? ''), range(0, OdysseyPlan::QUESTIONS - 1)),
            'next_step' => (string) $plan?->next_step,
            'weather' => (string) $plan?->weather,
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => $plan?->gauge($key) ?? 0])->all(),
        ];
        $this->original = $this->form;
    }

    public function updatedForm(): void
    {
        if ($this->isOwnView() && in_array($this->tab, OdysseyPlan::VARIANTS, true)) {
            $this->persist($this->tab);
        }
    }

    private function persist(string $variant): void
    {
        $this->assertOwn();
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        if ($this->form === $this->original || $this->form === []) {
            return;
        }

        $form = $this->form;
        $years = is_array($form['years'] ?? null) ? $form['years'] : [];
        $yearDates = is_array($form['year_dates'] ?? null) ? $form['year_dates'] : [];
        $questions = is_array($form['questions'] ?? null) ? $form['questions'] : [];
        $gauges = is_array($form['gauges'] ?? null) ? $form['gauges'] : [];

        $title = mb_substr(trim((string) ($form['title'] ?? '')), 0, 255);
        $summary = mb_substr(trim((string) ($form['summary'] ?? '')), 0, 5000);
        $nextStep = mb_substr(trim((string) ($form['next_step'] ?? '')), 0, 500);
        $weather = mb_substr(trim((string) ($form['weather'] ?? '')), 0, 500);

        $this->planFor($variant)?->update([
            'title' => $title !== '' ? $title : null,
            'summary' => $summary !== '' ? $summary : null,
            'years' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 500), $years),
            'year_dates' => array_map(fn ($date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $date)) === 1 ? trim((string) $date) : '', $yearDates),
            'questions' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 1000), $questions),
            'next_step' => $nextStep !== '' ? $nextStep : null,
            'weather' => $weather !== '' ? $weather : null,
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => max(0, min(OdysseyPlan::GAUGE_MAX, (int) ($gauges[$key] ?? 0)))])->all(),
        ]);

        $this->original = $this->form;
    }

    private function assertOwn(): void
    {
        abort_unless($this->isOwnView(), 403);
    }

    public function save(): void
    {
        $this->assertOwn();
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        $this->persist($this->tab);
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function clear(): void
    {
        $this->assertOwn();
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        $this->planFor($this->tab)?->update([
            'title' => null, 'summary' => null, 'years' => [], 'year_dates' => [],
            'questions' => [], 'next_step' => null, 'weather' => null, 'gauges' => [],
        ]);

        $this->loadForm($this->tab);
        $this->dispatch('toast', message: __('Plan cleared.'));
    }

    /**
     * Turn the "next small step" into a real task, due in a week.
     */
    public function createTask(): void
    {
        $this->assertOwn();
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        $text = trim((string) ($this->form['next_step'] ?? ''));

        if ($text === '') {
            return;
        }

        $task = QuickCapture::task($this->currentUser(), (int) $this->householdId, $text, now()->addDays(7)->toDateString(), [], ['odyssey'], true);

        $this->dispatch('toast', message: $task ? __('Added to your tasks, due in a week.') : __('Could not create a task from this.'));
    }

    public function saveSnapshot(): void
    {
        $this->assertOwn();

        $plans = OdysseyPlan::where('user_id', Auth::id())->get();
        abort_if($plans->isEmpty() || $plans->every(fn (OdysseyPlan $plan) => ! $plan->isStarted()), 422);

        OdysseySnapshot::create([
            'user_id' => Auth::id(),
            'household_id' => $this->householdId,
            'captured_on' => now()->toDateString(),
            'reason' => OdysseySnapshot::REASON_MANUAL,
            'payload' => $plans->map(fn (OdysseyPlan $plan) => $plan->toSnapshotArray())->values()->all(),
        ]);

        $this->dispatch('toast', message: __('Snapshot saved.'));
    }

    public function viewSnapshot(int $id): void
    {
        $exists = OdysseySnapshot::where('user_id', $this->viewing)->whereKey($id)->exists();
        $this->viewingSnapshot = $exists ? $id : null;
    }

    public function suggestQuestions(): void
    {
        $this->assertOwn();
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        if (! OdysseyAssistant::isConfigured()) {
            return;
        }

        try {
            $questions = (new OdysseyAssistant)->questions($this->tab, $this->form);
        } catch (AiException) {
            $this->dispatch('toast', message: __('The AI is not available right now.'));

            return;
        }

        $current = $this->form['questions'] ?? [];
        foreach ($questions as $index => $question) {
            if (trim((string) ($current[$index] ?? '')) === '') {
                $current[$index] = $question;
            }
        }
        $this->form['questions'] = $current;
        $this->persist($this->tab);
        $this->dispatch('toast', message: __('Added suggestions.'));
    }

    public function brainstorm(): void
    {
        $this->assertOwn();
        abort_unless(in_array($this->tab, OdysseyPlan::VARIANTS, true), 404);

        if (! OdysseyAssistant::isConfigured()) {
            return;
        }

        try {
            $draft = (new OdysseyAssistant)->brainstorm($this->tab, $this->form);
        } catch (AiException) {
            $this->dispatch('toast', message: __('The AI is not available right now.'));

            return;
        }

        if (trim((string) ($this->form['title'] ?? '')) === '') {
            $this->form['title'] = $draft['title'];
        }
        if (trim((string) ($this->form['summary'] ?? '')) === '') {
            $this->form['summary'] = $draft['summary'];
        }
        $years = $this->form['years'] ?? [];
        foreach ($draft['years'] as $index => $line) {
            if (trim((string) ($years[$index] ?? '')) === '') {
                $years[$index] = $line;
            }
        }
        $this->form['years'] = $years;
        $this->persist($this->tab);
        $this->dispatch('toast', message: __('Draft added – edit it to make it yours.'));
    }

    public function shareWith(int $userId): void
    {
        $this->assertOwn();
        abort_unless(array_key_exists($userId, QuickCapture::members((int) $this->householdId)) && $userId !== (int) Auth::id(), 422);

        OdysseyShare::firstOrCreate(['owner_user_id' => Auth::id(), 'viewer_user_id' => $userId], ['household_id' => $this->householdId]);
        $this->dispatch('toast', message: __('Shared.'));
    }

    public function unshareFrom(int $userId): void
    {
        $this->assertOwn();

        OdysseyShare::where('owner_user_id', Auth::id())->where('viewer_user_id', $userId)->delete();
        $this->dispatch('toast', message: __('Sharing stopped.'));
    }

    public function with(): array
    {
        $plans = OdysseyPlan::where('user_id', $this->viewing)->get()->keyBy('variant');
        $plansByVariant = collect(OdysseyPlan::VARIANTS)->mapWithKeys(fn (string $variant) => [$variant => $plans->get($variant)])->all();

        $members = $this->isOwnView() ? QuickCapture::members((int) $this->householdId) : [];
        unset($members[(int) Auth::id()]);

        $sharedWithMe = OdysseyShare::where('viewer_user_id', Auth::id())->with('owner:id,name')->get()
            ->mapWithKeys(fn (OdysseyShare $share) => [(int) $share->owner_user_id => (string) $share->owner?->name])->all();

        $snapshot = $this->viewingSnapshot !== null
            ? OdysseySnapshot::where('user_id', $this->viewing)->find($this->viewingSnapshot)
            : null;

        return [
            'variants' => OdysseyPlan::variants(),
            'gaugeMeta' => OdysseyPlan::gauges(),
            'gaugeMax' => OdysseyPlan::GAUGE_MAX,
            'plans' => $plansByVariant,
            'bestVariant' => OdysseyPlan::bestVariant($plansByVariant),
            'readonly' => ! $this->isOwnView(),
            'viewingName' => $this->isOwnView() ? null : (string) (User::find($this->viewing)?->name),
            'aiEnabled' => OdysseyAssistant::isConfigured(),
            'members' => $members,
            'mySharedWith' => $this->isOwnView() ? OdysseyShare::where('owner_user_id', Auth::id())->pluck('viewer_user_id')->map(fn ($id) => (int) $id)->all() : [],
            'sharedWithMe' => $sharedWithMe,
            'snapshots' => OdysseySnapshot::where('user_id', $this->viewing)->orderByDesc('captured_on')->orderByDesc('id')->get(),
            'snapshotData' => $snapshot?->payload ?? null,
            'snapshotDate' => $snapshot?->captured_on,
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $line = 'block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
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
        <x-page-header :title="__('Odyssey plan')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <x-focus-way module="odyssey" />
            @if ($readonly)
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">
                    <span>👁️ {{ __("You are viewing :name's plans (read-only).", ['name' => $viewingName]) }}</span>
                    <button type="button" wire:click="viewOf({{ (int) auth()->id() }})" class="font-medium underline">{{ __('Back to my plans') }}</button>
                </div>
            @endif

            <x-section-nav area="odyssey" :label="__('Odyssey plan')" :active="$tab" :groups="['' => array_merge(
                ['overview' => ['🧭', __('Overview'), null, null, 'switchTo(\'overview\')']],
                collect($variants)->map(fn ($variant, $key) => [$variant['icon'], $variant['label'], null, null, 'switchTo(\''.$key.'\')'])->all(),
                ['history' => ['🕰️', __('History'), null, null, 'switchTo(\'history\')']],
            )]" />

            @if ($tab === 'overview')
                <section class="{{ $card }}">
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('From the book “Designing Your Life”: sketch three very different versions of the next five years. There is no single right life – comparing the three makes your options visible.') }}</p>
                    @if ($bestVariant)
                        <p class="mt-2 text-sm font-medium {{ $accent[$bestVariant] }}">⭐ {{ __('Right now :plan scores highest across your gauges.', ['plan' => $variants[$bestVariant]['label']]) }}</p>
                    @endif
                </section>

                <div class="grid gap-4 sm:grid-cols-3">
                    @foreach ($variants as $key => $variant)
                        @php($plan = $plans[$key])
                        <button type="button" wire:click="switchTo('{{ $key }}')" @class([$card, 'flex flex-col text-start transition hover:shadow-md', 'ring-2 ring-amber-400' => $bestVariant === $key])>
                            <span class="text-2xl" aria-hidden="true">{{ $variant['icon'] }}</span>
                            <span class="mt-1 text-xs font-semibold uppercase tracking-wide {{ $accent[$key] }}">{{ $variant['label'] }}</span>
                            <span class="mt-1 font-medium text-gray-900 dark:text-gray-100">{{ $plan && $plan->isStarted() ? ($plan->title ?: __('(untitled)')) : __('Not filled in yet') }}</span>
                            @if ($plan && $plan->isStarted())
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Last saved :time', ['time' => $plan->updated_at->diffForHumans()]) }}</span>
                            @endif
                            <dl class="mt-3 space-y-1.5">
                                @foreach ($gaugeMeta as $gaugeKey => $gauge)
                                    @php($value = $plan?->gauge($gaugeKey) ?? 0)
                                    <div class="flex items-center gap-2">
                                        <dt class="w-20 shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $gauge['label'] }}</dt>
                                        <dd class="flex flex-1 items-center gap-2">
                                            <span class="block h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="meter" aria-valuemin="0" aria-valuemax="{{ $gaugeMax }}" aria-valuenow="{{ $value }}" aria-label="{{ $gauge['label'] }}">
                                                <span class="block h-full rounded-full {{ $bar[$key] }}" style="width: {{ $value / $gaugeMax * 100 }}%"></span>
                                            </span>
                                            <span class="w-6 shrink-0 text-right text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $value }}/{{ $gaugeMax }}</span>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                            <span class="mt-3 text-sm font-medium {{ $accent[$key] }}">{{ $readonly ? __('Open') : __('Open & edit') }} →</span>
                        </button>
                    @endforeach
                </div>

                @unless ($readonly)
                    <section class="{{ $card }} space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">📄 {{ __('Export & sharing') }}</h3>
                            <a href="{{ route('odyssey.pdf') }}" target="_blank" class="rounded-lg px-3 py-1.5 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">🖨 {{ __('Export as PDF') }}</a>
                        </div>
                        @if (count($members))
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Let a household member read your plans (read-only). You can stop sharing anytime.') }}</p>
                            <ul class="flex flex-wrap gap-2">
                                @foreach ($members as $memberId => $memberName)
                                    @php($shared = in_array((int) $memberId, $mySharedWith, true))
                                    <li>
                                        <button type="button" wire:click="{{ $shared ? 'unshareFrom' : 'shareWith' }}({{ (int) $memberId }})" @class([
                                            'rounded-full px-3 py-1 text-sm ring-1 transition',
                                            'bg-indigo-50 text-indigo-700 ring-indigo-200 dark:bg-indigo-900/40 dark:text-indigo-200 dark:ring-indigo-800' => $shared,
                                            'text-gray-600 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600' => ! $shared,
                                        ])>{{ $shared ? '✓ ' : '' }}{{ $memberName }}</button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endunless

                @if (count($sharedWithMe))
                    <section class="{{ $card }} space-y-2">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">👥 {{ __('Shared with you') }}</h3>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($sharedWithMe as $ownerId => $ownerName)
                                <button type="button" wire:click="viewOf({{ (int) $ownerId }})" @class([
                                    'rounded-full px-3 py-1 text-sm ring-1',
                                    'bg-indigo-600 text-white ring-indigo-600' => (int) $ownerId === $viewing,
                                    'text-gray-600 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600' => (int) $ownerId !== $viewing,
                                ])>{{ $ownerName }}</button>
                            @endforeach
                        </div>
                    </section>
                @endif
            @elseif ($tab === 'history')
                @if ($snapshotData !== null)
                    <section class="{{ $card }} space-y-4">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">🕰️ {{ __('Snapshot from :date', ['date' => $snapshotDate?->translatedFormat('j. F Y')]) }}</h3>
                            <button type="button" wire:click="viewSnapshot(0)" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Close') }}</button>
                        </div>
                        @foreach ($snapshotData as $snap)
                            @php($key = $snap['variant'] ?? 'current')
                            <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
                                <p class="text-xs font-semibold uppercase tracking-wide {{ $accent[$key] ?? '' }}">{{ $variants[$key]['label'] ?? $key }}</p>
                                <p class="font-medium text-gray-900 dark:text-gray-100">{{ $snap['title'] ?: __('(untitled)') }}</p>
                                @if (!empty($snap['summary']))<p class="mt-1 whitespace-pre-line text-sm text-gray-600 dark:text-gray-300">{{ $snap['summary'] }}</p>@endif
                                <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                    @foreach ($gaugeMeta as $gaugeKey => $gauge)
                                        <span>{{ $gauge['label'] }}: {{ (int) ($snap['gauges'][$gaugeKey] ?? 0) }}/{{ $gaugeMax }}</span>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </section>
                @else
                    @unless ($readonly)
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Snapshots keep a dated copy of all three plans, so you can look back later. One is also kept automatically once a year.') }}</p>
                            <button type="button" wire:click="saveSnapshot" class="rounded-full bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-indigo-500">📸 {{ __('Save snapshot now') }}</button>
                        </div>
                    @endunless
                    <ul class="space-y-2">
                        @forelse ($snapshots as $snapshot)
                            <li>
                                <button type="button" wire:click="viewSnapshot({{ $snapshot->id }})" class="{{ $card }} flex w-full items-center justify-between text-start hover:shadow-md">
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $snapshot->captured_on->translatedFormat('j. F Y') }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $snapshot->reason === \App\Models\OdysseySnapshot::REASON_AUTO ? __('automatic') : __('manual') }} · {{ __('View') }} →</span>
                                </button>
                            </li>
                        @empty
                            <li class="{{ $card }} text-sm text-gray-500 dark:text-gray-400">{{ __('No snapshots yet.') }}</li>
                        @endforelse
                    </ul>
                @endif
            @else
                @php($variant = $variants[$tab])
                @php($plan = $plans[$tab] ?? null)
                <section class="rounded-2xl p-4 text-sm {{ $accent[$tab] }} bg-gray-50 dark:bg-gray-800/60">
                    <span class="font-semibold">{{ $variant['icon'] }} {{ $variant['label'] }}</span>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $variant['prompt'] }}</p>
                    @unless ($readonly)
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Changes are saved automatically.') }}@if ($plan && $plan->isStarted()) · {{ __('Last saved :time', ['time' => $plan->updated_at->diffForHumans()]) }}@endif</p>
                    @endunless
                </section>

                @if ($aiEnabled && ! $readonly)
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="brainstorm" wire:loading.attr="disabled" class="rounded-full bg-violet-600 px-3 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-violet-500 disabled:opacity-50">✨ {{ __('Brainstorm with AI') }}</button>
                        <button type="button" wire:click="suggestQuestions" wire:loading.attr="disabled" class="rounded-full px-3 py-1.5 text-sm font-medium text-violet-700 ring-1 ring-violet-300 hover:bg-violet-50 disabled:opacity-50 dark:text-violet-300 dark:ring-violet-700">💡 {{ __('Suggest questions') }}</button>
                        <span wire:loading class="self-center text-sm text-gray-500 dark:text-gray-400">{{ __('The AI is thinking …') }}</span>
                    </div>
                @endif

                <form wire:submit="save" class="space-y-5">
                    <div class="{{ $card }} space-y-3">
                        <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('A headline for this life') }}
                            <input type="text" wire:model.blur="form.title" maxlength="255" @readonly($readonly) class="{{ $input }}" placeholder="{{ __('e.g. “The craft studio by the lake”') }}">
                        </label>
                        <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('What does this life look like?') }}
                            <textarea wire:model.blur="form.summary" rows="4" maxlength="5000" @readonly($readonly) class="{{ $input }}" placeholder="{{ __('A few sentences: where you live, what you work on, who is around you, how a day feels.') }}"></textarea>
                        </label>
                    </div>

                    <div class="{{ $card }} space-y-3">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">🗓 {{ __('Five-year timeline') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('One line per year – add a date and the milestone shows up in your calendar.') }}</p>
                        @for ($i = 0; $i < count($form['years'] ?? []); $i++)
                            <div class="flex flex-wrap items-center gap-2 sm:flex-nowrap">
                                <span class="w-14 shrink-0 text-sm font-medium {{ $accent[$tab] }}">{{ __('Year :n', ['n' => $i + 1]) }}</span>
                                <input type="text" wire:model.blur="form.years.{{ $i }}" maxlength="500" @readonly($readonly) class="{{ $line }} min-w-0 flex-1" placeholder="{{ __('What happens in year :n?', ['n' => $i + 1]) }}">
                                <input type="date" wire:model.blur="form.year_dates.{{ $i }}" @readonly($readonly) class="{{ $line }} w-auto shrink-0" aria-label="{{ __('Date for year :n', ['n' => $i + 1]) }}">
                            </div>
                        @endfor
                    </div>

                    <div class="{{ $card }} space-y-3">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">👉 {{ __('Next small step') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('One small thing you could try in the next week to explore this life.') }}</p>
                        <input type="text" wire:model.blur="form.next_step" maxlength="500" @readonly($readonly) class="{{ $line }}" placeholder="{{ __('e.g. Talk to someone who already lives this') }}">
                        @unless ($readonly)
                            <button type="button" wire:click="createTask" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-emerald-500">✅ {{ __('Add as task (due in 7 days)') }}</button>
                        @endunless
                    </div>

                    <div class="{{ $card }} space-y-3">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">❓ {{ __('Open questions') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Two or three questions this plan raises – things you would need to find out or try.') }}</p>
                        @for ($i = 0; $i < count($form['questions'] ?? []); $i++)
                            <input type="text" wire:model.blur="form.questions.{{ $i }}" maxlength="1000" @readonly($readonly) class="{{ $line }}" placeholder="{{ __('Question :n', ['n' => $i + 1]) }}">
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
                                <input type="range" min="0" max="{{ $gaugeMax }}" step="1" wire:model.blur="form.gauges.{{ $gaugeKey }}" x-on:input="v = $event.target.value" @disabled($readonly) class="mt-2 w-full accent-indigo-600" aria-label="{{ $gauge['label'] }}" aria-valuemin="0" aria-valuemax="{{ $gaugeMax }}" x-bind:aria-valuenow="v">
                            </div>
                        @endforeach
                    </div>

                    <div class="{{ $card }} space-y-2">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">🌦 {{ __('Weather report') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('How does it feel to sit with this plan? One honest line.') }}</p>
                        <input type="text" wire:model.blur="form.weather" maxlength="500" @readonly($readonly) class="{{ $line }}" placeholder="{{ __('e.g. Exciting but a little scary') }}">
                    </div>

                    @unless ($readonly)
                        <div class="e11-actions e11-actions-bar flex items-center gap-2">
                            <x-primary-button>{{ __('Save') }}</x-primary-button>
                            <x-secondary-button type="button" wire:click="switchTo('overview')">{{ __('Back to overview') }}</x-secondary-button>
                            @if ($plan && $plan->isStarted())
                                <button type="button" wire:click="clear" wire:confirm="{{ __('Clear this plan? This cannot be undone.') }}" class="ms-auto text-sm text-red-600 hover:underline dark:text-red-400">{{ __('Clear plan') }}</button>
                            @endif
                        </div>
                    @endunless
                </form>
            @endif
        </div>
    </div>
</div>
