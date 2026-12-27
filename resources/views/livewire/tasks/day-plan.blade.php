<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\QuickCapture;
use App\Support\TaskContext;
use App\Support\Today\DayPlan;
use App\Support\Today\Replan;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * The plan of one day: what is on it against the time there is, a suggestion to say yes to, and blocks to
 * add (App\Support\Today\DayPlan). Used by "My day" and by the daily routine.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public string $date;

    /** The suggestion is open; nothing changes before it is accepted. */
    public bool $planning = false;

    /** @var list<int> */
    #[Locked]
    public array $top = [];

    /** @var list<int> */
    #[Locked]
    public array $small = [];

    /** @var list<int> tasks the member swapped out */
    #[Locked]
    public array $without = [];

    public bool $clear = false;

    /** @var list<array{id: int, due: ?string, time: ?string, postponed: int}> what "undo" takes back */
    #[Locked]
    public array $undo = [];

    public string $newTask = '';

    /** @var array{title: string, minutes: string, time: string} */
    public array $block = ['title' => '', 'minutes' => '30', 'time' => ''];

    public function mount(string $date, bool $planning = false): void
    {
        abort_unless(Replan::isDay($date), 404);
        $this->resolveHousehold();
        $this->date = $date;

        if ($planning) {
            $this->startPlanning();
        }
    }

    private function plan(): DayPlan
    {
        return new DayPlan($this->currentUser(), (int) $this->householdId, Carbon::parse($this->date), TaskContext::active());
    }

    public function startPlanning(): void
    {
        $this->reset('without', 'clear');
        $suggestion = $this->plan()->suggest();
        $this->top = array_column($suggestion['top'], 'id');
        $this->small = array_column($suggestion['small'], 'id');
        $this->planning = true;
    }

    /**
     * Another task in its place: the best one that is not chosen yet.
     */
    public function swap(int $id): void
    {
        $others = collect($this->picks())->except([...$this->top, ...$this->small, ...$this->without]);
        $next = (in_array($id, $this->small, true) ? $others->firstWhere('minutes', '<=', DayPlan::SMALL) : null)['id'] ?? $others->keys()->first();
        $this->without[] = $id;
        $replace = fn (array $ids): array => array_values(array_filter(array_map(fn (int $chosen): ?int => $chosen === $id ? $next : $chosen, $ids)));
        [$this->top, $this->small] = [$replace($this->top), $replace($this->small)];
    }

    public function dropPick(int $id): void
    {
        $this->without[] = $id;
        [$this->top, $this->small] = [array_values(array_diff($this->top, [$id])), array_values(array_diff($this->small, [$id]))];
    }

    public function cancelPlanning(): void
    {
        $this->reset('planning', 'top', 'small', 'without', 'clear');
    }

    public function accept(): void
    {
        $this->undo = $this->plan()->apply($this->top, $this->small, $this->clear);
        $this->cancelPlanning();
        $this->dispatch('toast', message: __('The day is planned.'), action: $this->undo !== [] ? ['label' => __('Undo'), 'event' => 'day-plan-undo'] : null);
    }

    #[On('day-plan-undo')]
    public function takeBack(): void
    {
        foreach ($this->undo as $move) {
            Replan::back($this->task($move['id']), $move);
        }

        $this->undo = [];
    }

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}

    private function task(int $id): Item
    {
        return Item::query()->forHousehold((int) $this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->currentUser())->findOrFail($id);
    }

    public function toggleTask(int $id): void
    {
        $task = $this->task($id);
        $task->update(['done' => ! $task->done]);

        if ($task->done) {
            $this->dispatch('celebrate');
        }
    }

    public function nextDay(int $id): void
    {
        $this->undo = [Replan::move($this->task($id), Carbon::parse($this->date)->addDay()->toDateString())];
        $this->dispatch('toast', message: __('Moved to the next day'), action: ['label' => __('Undo'), 'event' => 'day-plan-undo']);
    }

    public function toggleTop(int $id, bool $on): void
    {
        if (! $this->plan()->setTop($id, $on)) {
            $this->dispatch('toast', message: __('Three important tasks are enough for a day.'));
        }
    }

    public function takeErrands(): void
    {
        $this->undo = $this->plan()->takeErrands();
        $this->dispatch('toast', message: trans_choice(':count errand comes along.|:count errands come along.', count($this->undo)), action: ['label' => __('Undo'), 'event' => 'day-plan-undo']);
    }

    /**
     * How long it really took; the next task of that name knows it.
     */
    public function setDuration(int $id, string $minutes): void
    {
        $this->plan()->setDuration($id, (int) $minutes);
        $this->dispatch('toast', message: __('Remembered for the next time.'));
    }

    public function addTask(): void
    {
        $text = trim($this->newTask);

        if ($text !== '' && QuickCapture::task($this->currentUser(), (int) $this->householdId, $text, $this->date)) {
            $this->reset('newTask');
        }
    }

    public function addOffer(int $index): void
    {
        $offer = $this->plan()->show()['blocks'][$index] ?? null;

        if ($offer) {
            $this->plan()->addBlock($offer['kind'], $offer['title'], $offer['minutes'], null, $offer['ref_id']);
        }
    }

    public function addOwn(): void
    {
        $block = $this->validate([
            'block.title' => ['required', 'string', 'max:255'],
            'block.minutes' => ['required', 'integer', 'between:5,480'],
            'block.time' => ['nullable', 'date_format:H:i'],
        ], attributes: ['block.title' => __('Title')])['block'];
        $this->plan()->addBlock(DayPlan::OWN, $block['title'], (int) $block['minutes'], $block['time'] ?: null);
        $this->reset('block');
        $this->dispatch('block-added');
    }

    public function toggleBlock(int $id): void
    {
        $this->plan()->toggleBlock($id);
    }

    public function setBlockTime(int $id, string $time): void
    {
        $this->plan()->setBlockTime($id, $time);
    }

    public function removeBlock(int $id): void
    {
        $this->plan()->removeBlock($id);
    }

    /**
     * All tasks to choose from, by id.
     *
     * @return array<int, array{id: int, title: string, minutes: int, reason: string}>
     */
    private function picks(): array
    {
        $suggestion = $this->plan()->suggest();

        return array_column([...$suggestion['top'], ...$suggestion['small'], ...$suggestion['spare']], null, 'id');
    }

    public function with(): array
    {
        $plan = $this->plan();
        $suggestion = $this->planning ? $plan->suggest() : null;
        $picks = $suggestion ? array_column([...$suggestion['top'], ...$suggestion['small'], ...$suggestion['spare']], null, 'id') : [];
        $chosen = array_intersect_key($picks, array_flip([...$this->top, ...$this->small]));

        return [
            'day' => $plan->show(),
            'isToday' => $this->date === today()->toDateString(),
            'topPicks' => array_values(array_filter(array_map(fn (int $id): ?array => $picks[$id] ?? null, $this->top))),
            'smallPicks' => array_values(array_filter(array_map(fn (int $id): ?array => $picks[$id] ?? null, $this->small))),
            'pickedMinutes' => array_sum(array_column($chosen, 'minutes')),
            'freeForPicks' => $suggestion['free'] ?? 0,
            'rest' => count(array_diff($suggestion['movable'] ?? [], $this->top, $this->small)),
        ];
    }
}; ?>

