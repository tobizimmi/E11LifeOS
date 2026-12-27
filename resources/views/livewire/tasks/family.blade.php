<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\User;
use App\Support\QuickCapture;
use App\Support\Today\FamilyDay;
use App\Support\Today\Replan;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The day of everybody in the household side by side: who has time, who takes what (Today\FamilyDay).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: '')]
    public string $date = '';

    /** @var array{task: int, member: ?int}|null who had the task before */
    #[Locked]
    public ?array $undo = null;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->choose($this->date);
    }

    public function choose(string $date): void
    {
        $this->date = Replan::isDay($date) && $date !== today()->toDateString() && $date <= today()->addDays(30)->toDateString() ? $date : '';
    }

    private function family(): FamilyDay
    {
        return new FamilyDay($this->currentUser(), (int) $this->householdId, $this->date !== '' ? Carbon::parse($this->date) : today());
    }

    public function give(int $task, int $member): void
    {
        $this->undo = ['task' => $task, 'member' => $this->family()->give($task, $member)];
        $name = QuickCapture::members((int) $this->householdId)[$member] ?? '';
        $this->dispatch('toast', message: $member === $this->currentUser()->id ? __('You take it.') : __(':name gets it and can accept or hand it back.', ['name' => $name]), action: ['label' => __('Undo'), 'event' => 'family-undo']);
    }

    #[On('family-undo')]
    public function takeBack(): void
    {
        if ($this->undo !== null) {
            $this->family()->give($this->undo['task'], $this->undo['member']);
            $this->undo = null;
        }
    }

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}

    public function showBusy(bool $on): void
    {
        FamilyDay::saveBusy($this->currentUser(), $on);
    }

    public function with(): array
    {
        return [
            'day' => $this->family()->show(),
            'shown' => $this->date !== '' ? $this->date : today()->toDateString(),
            'busyShown' => FamilyDay::showsBusy(User::findOrFail($this->currentUser()->id)),
        ];
    }
}; ?>

