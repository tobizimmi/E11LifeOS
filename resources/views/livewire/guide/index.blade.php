<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Guide;
use App\Support\Navigation;
use App\Support\PracticeData;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The guide: every area on a card, with search, a short version for members who just take part, PDFs
 * and examples to practise with.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $area = '';

    #[Url(except: false)]
    public bool $short = false;

    public function show(string $key): void
    {
        $this->area = $this->area === $key ? '' : $key;
        $this->search = '';
        $this->short = false;
    }

    public function practise(): void
    {
        PracticeData::create($this->currentUser(), (int) $this->householdId);
        $this->dispatch('toast', message: __('Examples are ready. Look at tasks, notes, recipes and the shopping list.'));
    }

    public function endPractice(): void
    {
        PracticeData::remove($this->currentUser());
        $this->dispatch('toast', message: __('Examples removed.'));
    }

    public function with(): array
    {
        $user = $this->currentUser();
        $cards = Guide::cards($user);

        return [
            'groups' => array_filter(array_map(fn (string $title, string $group): array => ['title' => $title, 'cards' => array_filter($cards, fn (array $card): bool => $card['group'] === $group)], Navigation::groups(), array_keys(Navigation::groups())), fn (array $group): bool => $group['cards'] !== []),
            'hits' => trim($this->search) !== '' ? Guide::search($user, $this->search, 12) : null,
            'shortGuide' => $this->short ? Guide::short() : [],
            'practising' => PracticeData::exists($user),
        ];
    }
}; ?>

@php($box = 'rounded-2xl bg-white shadow-xs dark:bg-gray-800')
@php($link = 'inline-flex min-h-10 items-center gap-1.5 font-medium text-indigo-600 hover:underline dark:text-indigo-300')
<div>
    <x-slot name="header">
        <x-page-header :title="__('Guide')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <label class="relative block">
                <span class="sr-only">{{ __('What would you like to know?') }}</span>
                <x-search-icon class="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-500 dark:text-gray-400" />
                <x-text-input type="search" wire:model.live.debounce.250ms="search" class="block min-h-11 w-full rounded-xl ps-9" placeholder="{{ __('What would you like to know?') }}" />
            </label>

            <div class="flex flex-wrap gap-x-5 text-sm">
                <button type="button" wire:click="$toggle('short')" aria-pressed="{{ $short ? 'true' : 'false' }}" class="{{ $link }}">{{ $short ? __('All areas') : __('Quick guide for members') }}</button>
                <a href="{{ route('guide.pdf', $short ? ['short' => 1] : []) }}" download class="{{ $link }}">{{ $short ? __('Quick guide as PDF') : __('Guide as PDF') }}</a>
                <a href="{{ route('guide.start') }}" wire:navigate class="{{ $link }}">{{ __('Set up in three questions') }}</a>
            </div>

            @if ($hits !== null)
                <ul class="{{ $box }} divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($hits as $hit)
                        <li wire:key="hit-{{ $hit['key'] }}">
                            <button type="button" wire:click="show('{{ $hit['key'] }}')" class="block w-full px-5 py-4 text-start hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $hit['title'] }}</span>
                                <span class="mt-0.5 block text-sm text-gray-600 dark:text-gray-300">{{ $hit['text'] }}</span>
                                @if ($hit['title'] !== $hit['label'])<span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $hit['label'] }}</span>@endif
                            </button>
                        </li>
                    @empty
                        <li class="px-5 py-6 text-sm text-gray-600 dark:text-gray-300">{{ __('Nothing found. Try a single word, or ask us.') }} <a href="{{ route('support.index') }}" wire:navigate class="font-medium text-indigo-600 underline dark:text-indigo-300">{{ __('Ask a question') }}</a></li>
                    @endforelse
                </ul>
            @elseif ($short)
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('For everybody who just wants to take part. Print it or send it on.') }}</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach ($shortGuide as $part)
                        <section class="{{ $box }} p-5 text-sm text-gray-700 dark:text-gray-300">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $part['title'] }}</h3>
                            <p class="mt-1">{{ $part['text'] }}</p>
                            <ul class="mt-2 list-disc space-y-1 ps-5 marker:text-indigo-500">@foreach ($part['points'] as $point)<li>{{ $point }}</li>@endforeach</ul>
                        </section>
                    @endforeach
                </div>
            @else
                <section class="{{ $box }} flex flex-wrap items-center gap-x-5 gap-y-2 p-5 text-sm">
                    <div class="min-w-0 flex-1 basis-60">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Practise with examples') }}</h3>
                        <p class="mt-0.5 text-gray-600 dark:text-gray-300">{{ $practising ? __('The examples start with “Beispiel”. Removing them leaves everything else untouched.') : __('A few tasks, a note, a recipe and a shopping list to try things out. Your household only sees the list.') }}</p>
                    </div>
                    @if ($practising)
                        <x-secondary-button type="button" wire:click="endPractice" wire:loading.attr="disabled">{{ __('Remove examples') }}</x-secondary-button>
                    @else
                        <x-primary-button type="button" wire:click="practise" wire:loading.attr="disabled">{{ __('Add examples') }}</x-primary-button>
                    @endif
                </section>

                @foreach ($groups as $group)
                    <section wire:key="group-{{ $loop->index }}">
                        <h3 class="mb-2 px-1 text-sm font-semibold text-gray-600 dark:text-gray-400">{{ $group['title'] }}</h3>
                        <div class="{{ $box }} divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($group['cards'] as $card)
                                @php($isOpen = $area === $card['key'])
                                <div wire:key="card-{{ $card['key'] }}" id="guide-{{ $card['key'] }}" class="scroll-mt-20" @if ($isOpen) x-data x-init="$el.scrollIntoView({ block: 'start' })" @endif>
                                    <button type="button" wire:click="show('{{ $card['key'] }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" class="flex min-h-14 w-full items-center gap-3 px-5 py-3 text-start">
                                        <x-icon :name="$card['icon']" class="h-5 w-5 shrink-0 text-gray-500 dark:text-gray-400" />
                                        <span class="min-w-0 flex-1"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ $card['label'] }}</span>@unless ($isOpen)<span class="block truncate text-sm text-gray-500 dark:text-gray-400">{{ $card['why'] }}</span>@endunless</span>
                                        <x-icon name="chevron-down" @class(['h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400', 'rotate-180' => $isOpen]) />
                                    </button>
                                    @if ($isOpen)
                                        <div class="px-5 pb-5">
                                            @include('guide.card')
                                            <a href="{{ $card['url'] }}" wire:navigate class="mt-5 inline-flex min-h-10 items-center rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500">{{ __('Open :area', ['area' => $card['label']]) }}</a>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endforeach
            @endif
        </div>
    </div>
</div>
