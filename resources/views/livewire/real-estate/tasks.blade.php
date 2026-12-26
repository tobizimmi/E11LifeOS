<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\RealEstate\EstateTasks;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * "What is to do?" for one property or all of them: urgent first, each with the way to the next step.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public ?int $realEstateId = null;

    public function mount(?int $realEstateId = null): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
    }

    public function snooze(int $realEstateId, string $key, int $days): void
    {
        $realEstate = RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($realEstateId) ?? abort(404);
        EstateTasks::snooze(Auth::user(), $realEstate, $key, $days);
    }

    public function with(): array
    {
        return ['tasks' => EstateTasks::for(Auth::user(), (int) $this->householdId, $this->realEstateId)];
    }
}; ?>

<section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="tasks-heading">
    <h3 id="tasks-heading" class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What is to do?') }}</h3>
    @if ($tasks['now'] === [] && $tasks['soon'] === [])
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">✓ {{ __('Nothing at the moment.') }}</p>
    @endif
    @foreach (['now' => __('Now'), 'soon' => __('Soon')] as $level => $heading)
        @if ($tasks[$level] !== [])
            <div x-data="{ all: false }" class="mt-3">
                <h4 @class(['text-sm font-medium', 'text-red-700 dark:text-red-400' => $level === 'now', 'text-gray-600 dark:text-gray-400' => $level === 'soon'])>{{ $heading }}</h4>
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($tasks[$level] as $task)
                        <li wire:key="task-{{ $task['estate_id'] }}-{{ $task['key'] }}" @if ($loop->index >= 5) x-show="all" x-cloak @endif class="flex items-start gap-3 py-3">
                            <span class="w-6 shrink-0 text-center" aria-hidden="true">{{ $task['icon'] }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="break-words font-medium text-gray-900 dark:text-gray-100">{{ $task['title'] }}</p>
                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ $task['text'] }}</p>
                                @if (! $realEstateId)<p class="break-words text-xs text-gray-600 dark:text-gray-400">{{ $task['estate'] }}</p>@endif
                                <a href="{{ $task['url'] }}" wire:navigate class="inline-flex min-h-10 items-center text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $task['action'] }}</a>
                            </div>
                            <x-more-menu :label="__('Later')">
                                <x-more-item icon="clock" wire:click="snooze({{ $task['estate_id'] }}, '{{ $task['key'] }}', 7)">{{ __('Remind me in a week') }}</x-more-item>
                                <x-more-item icon="clock" wire:click="snooze({{ $task['estate_id'] }}, '{{ $task['key'] }}', 30)">{{ __('Remind me in a month') }}</x-more-item>
                            </x-more-menu>
                        </li>
                    @endforeach
                </ul>
                @if (count($tasks[$level]) > 5)<button type="button" x-show="! all" x-on:click="all = true" class="min-h-10 text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Show all :count', ['count' => count($tasks[$level])]) }}</button>@endif
            </div>
        @endif
    @endforeach
    @if ($tasks['snoozed'] !== [])
        <details class="mt-2 text-sm">
            <summary class="flex min-h-10 cursor-pointer items-center text-gray-600 dark:text-gray-400">{{ trans_choice(':count put off|:count put off', count($tasks['snoozed'])) }}</summary>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($tasks['snoozed'] as $task)
                    <li wire:key="snoozed-{{ $task['estate_id'] }}-{{ $task['key'] }}" class="flex items-center justify-between gap-3 py-1">
                        <span class="min-w-0 break-words text-gray-700 dark:text-gray-300">{{ $task['title'] }} <span class="text-gray-600 dark:text-gray-400">{{ __('until :date', ['date' => \Illuminate\Support\Carbon::parse($task['until'])->format('d.m.Y')]) }}</span></span>
                        <button type="button" wire:click="snooze({{ $task['estate_id'] }}, '{{ $task['key'] }}', 0)" class="min-h-10 shrink-0 text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Bring back') }}</button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
