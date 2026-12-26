<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\ReflectionEntry;
use App\Support\Life\FocusWay;
use App\Support\Life\HabitTracker;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * "Focus & future" as one guided way: the steps of the day, the week and the goals, each leading to
 * its tool, with today's habits to tick off and the member's personal values.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: FocusWay::DAY)]
    public string $way = FocusWay::DAY;

    public string $newValue = '';

    private const MAX_VALUES = 12;

    public function tapHabit(int $id): void
    {
        HabitTracker::tap(HabitTracker::active($this->currentUser())->firstWhere('id', $id) ?? abort(404), today());
    }

    /**
     * @return list<string>
     */
    private function values(): array
    {
        $data = $this->currentUser()->focus_data ?? [];

        return array_values(array_filter((array) ($data['values'] ?? []), 'is_string'));
    }

    public function addValue(): void
    {
        $value = mb_substr(trim($this->newValue), 0, 120);

        if ($value === '') {
            return;
        }

        $user = $this->currentUser();
        $values = $this->values();

        if (! in_array($value, $values, true) && count($values) < self::MAX_VALUES) {
            $data = $user->focus_data ?? [];
            $data['values'] = [...$values, $value];
            $user->forceFill(['focus_data' => $data])->save();
        }

        $this->reset('newValue');
    }

    public function removeValue(int $index): void
    {
        $user = $this->currentUser();
        $values = $this->values();
        unset($values[$index]);

        $data = $user->focus_data ?? [];
        $data['values'] = array_values($values);
        $user->forceFill(['focus_data' => $data])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = $this->currentUser();
        $part = isset(FocusWay::parts()[$this->way]) ? $this->way : FocusWay::DAY;
        $guide = new FocusWay($user, $this->householdId);
        $habits = $part === FocusWay::DAY ? HabitTracker::active($user)->filter(fn (Habit $habit) => $habit->isDueOn(today())) : collect();
        $logs = HabitTracker::logs($habits);

        return [
            'part' => $part,
            'stations' => $guide->stations($part),
            'habitRows' => $habits->map(fn (Habit $habit) => [
                'id' => $habit->id,
                'name' => $habit->icon.' '.$habit->name,
                'done' => $habit->isFulfilledBy($logs[$habit->id][today()->toDateString()] ?? 0),
                'count' => $habit->type === Habit::COUNT ? ($logs[$habit->id][today()->toDateString()] ?? 0).'/'.$habit->target : null,
            ])->values(),
            'focusToday' => $part === FocusWay::DAY ? FocusEntry::where('user_id', $user->id)->whereDate('date', today()->toDateString())
                ->where(fn ($query) => $query->where('is_mit', true)->orWhereNotNull('start_minute'))
                ->orderByRaw('start_minute is null')->orderBy('start_minute')->orderBy('position')->get() : collect(),
            'weekLines' => $part === FocusWay::WEEK ? HabitTracker::weekLines($user) : [],
            'nextSteps' => $part === FocusWay::GOALS ? $guide->nextSteps() : [],
            'values' => $this->values(),
            'reflectionRecent' => $part === FocusWay::WEEK ? ReflectionEntry::query()->forUser($user)
                ->whereIn('kind', [ReflectionEntry::KIND_AUFREGER, ReflectionEntry::KIND_GRATITUDE, ReflectionEntry::KIND_RETRO, ReflectionEntry::KIND_ABC])
                ->latest()->limit(5)->get() : collect(),
        ];
    }
}; ?>

