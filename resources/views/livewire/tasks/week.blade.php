<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\TaskContext;
use App\Support\Today\Replan;
use App\Support\Today\WeekReview;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * The week in review: what got done, what keeps being put off, and a plan for the new week (Today\WeekReview).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /** @var array<int, string> chosen days by task id; empty: leave it as it is */
    public array $days = [];

    /** @var list<array{id: int, due: ?string, time: ?string, postponed: int}> */
    #[Locked]
    public array $undo = [];

    #[Locked]
    public bool $done = false;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->fillDays();
    }

    /**
     * The suggested day for every task the member has not chosen one for.
     */
    private function fillDays(): void
    {
        $this->days += array_column($this->review()->plan(), 'date', 'id');
    }

    private function review(): WeekReview
    {
        return new WeekReview($this->currentUser(), (int) $this->householdId, TaskContext::active());
    }

    public function accept(): void
    {
        $review = $this->review();
        $days = [];

        foreach ($review->plan() as $row) {
            $days[$row['id']] = array_key_exists($row['id'], $this->days) ? ($this->days[$row['id']] ?: null) : $row['date'];
        }

        $this->undo = $review->accept($days);
        $this->done = true;
        $this->days = [];
        $this->dispatch('celebrate');
        $this->dispatch('toast', message: __('Your week is planned.'), action: $this->undo !== [] ? ['label' => __('Undo'), 'event' => 'week-undo'] : null);
    }

    #[On('week-undo')]
    public function takeBack(): void
    {
        foreach ($this->undo as $move) {
            $task = Item::query()->forHousehold((int) $this->householdId)->ofType(Item::TYPE_TODO)->visibleTo($this->currentUser())->find($move['id']);

            if ($task) {
                Replan::back($task, $move);
            }
        }

        $this->undo = [];
        $this->done = false;
        $this->fillDays();
    }

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void
    {
        $this->fillDays();
    }

    public function remind(bool $on): void
    {
        WeekReview::saveReminds($this->currentUser(), $on);
    }

    public function with(): array
    {
        $review = $this->review();

        return [
            'finished' => $review->done(),
            'before' => count($review->done(1)),
            'postponed' => $review->postponed(),
            'habits' => $review->habits(),
            'week' => $review->days(),
            'plan' => $this->done ? [] : $review->plan(),
            'reminds' => WeekReview::reminds($this->currentUser()),
        ];
    }
}; ?>

@use('App\Support\Today\DayLoad')
@use('Illuminate\Support\Carbon')
@php($card = 'rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5')
<div>
    <x-slot name="header">
        <x-page-header :title="__('Week in review')">
            <x-header-link :href="route('tasks.day')" icon="sun" :label="__('My day')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-2xl space-y-4 px-4 sm:px-6">
            <section class="{{ $card }}">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Done') }}</h3>
                <p class="mt-1 text-3xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ count($finished) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">{{ __('in the last seven days, :count in the week before', ['count' => $before]) }}</span></p>
                @if ($finished !== [])
                    <details class="mt-1 text-sm"><summary class="flex min-h-11 cursor-pointer items-center text-indigo-600 dark:text-indigo-400">{{ __('Show them') }}</summary>
                        <ul class="space-y-1 text-gray-700 dark:text-gray-300">@foreach (array_slice($finished, 0, 40) as $row)<li class="flex gap-3"><span class="w-8 shrink-0 text-gray-500 dark:text-gray-400">{{ $row['day'] }}</span><span class="min-w-0 break-words">{{ $row['title'] }}</span></li>@endforeach</ul>
                    </details>
                @endif
                @foreach ($habits as $line)<p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $line }}</p>@endforeach
            </section>

            @if ($postponed !== [])
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Put off again and again') }}</h3>
                    <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">{{ __('Does it still need doing, or can it be smaller, given away or dropped?') }}</p>
                    <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($postponed as $row)
                            <li wire:key="post-{{ $row['id'] }}" class="flex items-center gap-3 py-2">
                                <span class="min-w-0 flex-1"><span class="block break-words text-sm text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ trans_choice('postponed :count time|postponed :count times', $row['postponed']) }}</span></span>
                                <button type="button" x-on:click="$dispatch('open-replan', { task: {{ $row['id'] }} })" class="min-h-10 shrink-0 rounded-lg bg-indigo-50 px-3 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">{{ __('What now?') }}</button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="{{ $card }}">
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('The new week') }}</h3>
                <ol class="mt-3 grid grid-cols-7 gap-1.5 text-center">
                    @foreach ($week as $date => $day)
                        @php($share = $day['free'] > 0 ? min(100, round($day['planned'] / $day['free'] * 100)) : ($day['planned'] > 0 ? 100 : 0))
                        <li wire:key="load-{{ $date }}"><a href="{{ route('tasks.day', ['date' => $date]) }}" wire:navigate class="block rounded-lg py-1 hover:bg-gray-50 dark:hover:bg-gray-700" aria-label="{{ Carbon::parse($date)->translatedFormat('l') }}: {{ __(':time planned', ['time' => DayLoad::label($day['planned'])]) }}">
                            <span class="mx-auto flex h-14 w-4 items-end overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><span @class(['block w-full', 'bg-amber-500' => $day['planned'] > $day['free'], 'bg-emerald-500' => $day['planned'] <= $day['free']]) style="height: {{ $share }}%"></span></span>
                            <span class="mt-1 block text-xs text-gray-600 dark:text-gray-400">{{ Carbon::parse($date)->translatedFormat('D') }}</span>
                        </a></li>
                    @endforeach
                </ol>
                @if ($plan !== [])
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($plan as $row)
                            <li wire:key="plan-{{ $row['id'] }}" class="flex items-center gap-3 py-2">
                                <span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ DayLoad::label($row['minutes']) }} · {{ $row['reason'] }}</span></span>
                                <select wire:model="days.{{ $row['id'] }}" class="shrink-0 rounded-lg border-gray-200 py-2 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Day for :title', ['title' => $row['title']]) }}">
                                    @foreach (array_keys($week) as $date)<option value="{{ $date }}">{{ Carbon::parse($date)->translatedFormat('D j.') }}</option>@endforeach
                                    <option value="">{{ __('Leave it') }}</option>
                                </select>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ $done ? __('Your week is planned. Have a good start!') : __('Nothing is left over. The new week is yours.') }}</p>
                @endif
                @unless ($done)
                    <x-primary-button type="button" wire:click="accept" class="mt-4 w-full justify-center">{{ $plan !== [] ? __('Plan the week like this') : __('Finish') }}</x-primary-button>
                @endunless
            </section>

            <label class="flex min-h-11 items-center gap-3 px-1 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:click="remind({{ $reminds ? 'false' : 'true' }})" @checked($reminds) class="size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Remind me on Sundays at 6 pm') }}</label>
        </div>
    </div>
</div>