@use('App\Support\Today\DayLoad')
@php
    $card = 'rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5';
    $heading = 'text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
    $load = $day['load'];
    $isFull = $load['planned'] > $load['free'];
@endphp
<div class="space-y-4">
    {{-- How full the day is --}}
    <section class="{{ $card }}">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ Carbon::parse($date)->translatedFormat('l, j. F') }}</h3>
            <p @class(['text-sm', 'font-medium text-amber-700 dark:text-amber-300' => $isFull, 'text-gray-600 dark:text-gray-400' => ! $isFull])>
                {{ __(':time planned', ['time' => DayLoad::label($load['planned'])]) }} · {{ $isFull ? __(':time too much', ['time' => DayLoad::label($load['planned'] - $load['free'])]) : __(':time free', ['time' => DayLoad::label($load['free'] - $load['planned'])]) }}
            </p>
        </div>
        <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="meter" aria-valuemin="0" aria-valuemax="{{ max(1, $load['free']) }}" aria-valuenow="{{ min($load['planned'], max(1, $load['free'])) }}" aria-label="{{ __('How full the day is') }}">
            <div @class(['h-full rounded-full', 'bg-amber-500' => $isFull, 'bg-emerald-500' => ! $isFull]) style="width: {{ $load['free'] > 0 ? min(100, round($load['planned'] / $load['free'] * 100)) : ($load['planned'] > 0 ? 100 : 0) }}%"></div>
        </div>
        @unless ($planning)
            <x-primary-button type="button" wire:click="startPlanning" class="mt-4 w-full justify-center">{{ __('Plan the day') }}</x-primary-button>
        @endunless
    </section>

    @if ($planning)
        {{-- The suggestion --}}
        <section class="{{ $card }} ring-2 ring-indigo-200 dark:ring-indigo-800">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Suggestion') }}</h3>
            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">{{ __(':picked of :free free', ['picked' => DayLoad::label($pickedMinutes), 'free' => DayLoad::label($freeForPicks)]) }}</p>
            @foreach ([__('Important') => $topPicks, __('Small ones in between') => $smallPicks] as $label => $rows)
                @if ($rows !== [])
                    <h4 class="{{ $heading }} mt-4">{{ $label }}</h4>
                    <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <li wire:key="pick-{{ $row['id'] }}" class="flex items-center gap-1 py-2">
                                <span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ DayLoad::label($row['minutes']) }} · {{ $row['reason'] }}</span></span>
                                <button type="button" wire:click="swap({{ $row['id'] }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-indigo-600 hover:bg-gray-100 dark:text-indigo-400 dark:hover:bg-gray-700" aria-label="{{ __('Another one instead of :title', ['title' => $row['title']]) }}" title="{{ __('Another one') }}"><x-icon name="arrow-path" class="size-5" /></button>
                                <button type="button" wire:click="dropPick({{ $row['id'] }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Leave out :title', ['title' => $row['title']]) }}" title="{{ __('Leave out') }}"><x-icon name="x-mark" class="size-5" /></button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
            @if ($topPicks === [] && $smallPicks === [])
                <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ __('There is no open task to choose from. Add one below.') }}</p>
            @endif
            @if ($rest > 0)
                <label class="mt-3 flex min-h-11 items-center gap-3 text-sm text-gray-800 dark:text-gray-200"><input type="checkbox" wire:model="clear" class="size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ trans_choice('Move the other task of this day to the next day|Move the other :count tasks of this day to the next day', $rest) }}</label>
            @endif
            <div class="mt-3 flex flex-wrap gap-2">
                <x-primary-button type="button" wire:click="accept">{{ __('Accept') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="cancelPlanning">{{ __('Cancel') }}</x-secondary-button>
            </div>
        </section>
    @endif

    {{-- The day --}}
    <section class="{{ $card }}">
        @if ($day['timed'] !== [])
            <h4 class="{{ $heading }}">{{ __('With a time') }}</h4>
            <ol class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($day['timed'] as $entry)
                    <li wire:key="{{ $entry['key'] }}" class="flex min-h-12 items-center gap-3 py-1.5">
                        @if (in_array($entry['kind'], DayPlan::KINDS, true))
                            @include('today.day-time')
                        @else
                            <span class="w-12 shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $entry['time'] ?? __('All day') }}</span>
                        @endif
                        @include('today.day-entry')
                    </li>
                @endforeach
            </ol>
        @endif
        @if ($day['open'] !== [])
            <h4 @class([$heading, 'mt-4' => $day['timed'] !== []])>{{ __('In between') }}</h4>
            <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($day['open'] as $entry)
                    <li wire:key="{{ $entry['key'] }}" class="flex min-h-12 items-center gap-3 py-1.5">@include('today.day-entry')</li>
                @endforeach
            </ul>
        @endif
        @if ($day['timed'] === [] && $day['open'] === [])
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $day['done'] !== [] ? __('Everything is done. The rest of the day is yours.') : __('Nothing is planned yet.') }}</p>
        @endif

        @if ($day['errands'] !== [])
            <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl bg-indigo-50 p-3 text-sm dark:bg-indigo-900/30">
                <p class="min-w-0 flex-1 basis-48 text-gray-800 dark:text-gray-200"><span class="font-medium">{{ __('You are out shopping anyway. Do this on the way?') }}</span> {{ implode(', ', array_column($day['errands'], 'title')) }}</p>
                <x-secondary-button type="button" wire:click="takeErrands">{{ __('Take along') }}</x-secondary-button>
            </div>
        @endif

        <form wire:submit="addTask" class="mt-3 flex gap-2">
            <x-text-input id="day-task" wire:model="newTask" class="block min-w-0 flex-1" maxlength="500" placeholder="{{ __('Add a task for this day …') }}" aria-label="{{ __('Task') }}" />
            <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
        </form>

        {{-- Blocks: one tap each --}}
        <div class="mt-3" x-data="{ own: false }" x-on:block-added.window="own = false">
            <div class="flex flex-wrap gap-2">
                @foreach ($day['blocks'] as $index => $offer)
                    <button type="button" wire:key="offer-{{ $offer['kind'] }}-{{ $offer['ref_id'] }}" wire:click="addOffer({{ $index }})" class="min-h-10 rounded-full bg-gray-100 px-3 text-sm text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">＋ {!! \App\Support\Symbols::html($offer['icon']) !!} {{ $offer['title'] }} <span class="text-xs text-gray-500 dark:text-gray-400">{{ DayLoad::label($offer['minutes']) }}</span></button>
                @endforeach
                <button type="button" x-on:click="own = ! own" x-bind:aria-expanded="own" class="min-h-10 rounded-full border border-dashed border-gray-300 px-3 text-sm text-gray-600 dark:border-gray-600 dark:text-gray-300">＋ {{ __('Something else') }}</button>
            </div>
            <form x-show="own" x-cloak wire:submit="addOwn" class="mt-3 flex flex-wrap items-end gap-2">
                <div class="min-w-0 basis-full sm:flex-1 sm:basis-auto"><x-input-label for="block-title" :value="__('What?')" /><x-text-input id="block-title" wire:model="block.title" maxlength="255" class="mt-1 block w-full" placeholder="{{ __('e.g. Nap, playground, phone calls') }}" /></div>
                <div><x-input-label for="block-minutes" :value="__('Duration')" /><select id="block-minutes" wire:model="block.minutes" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">@foreach (DayPlan::CHOICES as $minutes)<option value="{{ $minutes }}">{{ DayLoad::label($minutes) }}</option>@endforeach</select></div>
                <div><x-input-label for="block-time" :value="__('Time (optional)')" /><input id="block-time" type="time" wire:model="block.time" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"></div>
                <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
                <x-input-error :messages="[...$errors->get('block.title'), ...$errors->get('block.time')]" class="basis-full" />
            </form>
        </div>

        @if ($day['done'] !== [])
            <details class="mt-4 text-sm">
                <summary class="flex min-h-11 cursor-pointer items-center text-gray-600 dark:text-gray-400">✓ {{ trans_choice(':count done|:count done', count($day['done'])) }}</summary>
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($day['done'] as $entry)<li wire:key="{{ $entry['key'] }}" class="flex min-h-12 items-center gap-3 py-1.5">@include('today.day-entry')</li>@endforeach
                </ul>
            </details>
        @endif
    </section>
</div>