@php
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $doneCount = count(array_filter($stations, fn (array $station) => $station['done']));
    $nextKey = collect($stations)->firstWhere('done', false)['key'] ?? null;
    $intro = ['day' => __('A few minutes in the morning and one sentence in the evening.'), 'week' => __('Ten minutes at the weekend.'), 'goals' => __('Now and then, when you want to know where you are heading.')];
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('Focus overview')" />
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 p-4 sm:p-6">
        <x-section-nav :label="__('Focus overview')" :active="$part" tab-property="way" :groups="['' => collect(\App\Support\Life\FocusWay::parts())->map(fn (array $row) => [$row['icon'], $row['label']])->all()]" />

        {{-- The way: one step after the other, the next open one stands out. --}}
        <section class="{{ $card }}" aria-labelledby="way-title">
            <div class="flex items-baseline justify-between gap-3">
                <h3 id="way-title" class="font-semibold text-gray-900 dark:text-gray-100">{{ $nextKey === null ? __('All done') : $intro[$part] }}</h3>
                <span class="shrink-0 text-sm tabular-nums text-gray-500 dark:text-gray-400">{{ $doneCount }}/{{ count($stations) }}</span>
            </div>
            <ol class="mt-3 space-y-1">
                @foreach ($stations as $station)
                    <li wire:key="station-{{ $station['key'] }}">
                        <a href="{{ $station['url'] }}" @if ($station['module'] !== 'focus_hub') wire:navigate @endif
                            @class(['flex items-center gap-3 rounded-xl px-3 py-2.5 transition-colors', 'bg-indigo-50 dark:bg-indigo-900/30' => $station['key'] === $nextKey, 'hover:bg-gray-50 dark:hover:bg-gray-700/50' => $station['key'] !== $nextKey])>
                            <span @class(['flex size-10 shrink-0 items-center justify-center rounded-full text-lg', 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300' => $station['done'], 'bg-gray-100 dark:bg-gray-700' => ! $station['done']])>@if ($station['done'])<x-icon name="check" class="size-5" /><span class="sr-only">{{ __('Done') }}</span>@else<span aria-hidden="true">{{ $station['icon'] }}</span>@endif</span>
                            <span class="min-w-0 flex-1">
                                <span @class(['block font-medium', 'text-gray-900 dark:text-gray-100' => ! $station['done'], 'text-gray-500 dark:text-gray-400' => $station['done']])>{{ $station['title'] }}</span>
                                <span class="block truncate text-sm text-gray-500 dark:text-gray-400">{{ $station['hint'] }}</span>
                            </span>
                            <x-icon name="chevron-right" class="size-4 shrink-0 text-gray-500 dark:text-gray-400" />
                        </a>
                    </li>
                @endforeach
            </ol>
        </section>

        @if ($part === 'day')
            @if ($habitRows->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="hub-habits">
                    <h3 id="hub-habits" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Habits today') }}</h3>
                    <ul class="mt-2 space-y-1">
                        @foreach ($habitRows as $row)
                            <li wire:key="hub-habit-{{ $row['id'] }}">
                                <button type="button" wire:click="tapHabit({{ $row['id'] }})" aria-pressed="{{ $row['done'] ? 'true' : 'false' }}" class="flex min-h-11 w-full items-center gap-3 text-start">
                                    <span @class(['flex size-7 shrink-0 items-center justify-center rounded-full text-sm', 'bg-emerald-500 text-white' => $row['done'], 'text-gray-500 ring-2 ring-gray-300 dark:ring-gray-600' => ! $row['done']]) aria-hidden="true">{{ $row['done'] ? '✓' : ($row['count'] ? '＋' : '') }}</span>
                                    <span @class(['min-w-0 flex-1 truncate', 'text-gray-900 dark:text-gray-100' => ! $row['done'], 'text-gray-500 line-through dark:text-gray-400' => $row['done']])>{{ $row['name'] }}</span>
                                    @if ($row['count'])<span class="text-sm tabular-nums text-gray-500 dark:text-gray-400">{{ $row['count'] }}</span>@endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            @if ($focusToday->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="hub-focus">
                    <h3 id="hub-focus" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Today\'s focus') }}</h3>
                    <ul class="mt-2 space-y-1.5 text-sm">
                        @foreach ($focusToday as $entry)
                            <li wire:key="hub-entry-{{ $entry->id }}" @class(['flex gap-3', 'text-gray-800 dark:text-gray-200' => ! $entry->done, 'text-gray-500 dark:text-gray-400 line-through' => $entry->done])><span class="min-w-0 flex-1">{{ $entry->is_mit ? '⭐ ' : '' }}{{ $entry->title }}</span><span class="shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ $entry->timeRange() }}</span></li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @elseif ($part === 'week')
            @if ($weekLines !== [])
                <section class="{{ $card }}" aria-labelledby="hub-week">
                    <h3 id="hub-week" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Your last seven days') }}</h3>
                    <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($weekLines as $line)<li>{{ $line }}</li>@endforeach
                    </ul>
                </section>
            @endif
            @if ($reflectionRecent->isNotEmpty())
                <section class="{{ $card }}" aria-labelledby="hub-reflections">
                    <h3 id="hub-reflections" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Recent reflections') }}</h3>
                    <ul class="mt-2 space-y-1.5 text-sm">
                        @foreach ($reflectionRecent as $entry)
                            <li wire:key="hub-reflection-{{ $entry->id }}" class="flex items-baseline gap-2">
                                <span class="shrink-0" aria-hidden="true">{{ $entry->badge()['icon'] }}</span>
                                <span class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-300"><span class="text-gray-500 dark:text-gray-400">{{ $entry->badge()['label'] }}:</span> {{ $entry->title ?: '–' }}</span>
                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->created_at?->isoFormat('DD.MM.') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @else
            @if ($nextSteps !== [])
                <section class="{{ $card }}" aria-labelledby="hub-steps">
                    <h3 id="hub-steps" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Next steps') }}</h3>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($nextSteps as $step)
                            <li class="text-gray-700 dark:text-gray-300"><span class="text-gray-500 dark:text-gray-400">{{ $step['label'] }}:</span> {{ $step['step'] }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif
            {{-- Values & guiding principles --}}
            <section id="values" class="{{ $card }} scroll-mt-20">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Values & guiding principles') }}</h3>
                <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ __('What matters to you – your compass for decisions.') }}</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    @forelse ($values as $index => $value)
                        <span class="group inline-flex items-center gap-1.5 rounded-full bg-indigo-50 px-3 py-1 text-sm text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200" wire:key="val-{{ $index }}">
                            {{ $value }}
                            <button type="button" wire:click="removeValue({{ $index }})" class="text-indigo-400 hover:text-red-600" aria-label="{{ __('Remove') }}">✕</button>
                        </span>
                    @empty
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No values yet – add what you want to stand for.') }}</p>
                    @endforelse
                </div>
                <form wire:submit="addValue" class="mt-3 flex gap-2">
                    <input type="text" wire:model="newValue" maxlength="120" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" placeholder="{{ __('e.g. honesty, health, family …') }}">
                    <x-secondary-button type="submit">+ {{ __('Add') }}</x-secondary-button>
                </form>
            </section>
        @endif
    </div>
</div>
