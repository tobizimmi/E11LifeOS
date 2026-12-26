<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\Habit;
use App\Models\Item;
use App\Support\Life\HabitTracker;
use App\Support\TaskContext;
use App\Support\TodayView;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * A short guided morning/evening routine: instead of navigating freely, the member is walked
 * through a few steps – see the day, clear what is overdue, plan tomorrow, tick habits – with
 * actions that reuse the existing task and habit mechanics. Personal to the member.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: '')]
    public string $mode = '';

    public int $step = 0;

    public function mount(): void
    {
        $this->resolveHousehold();

        if (! in_array($this->mode, ['morning', 'evening'], true)) {
            $this->mode = now()->hour < 14 ? 'morning' : 'evening';
        }
    }

    /**
     * @return list<string>
     */
    public function steps(): array
    {
        return $this->mode === 'morning'
            ? ['overview', 'overdue', 'today']
            : ['balance', 'tomorrow', 'habits'];
    }

    public function setMode(string $mode): void
    {
        abort_unless(in_array($mode, ['morning', 'evening'], true), 404);

        $this->mode = $mode;
        $this->step = 0;
    }

    public function next(): void
    {
        if ($this->step < count($this->steps())) {
            $this->step++;
        }
    }

    public function back(): void
    {
        if ($this->step > 0) {
            $this->step--;
        }
    }

    public function finish(): void
    {
        $this->dispatch('celebrate');
    }

    private function dueProperty(): ?\App\Models\CollectionProperty
    {
        return Collection::tasksFor((int) $this->householdId)->systemProperty('due');
    }

    private function todos(): \Illuminate\Database\Eloquent\Builder
    {
        return Item::query()->forHousehold($this->householdId)->visibleTo($this->currentUser())
            ->where('type', Item::TYPE_TODO)
            ->inTaskLens(TaskContext::active(), (int) $this->householdId);
    }

    private function findTodo(int $id): Item
    {
        return (clone $this->todos())->whereKey($id)->firstOrFail();
    }

    public function toggleTask(int $id): void
    {
        $todo = $this->findTodo($id);
        $todo->update(['done' => ! $todo->done]);

        if ($todo->done) {
            $this->dispatch('celebrate');
        }
    }

    public function postpone(int $id): void
    {
        $todo = $this->findTodo($id);

        if ($property = $this->dueProperty()) {
            $todo->setPropertyValue($property, now()->addDay()->toDateString());
            $todo->save();
        }
    }

    public function tapHabit(int $id): void
    {
        $habit = Habit::where('user_id', Auth::id())->whereNull('archived_at')->findOrFail($id);
        HabitTracker::tap($habit, today());
    }

    /**
     * @return list<array{habit: Habit, value: int, done: bool, rate: ?int}>
     */
    private function todayHabits(): array
    {
        $habits = HabitTracker::active($this->currentUser())->filter(fn (Habit $habit) => $habit->isDueOn(today()));
        $logs = HabitTracker::logs($habits);

        return $habits->map(fn (Habit $habit) => [
            'habit' => $habit,
            'value' => $logs[$habit->id][today()->toDateString()] ?? 0,
            'done' => $habit->isFulfilledBy($logs[$habit->id][today()->toDateString()] ?? 0),
            'rate' => ($stats = HabitTracker::stats($habit, $logs[$habit->id]))['planned'] > 0 ? $stats['rate'] : null,
        ])->values()->all();
    }

    public function with(): array
    {
        $due = $this->dueProperty();
        $open = (clone $this->todos())->where('done', false)->get()
            ->sortBy(fn (Item $todo) => [$due && $todo->propertyValue($due) ? 0 : 1, $due ? (string) $todo->propertyValue($due) : '', $todo->position])
            ->values();

        $overdue = $due ? $open->filter(fn (Item $todo) => ($todo->propertyValue($due) ?? '9999') < now()->toDateString())->values() : collect();
        $dueNow = $due ? $open->filter(fn (Item $todo) => ($todo->propertyValue($due) ?? '9999') <= now()->toDateString())->values() : collect();

        return [
            'steps' => $this->steps(),
            'today' => TodayView::for($this->currentUser(), $this->householdId),
            'dueProperty' => $due,
            'openTodos' => $open->take(12),
            'overdueTodos' => $overdue->take(20),
            'tomorrowTodos' => $dueNow->take(20),
            'habits' => $this->mode === 'evening' ? $this->todayHabits() : [],
        ];
    }
}; ?>

