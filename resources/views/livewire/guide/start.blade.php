<?php

use App\Support\Navigation;
use App\Support\Onboarding;
use App\Support\StartSetup;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Three questions that put together the menu and the first steps.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** 1 to 3 are the questions, 4 the result, 5 done. */
    public int $step = 1;

    public string $who = '';

    /** @var list<string> */
    public array $goals = [];

    /** @var list<string> */
    public array $services = [];

    public function mount(): void
    {
        $stored = (Auth::user()->nav_preferences ?? [])['start'] ?? null;

        if (is_array($stored)) {
            ['who' => $this->who, 'goals' => $this->goals, 'services' => $this->services] = StartSetup::clean($stored);
        }
    }

    public function choose(string $who): void
    {
        $this->who = $who;
        $this->step = 2;
    }

    public function toggleGoal(string $goal): void
    {
        $this->goals = in_array($goal, $this->goals, true) ? array_values(array_diff($this->goals, [$goal])) : array_slice([...$this->goals, $goal], -StartSetup::MAX_GOALS);
    }

    public function toggleService(string $service): void
    {
        $this->services = in_array($service, $this->services, true) ? array_values(array_diff($this->services, [$service])) : [...$this->services, $service];
    }

    public function go(int $step): void
    {
        $this->step = max(1, min(4, $step));
    }

    public function finish(): void
    {
        StartSetup::apply(Auth::user(), $this->answers());
        $this->step = 5;
        $this->dispatch('navigation-changed');
        $this->dispatch('celebrate');
    }

    /**
     * Back to the menu with everything in it.
     */
    public function showEverything(): void
    {
        Navigation::applyPreset(Auth::user(), 'everything');
        $this->dispatch('navigation-changed');
        $this->dispatch('toast', message: __('Menu updated.'));
    }

    /**
     * @return array{who: string, goals: list<string>, services: list<string>}
     */
    private function answers(): array
    {
        return StartSetup::clean(['who' => $this->who, 'goals' => $this->goals, 'services' => $this->services]);
    }

    public function with(): array
    {
        $user = Auth::user();

        return [
            'questions' => StartSetup::questions(),
            'areas' => $this->step === 4 ? array_intersect_key(Navigation::modules($user), array_flip(StartSetup::areas($user, $this->answers()))) : [],
            'next' => $this->step === 5 ? collect(Onboarding::steps($user))->where('done', false)->where('key', '!=', 'menu')
                // Something that helps today first, settings after that.
                ->sortBy(fn (array $step): int => in_array($step['key'], ['two_factor', 'push', 'briefing'], true) ? 1 : 0)
                ->reject(fn (array $step): bool => $step['key'] === 'household' && $this->who === 'alone')->take(3) : collect(),
        ];
    }
}; ?>

