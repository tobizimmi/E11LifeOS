<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Today\Replan;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * "My day": the plan of today, tomorrow or another day (tasks/day-plan does the work).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: '')]
    public string $date = '';

    /** Straight into the suggestion (link "Plan the day"). */
    #[Url(except: false)]
    public bool $plan = false;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->show($this->date);
    }

    public function choose(string $date): void
    {
        $this->plan = false;
        $this->show($date);
    }

    private function show(string $date): void
    {
        $this->date = Replan::isDay($date) && $date !== today()->toDateString() && $date <= today()->addDays(30)->toDateString() ? $date : '';
    }
}; ?>

@php($shown = $date !== '' ? $date : today()->toDateString())
<div>
    <x-slot name="header">
        <x-page-header :title="__('My day')">
            @if (\App\Support\Today\FamilyDay::isPossible((int) $householdId))
                <x-header-link :href="route('tasks.family', $date !== '' ? ['date' => $date] : [])" icon="user-group" :label="__('Family day')" />
            @endif
            <x-header-link :href="route('tasks.index')" icon="list-bullet" :label="__('All tasks')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-2xl space-y-4 px-4 sm:px-6">
            <div class="flex gap-2 overflow-x-auto" role="group" aria-label="{{ __('Day') }}">
                @foreach (range(0, 6) as $offset)
                    @php($day = today()->addDays($offset))
                    <button type="button" wire:click="choose('{{ $day->toDateString() }}')" aria-pressed="{{ $shown === $day->toDateString() ? 'true' : 'false' }}" @class(['min-h-11 shrink-0 rounded-full px-4 text-sm font-medium', 'bg-indigo-600 text-white' => $shown === $day->toDateString(), 'bg-white text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200' => $shown !== $day->toDateString()])>{{ $offset === 0 ? __('Today') : ($offset === 1 ? __('Tomorrow') : $day->translatedFormat('D j.')) }}</button>
                @endforeach
            </div>
            <livewire:tasks.day-plan :date="$shown" :planning="$plan" :key="'day-'.$shown" />
        </div>
    </div>
</div>