@use('App\Support\Today\DayLoad')
@use('App\Support\Today\DayPlan')
@php($first = fn (string $name): string => \Illuminate\Support\Str::before(trim($name), ' '))
<div>
    <x-slot name="header">
        <x-page-header :title="__('Family day')">
            <x-header-link :href="route('tasks.day', $date !== '' ? ['date' => $date] : [])" icon="sun" :label="__('My day')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-5xl space-y-4 px-4 sm:px-6">
            <div class="flex gap-2 overflow-x-auto" role="group" aria-label="{{ __('Day') }}">
                @foreach (range(0, 6) as $offset)
                    @php($choice = today()->addDays($offset))
                    <button type="button" wire:click="choose('{{ $choice->toDateString() }}')" aria-pressed="{{ $shown === $choice->toDateString() ? 'true' : 'false' }}" @class(['min-h-11 shrink-0 rounded-full px-4 text-sm font-medium', 'bg-indigo-600 text-white' => $shown === $choice->toDateString(), 'bg-white text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200' => $shown !== $choice->toDateString()])>{{ $offset === 0 ? __('Today') : ($offset === 1 ? __('Tomorrow') : $choice->translatedFormat('D j.')) }}</button>
                @endforeach
            </div>

            {{-- Who has time: side by side on every screen --}}
            <section class="grid gap-3" style="grid-template-columns: repeat({{ min(count($day['members']), 2) }}, minmax(0, 1fr))" aria-label="{{ __('Who has time') }}">
                @foreach ($day['members'] as $member)
                    @php($isFull = $member['left'] < 0)
                    <div wire:key="free-{{ $member['id'] }}" class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <h3 class="truncate font-semibold text-gray-900 dark:text-gray-100">{{ $member['me'] ? __('You') : $first($member['name']) }}</h3>
                        <p @class(['mt-0.5 text-sm', 'text-amber-700 dark:text-amber-300' => $isFull, 'text-emerald-700 dark:text-emerald-400' => ! $isFull])>{{ $isFull ? __(':time too much', ['time' => DayLoad::label(-$member['left'])]) : __(':time free', ['time' => DayLoad::label($member['left'])]) }}</p>
                        <div class="mt-2 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" aria-hidden="true"><div @class(['h-full rounded-full', 'bg-amber-500' => $isFull, 'bg-emerald-500' => ! $isFull]) style="width: {{ $member['free'] > 0 ? min(100, round($member['planned'] / $member['free'] * 100)) : ($member['planned'] > 0 ? 100 : 0) }}%"></div></div>
                        @unless ($member['me'] || $member['shares'])<p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Private things are not counted.') }}</p>@endunless
                    </div>
                @endforeach
            </section>

            @if ($day['open'] !== [])
                <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Who takes this?') }}</h3>
                    <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($day['open'] as $row)
                            <li wire:key="open-{{ $row['key'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                <a href="{{ $row['url'] }}" data-open-task="{{ $row['id'] }}" class="min-w-0 flex-1 basis-40 hover:underline"><span class="block break-words text-sm text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$row['time'], DayLoad::label($row['minutes'])])) }}</span></a>
                                @foreach ($day['members'] as $member)
                                    <button type="button" wire:click="give({{ $row['id'] }}, {{ $member['id'] }})" class="min-h-10 rounded-lg px-3 text-sm font-medium text-indigo-700 hover:bg-indigo-50 dark:text-indigo-300 dark:hover:bg-gray-700">{{ $member['me'] ? __('Me') : $first($member['name']) }}</button>
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <div class="grid gap-4 md:grid-cols-2">
                @foreach ($day['members'] as $member)
                    <section wire:key="day-{{ $member['id'] }}" class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $member['me'] ? __('Your day') : __('The day of :name', ['name' => $first($member['name'])]) }}</h3>
                        <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($member['rows'] as $row)
                                <li wire:key="{{ $member['id'] }}-{{ $row['key'] }}" x-data="{ open: false }" class="flex flex-wrap items-center gap-x-3 py-2">
                                    <span class="w-11 shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $row['time'] ?? '–' }}</span>
                                    <span class="min-w-0 flex-1">
                                        @if ($row['kind'] === 'task' || $row['kind'] === 'private')
                                            <a href="{{ $row['url'] }}" data-open-task="{{ $row['id'] }}" class="block break-words text-sm text-gray-900 hover:underline dark:text-gray-100">{{ $row['title'] }}</a>
                                        @else
                                            <span class="block break-words text-sm text-gray-900 dark:text-gray-100">{!! \App\Support\Symbols::html(DayPlan::ICONS[$row['kind']] ?? '🗓️') !!} {{ $row['title'] }}</span>
                                        @endif
                                        @if ($row['minutes'] > 0)<span class="block text-xs text-gray-500 dark:text-gray-400">{{ DayLoad::label($row['minutes']) }}</span>@endif
                                    </span>
                                    @if ($row['kind'] === 'task' && count($day['members']) > 1)
                                        @php($others = array_values(array_filter($day['members'], fn (array $other): bool => $other['id'] !== $member['id'])))
                                        @if (count($others) === 1)
                                            <button type="button" wire:click="give({{ $row['id'] }}, {{ $others[0]['id'] }})" class="flex min-h-10 items-center gap-1 rounded-lg px-2 text-sm text-indigo-700 hover:bg-indigo-50 dark:text-indigo-300 dark:hover:bg-gray-700" aria-label="{{ __('Give :title to :name', ['title' => $row['title'], 'name' => $others[0]['me'] ? __('Me') : $others[0]['name']]) }}"><x-icon name="arrow-right" class="size-4" />{{ $others[0]['me'] ? __('Me') : $first($others[0]['name']) }}</button>
                                        @else
                                            <select x-on:change="if ($event.target.value) { $wire.give({{ $row['id'] }}, Number($event.target.value)) }" class="rounded-lg border-gray-200 py-1.5 text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Give :title to …', ['title' => $row['title']]) }}"><option value="">{{ __('Give to …') }}</option>@foreach ($others as $other)<option value="{{ $other['id'] }}">{{ $other['me'] ? __('Me') : $other['name'] }}</option>@endforeach</select>
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                            @foreach ($member['busy'] as $index => $row)
                                <li wire:key="busy-{{ $member['id'] }}-{{ $index }}" class="flex items-center gap-3 py-2 text-sm text-gray-500 dark:text-gray-400"><span class="w-11 shrink-0 text-xs tabular-nums">{{ $row['time'] ?? '–' }}</span>{{ __('Busy') }}@if ($row['minutes'] > 0) · {{ DayLoad::label($row['minutes']) }}@endif</li>
                            @endforeach
                        </ul>
                        @if ($member['rows'] === [] && $member['busy'] === [])<p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Nothing is planned yet.') }}</p>@endif
                    </section>
                @endforeach
            </div>

            <label class="flex min-h-11 items-start gap-3 px-1 text-sm text-gray-700 dark:text-gray-300">
                <input type="checkbox" wire:click="showBusy({{ $busyShown ? 'false' : 'true' }})" @checked($busyShown) class="mt-0.5 size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
                <span>{{ __('Show my private times to the family as “busy”') }}<span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Only time and duration, never what it is.') }}</span></span>
            </label>
        </div>
    </div>
</div>