@php($choice = 'flex w-full items-center gap-3 rounded-2xl p-4 text-start ring-1 transition active:scale-[0.99]')
@php($off = 'bg-white ring-gray-200 hover:ring-indigo-400 dark:bg-gray-800 dark:ring-gray-700')
@php($on = 'bg-indigo-50 ring-2 ring-indigo-600 dark:bg-indigo-900/40 dark:ring-indigo-400')
<div>
    <x-slot name="header">
        <x-page-header :title="__('Set up in three questions')" />
    </x-slot>

    <div class="mx-auto max-w-xl px-4 py-6 sm:px-6">
        @if ($step <= 3)
            <div class="mb-6 flex gap-1.5" role="progressbar" aria-valuemin="1" aria-valuemax="3" aria-valuenow="{{ $step }}" aria-label="{{ __(':number of :total', ['number' => $step, 'total' => 3]) }}">
                @foreach ([1, 2, 3] as $dot)<span @class(['h-1.5 flex-1 rounded-full', 'bg-indigo-600 dark:bg-indigo-400' => $dot <= $step, 'bg-gray-200 dark:bg-gray-700' => $dot > $step])></span>@endforeach
            </div>
        @endif

        @if ($step === 1)
            <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('Who is it for?') }}</h2>
            <div class="mt-4 space-y-3">
                @foreach ($questions['who'] as $key => [$emoji, $label])
                    <button type="button" wire:click="choose('{{ $key }}')" aria-pressed="{{ $who === $key ? 'true' : 'false' }}" class="{{ $choice }} {{ $who === $key ? $on : $off }}"><span class="text-2xl" aria-hidden="true">{{ $emoji }}</span><span class="font-medium text-gray-900 dark:text-gray-100">{{ $label }}</span></button>
                @endforeach
            </div>
        @elseif ($step === 2)
            <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('What would you like to sort out first?') }}</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Up to two. The rest can follow later.') }}</p>
            <div class="mt-4 space-y-3">
                @foreach ($questions['goals'] as $key => [$emoji, $label, $hint])
                    @php($picked = in_array($key, $goals, true))
                    <button type="button" wire:click="toggleGoal('{{ $key }}')" aria-pressed="{{ $picked ? 'true' : 'false' }}" class="{{ $choice }} {{ $picked ? $on : $off }}"><span class="text-2xl" aria-hidden="true">{{ $emoji }}</span><span class="min-w-0 flex-1"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ $label }}</span><span class="block text-sm text-gray-500 dark:text-gray-400">{{ $hint }}</span></span>@if ($picked)<x-icon name="check" class="h-5 w-5 text-indigo-600 dark:text-indigo-300" />@endif</button>
                @endforeach
            </div>
        @elseif ($step === 3)
            <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('What do you already use?') }}</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('We show you how to connect it. You can also leave everything empty.') }}</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                @foreach ($questions['services'] as $key => [$emoji, $label])
                    @php($picked = in_array($key, $services, true))
                    <button type="button" wire:click="toggleService('{{ $key }}')" aria-pressed="{{ $picked ? 'true' : 'false' }}" class="{{ $choice }} {{ $picked ? $on : $off }}"><span class="text-2xl" aria-hidden="true">{{ $emoji }}</span><span class="min-w-0 flex-1 font-medium text-gray-900 dark:text-gray-100">{{ $label }}</span>@if ($picked)<x-icon name="check" class="h-5 w-5 text-indigo-600 dark:text-indigo-300" />@endif</button>
                @endforeach
            </div>
        @elseif ($step === 4)
            <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('This will be in your menu') }}</h2>
            <ul class="mt-4 grid grid-cols-2 gap-2">
                @foreach ($areas as $key => $module)<li class="flex min-h-12 items-center gap-2 rounded-xl bg-white px-3 text-sm font-medium text-gray-900 shadow-xs dark:bg-gray-800 dark:text-gray-100"><x-icon :name="$module['icon']" class="h-5 w-5 shrink-0 text-indigo-600 dark:text-indigo-300" /> <span class="min-w-0 break-words">{{ $module['label'] }}</span></li>@endforeach
            </ul>
            <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">{{ __('Everything else stays under “All areas” and in the search. Nothing is deleted, and you can change the menu at any time.') }}</p>
        @else
            <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-100">{{ __('Your menu is ready') }} 🎉</h2>
            @if ($next->isNotEmpty())
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('A good next step:') }}</p>
                <ul class="mt-4 space-y-3">
                    @foreach ($next as $entry)
                        <li><a href="{{ $entry['url'] }}" wire:navigate class="{{ $choice }} {{ $loop->first ? $on : $off }}"><span class="min-w-0 flex-1"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ $entry['label'] }}</span><span class="block text-sm text-gray-500 dark:text-gray-400">{{ $entry['hint'] }}</span></span><x-icon name="chevron-right" class="h-5 w-5 text-gray-400" /></a></li>
                    @endforeach
                </ul>
            @endif
            <div class="mt-6 flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
                <a href="{{ route('dashboard') }}" wire:navigate class="inline-flex min-h-11 items-center rounded-lg bg-indigo-600 px-5 font-semibold text-white hover:bg-indigo-500">{{ __('To the start page') }}</a>
                <a href="{{ route('guide.index') }}" wire:navigate class="inline-flex min-h-10 items-center text-indigo-600 underline dark:text-indigo-300">{{ __('Practise with examples') }}</a>
                <button type="button" wire:click="showEverything" class="min-h-10 text-gray-600 underline dark:text-gray-300">{{ __('Show all areas after all') }}</button>
            </div>
        @endif

        @if ($step > 1 && $step < 5)
            <div class="mt-6 flex items-center justify-between gap-3">
                <x-secondary-button type="button" wire:click="go({{ $step - 1 }})" class="min-h-11">{{ __('Back') }}</x-secondary-button>
                @if ($step === 4)
                    <x-primary-button type="button" wire:click="finish" wire:loading.attr="disabled" class="min-h-11">{{ __('Use this menu') }}</x-primary-button>
                @else
                    <x-primary-button type="button" wire:click="go({{ $step + 1 }})" class="min-h-11" :disabled="$step === 2 && $goals === []">{{ __('Next') }}</x-primary-button>
                @endif
            </div>
        @endif
    </div>
</div>