@php
    $card = 'rounded-2xl bg-white p-6 shadow-xs dark:bg-gray-800';
    $labels = [
        'overview' => ['☀️', __('Your day at a glance')],
        'overdue' => ['🔴', __('Clear what is overdue')],
        'today' => ['📋', __('What matters today')],
        'balance' => ['🌙', __('How the day went')],
        'tomorrow' => ['➡️', __('Move open items to tomorrow')],
        'habits' => ['🔥', __('Your habits')],
    ];
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('Daily routine')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-2xl space-y-5 px-4 sm:px-6 lg:px-8">
            <x-focus-way module="routine" />
            {{-- Mode toggle --}}
            <div class="flex gap-1 rounded-xl bg-gray-100 p-1 dark:bg-gray-800" role="radiogroup" aria-label="{{ __('Routine') }}">
                @foreach (['morning' => '☀️ '.__('Morning'), 'evening' => '🌙 '.__('Evening')] as $value => $label)
                    <button type="button" role="radio" aria-checked="{{ $mode === $value ? 'true' : 'false' }}" wire:click="setMode('{{ $value }}')" @class([
                        'flex-1 rounded-lg py-2 text-sm font-medium transition-colors',
                        'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $mode === $value,
                        'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-100' => $mode !== $value,
                    ])>{{ $label }}</button>
                @endforeach
            </div>

            {{-- Progress --}}
            @php($total = count($steps))
            <div class="flex items-center gap-2" aria-hidden="true">
                @for ($i = 0; $i < $total; $i++)
                    <span @class(['h-1.5 flex-1 rounded-full', 'bg-indigo-600' => $i <= $step && $step < $total, 'bg-emerald-500' => $step >= $total, 'bg-gray-200 dark:bg-gray-700' => $i > $step && $step < $total])></span>
                @endfor
            </div>

            @if ($step >= $total)
                {{-- Done --}}
                <section class="{{ $card }} text-center" x-data x-init="$nextTick(() => $dispatch('celebrate'))">
                    <p class="text-4xl" aria-hidden="true">🎉</p>
                    <h3 class="mt-2 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $mode === 'morning' ? __('Have a good day!') : __('Rest well!') }}</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('You are all set.') }}</p>
                    <div class="mt-4 flex justify-center gap-2">
                        <a href="{{ route('dashboard') }}" wire:navigate class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white shadow-xs hover:bg-indigo-500">{{ __('To the start page') }}</a>
                        <button type="button" wire:click="$set('step', 0)" class="rounded-lg px-4 py-2 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">{{ __('Start again') }}</button>
                    </div>
                </section>
            @else
                @php($current = $steps[$step])
                <section class="{{ $card }} space-y-4" wire:key="step-{{ $mode }}-{{ $current }}">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{!! \App\Support\Symbols::html($labels[$current][0]) !!} {{ $labels[$current][1] }}</h3>

                    @switch($current)
                        @case('overview')
                            <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-300">
                                <li>🗓️ {{ $today['events'] === [] ? __('Nothing planned for today – enjoy it.') : trans_choice(':count appointment today|:count appointments today', count($today['events'])) }}</li>
                                @if ($today['overdue'] > 0)<li>🔴 {{ trans_choice(':count task is overdue|:count tasks are overdue', $today['overdue']) }}</li>@endif
                                @if ($today['next'])<li>⏭ {{ $today['next']['time'] ?? '' }} {{ \Illuminate\Support\Str::limit($today['next']['title'], 50) }}</li>@endif
                            </ul>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Ready? Let’s go through it together.') }}</p>
                            @break

                        @case('overdue')
                        @case('tomorrow')
                            @php($rows = $current === 'overdue' ? $overdueTodos : $tomorrowTodos)
                            @forelse ($rows as $todo)
                                <div wire:key="r-{{ $current }}-{{ $todo->id }}" class="flex items-center gap-3">
                                    <input type="checkbox" wire:click="toggleTask({{ $todo->id }})" aria-label="{{ __('Mark as done') }}" class="rounded-sm border-gray-300 text-emerald-600 shadow-xs focus:ring-emerald-500 dark:border-gray-600">
                                    <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $todo->title }}</span>
                                    @if ($dueProperty && ($d = $todo->propertyValue($dueProperty)))
                                        <span @class(['shrink-0 rounded-sm px-1.5 py-0.5 text-xs', 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' => $d < now()->toDateString(), 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $d === now()->toDateString()])>{{ $d === now()->toDateString() ? __('Today') : \Illuminate\Support\Carbon::parse($d)->translatedFormat('j. M') }}</span>
                                    @endif
                                    <button type="button" wire:click="postpone({{ $todo->id }})" class="shrink-0 text-xs font-medium text-amber-700 hover:underline dark:text-amber-400">{{ __('Tomorrow') }} →</button>
                                </div>
                            @empty
                                <p class="text-sm text-gray-500 dark:text-gray-400">🎉 {{ $current === 'overdue' ? __('Nothing overdue – great!') : __('Nothing left for today.') }}</p>
                            @endforelse
                            @break

                        @case('today')
                            @forelse ($openTodos as $todo)
                                <div wire:key="r-today-{{ $todo->id }}" class="flex items-center gap-3">
                                    <input type="checkbox" wire:click="toggleTask({{ $todo->id }})" aria-label="{{ __('Mark as done') }}" class="rounded-sm border-gray-300 text-emerald-600 shadow-xs focus:ring-emerald-500 dark:border-gray-600">
                                    <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $todo->title }}</span>
                                </div>
                            @empty
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No open tasks – enjoy the free time.') }}</p>
                            @endforelse
                            <a href="{{ route('focus.index') }}" wire:navigate class="inline-block text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Plan a focus session') }} →</a>
                            @break

                        @case('balance')
                            <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-300">
                                <li>✅ {{ trans_choice(':count task done today|:count tasks done today', (int) ($today['done'] ?? 0)) }}</li>
                                <li>📋 {{ trans_choice(':count task still open|:count tasks still open', $openTodos->count()) }}</li>
                            </ul>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nicely done. Let’s tidy up for tomorrow.') }}</p>
                            @break

                        @case('habits')
                            @forelse ($habits as $row)
                                <div wire:key="r-habit-{{ $row['habit']->id }}" class="flex items-center gap-3">
                                    <button type="button" wire:click="tapHabit({{ $row['habit']->id }})" aria-pressed="{{ $row['done'] ? 'true' : 'false' }}" @class(['flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm', 'bg-emerald-500 text-white' => $row['done'], 'text-transparent ring-2 ring-gray-300 hover:ring-emerald-400 dark:ring-gray-600' => ! $row['done']]) aria-label="{{ $row['done'] ? __('Not done') : __('Done') }}: {{ $row['habit']->name }}">✓</button>
                                    <span @class(['min-w-0 flex-1 truncate', 'text-gray-900 dark:text-gray-100' => ! $row['done'], 'text-gray-500 line-through dark:text-gray-400' => $row['done']])>{{ $row['habit']->icon }} {{ $row['habit']->name }}</span>
                                    @if ($row['rate'] !== null)<span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" title="{{ __('Last 30 days') }}">{{ $row['rate'] }} %</span>@endif
                                </div>
                            @empty
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No habits for today.') }} <a href="{{ route('journal.index', ['tab' => 'habits']) }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Add a habit') }}</a></p>
                            @endforelse
                            @break
                    @endswitch
                </section>

                <div class="flex items-center justify-between gap-2">
                    <button type="button" wire:click="back" @disabled($step === 0) class="rounded-lg px-4 py-2 text-sm ring-1 ring-gray-300 hover:bg-gray-50 disabled:opacity-40 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">← {{ __('Back') }}</button>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Step :n of :total', ['n' => $step + 1, 'total' => $total]) }}</span>
                    <button type="button" wire:click="next" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white shadow-xs hover:bg-indigo-500">{{ $step + 1 >= $total ? __('Finish') : __('Next') }} →</button>
                </div>
            @endif
        </div>
    </div>
</div>
