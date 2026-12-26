<?php

use App\Support\Guide;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * On every page: the hint for new members under the page's head and the card behind the "?".
 */
new class extends Component
{
    /** The area of the open page. */
    #[Locked]
    public ?string $area = null;

    #[Locked]
    public bool $hint = false;

    /** The card on screen. */
    #[Locked]
    public ?string $open = null;

    /**
     * A household broadcast must not re-render the card.
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        return [];
    }

    public function mount(): void
    {
        $user = Auth::user();
        $this->area = $user ? Guide::keyFor($user, request()->route()?->getName()) : null;
        $this->hint = $user && $this->area !== null && Guide::hintsFor($user, $this->area);
    }

    #[On('open-guide')]
    public function show(?string $key = null): void
    {
        $key ??= $this->area;

        if ($key === null || ! isset(Guide::cards(Auth::user())[$key])) {
            return;
        }

        $this->open = $key;

        if ($key === $this->area) {
            $this->closeHint();
        }
    }

    public function close(): void
    {
        $this->open = null;
    }

    public function closeHint(): void
    {
        if ($this->hint && $this->area !== null) {
            Guide::markSeen(Auth::user(), $this->area);
            $this->hint = false;
        }
    }

    public function noHints(): void
    {
        Guide::hideHints(Auth::user());
        $this->hint = false;
    }

    public function with(): array
    {
        $cards = $this->hint || $this->open !== null ? Guide::cards(Auth::user()) : [];

        return ['about' => $this->hint ? ($cards[$this->area] ?? null) : null, 'card' => $cards[$this->open] ?? null];
    }
}; ?>

<div>
    @if ($about)
        <aside class="mx-auto max-w-7xl px-4 pt-4 sm:px-6 lg:px-8" aria-label="{{ __('Help for this area') }}">
            {{-- One line; the explanation opens on tap. --}}
            <details class="group rounded-2xl bg-white text-sm text-gray-900 shadow-xs dark:bg-gray-800 dark:text-gray-100">
                <summary class="flex min-h-12 cursor-pointer list-none items-center gap-3 py-1 ps-4 pe-1 [&::-webkit-details-marker]:hidden">
                    <x-icon :name="$about['icon']" class="h-5 w-5 shrink-0 text-indigo-600 dark:text-indigo-300" />
                    <span class="min-w-0 flex-1"><span class="font-medium">{{ __('New here: :area', ['area' => $about['label']]) }}</span> <span class="text-indigo-600 group-open:hidden dark:text-indigo-300">{{ __('What is this?') }}</span></span>
                    <button type="button" wire:click="closeHint" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Got it') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                </summary>
                <div class="px-4 pb-3 sm:ps-12">
                    <p>{{ $about['why'] }}</p>
                    <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('Example') }}: {{ $about['example'] }}</p>
                    <div class="mt-1 flex flex-wrap gap-x-5">
                        <button type="button" wire:click="show" class="min-h-10 font-semibold text-indigo-600 dark:text-indigo-300">{{ __('How to start') }}</button>
                        <button type="button" wire:click="noHints" class="min-h-10 text-gray-500 dark:text-gray-400">{{ __('No more hints') }}</button>
                    </div>
                </div>
            </details>
        </aside>
    @endif

    @if ($card)
        <x-sheet close="close" :label="$card['label']" size="lg" wire:key="guide-{{ $card['key'] }}">
            <x-slot:header><strong class="flex items-center gap-2 text-base text-gray-900 dark:text-gray-100"><x-icon :name="$card['icon']" class="h-5 w-5 text-indigo-600 dark:text-indigo-300" /> {{ $card['label'] }}</strong></x-slot:header>
            @include('guide.card')
            <div class="mt-6 flex flex-wrap items-center gap-x-5 border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
                @if ($open !== $area)<a href="{{ $card['url'] }}" wire:navigate class="inline-flex min-h-10 items-center font-semibold text-indigo-600 underline dark:text-indigo-300">{{ __('Open :area', ['area' => $card['label']]) }}</a>@endif
                <a href="{{ route('guide.index') }}" wire:navigate class="inline-flex min-h-10 items-center text-indigo-600 underline dark:text-indigo-300">{{ __('Whole guide') }}</a>
                <a href="{{ route('support.index') }}" wire:navigate class="inline-flex min-h-10 items-center text-indigo-600 underline dark:text-indigo-300">{{ __('Ask a question') }}</a>
            </div>
        </x-sheet>
    @endif
</div>
