<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Search\DocumentSearch;
use App\Support\Search\EntrySearch;
use App\Support\Search\SearchFilter;
use App\Support\Search\SearchTerm;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * All hits of a search with filters: area, period, order and "only in titles". The palette (⌘K)
 * opens it with Enter; the address holds the whole search.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /** Hits per area while all areas are shown, and of one area with each "Show more". */
    private const FEW = 5;

    private const STEP = 25;

    private const MAX = 200;

    #[Url(except: '')]
    public string $q = '';

    #[Url(except: '')]
    public string $area = '';

    #[Url(except: '')]
    public string $period = '';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Url(except: 'best')]
    public string $order = 'best';

    #[Url(except: false)]
    public bool $titles = false;

    public int $limit = self::STEP;

    public function updated(string $property): void
    {
        if ($property !== 'limit') {
            $this->limit = self::STEP;
        }
    }

    public function choose(string $area): void
    {
        $this->area = $area;
        $this->limit = self::STEP;
    }

    public function more(): void
    {
        $this->limit = min(self::MAX, $this->limit + self::STEP);
    }

    public function resetFilters(): void
    {
        $this->reset('area', 'period', 'from', 'to', 'order', 'titles', 'limit');
    }

    public function with(): array
    {
        $term = SearchTerm::parse($this->q);
        $filter = SearchFilter::make($this->period, $this->from, $this->to, $this->order, $this->titles);
        $areas = EntrySearch::areas();
        $sources = DocumentSearch::sources(Auth::user());
        $area = array_key_exists($this->area, $areas + $sources) ? $this->area : '';
        // One more than shown tells whether there is more.
        $found = $this->householdId === null ? [] : (new EntrySearch(Auth::user(), $this->householdId, $term, $filter))->all(self::FEW + 1, [$area => $this->limit + 1]);

        return [
            'term' => $term,
            'searched' => ! $term->tooShort(),
            'areas' => array_intersect_key($areas, $found + [$area => true]),
            'sources' => $sources,
            'found' => $found,
            'shown' => $area,
            'filtered' => $area !== '' || $this->period !== '' || $this->order !== 'best' || $this->titles,
            // What the outside sources are asked for; they load by themselves.
            'params' => ['q' => $term->raw, 'page' => 1, 'period' => $this->period, 'from' => $this->from, 'to' => $this->to, 'order' => $this->order, 'titles' => $this->titles ? 1 : 0, 'limit' => array_key_exists($area, $sources) ? $this->limit : 10],
        ];
    }
}; ?>

@php
    $select = 'min-h-11 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $chip = fn (bool $on): string => 'inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded-full px-4 text-sm font-medium whitespace-nowrap '.($on ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-200 ring-inset hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700');
    $few = 5;
@endphp
<div>
    <x-slot name="header">
        <x-page-header :title="__('Search')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8" x-data="{ counts: {} }" x-on:source-count="counts = { ...counts, [$event.detail.source]: $event.detail.count }">
            <section class="space-y-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                <div class="relative">
                    <x-icon name="magnifying-glass" class="pointer-events-none absolute start-3 top-3.5 h-5 w-5 text-gray-500 dark:text-gray-400" />
                    <input type="search" enterkeyhint="search" wire:model.live.debounce.350ms="q" @if ($q === '') autofocus @endif class="min-h-12 w-full rounded-xl border-gray-300 ps-10 text-base dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" placeholder="{{ __('What are you looking for?') }}" aria-label="{{ __('Search') }}">
                </div>
                <div class="grid grid-cols-2 items-center gap-2 sm:grid-cols-[repeat(2,minmax(0,12rem))_1fr_auto]">
                    <select wire:model.live="period" class="{{ $select }}" aria-label="{{ __('Period') }}">
                        @foreach (['' => __('Any time'), 'week' => __('Last 7 days'), 'month' => __('Last month'), 'year' => __('Last year (12 months)'), 'custom' => __('From – to')] as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <select wire:model.live="order" class="{{ $select }}" aria-label="{{ __('Sort') }}">
                        @foreach (['best' => __('Best first'), 'newest' => __('Newest first'), 'oldest' => __('Oldest first')] as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" wire:model.live="titles" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Only in titles') }}
                    </label>
                    @if ($filtered)<button type="button" wire:click="resetFilters" class="min-h-11 text-end text-sm text-gray-600 underline dark:text-gray-300">{{ __('Reset filters') }}</button>@endif
                </div>
                @if ($period === 'custom')
                    <div class="grid grid-cols-2 gap-2 sm:max-w-md">
                        <label class="text-xs text-gray-500 dark:text-gray-400">{{ __('From') }}<input type="date" wire:model.live="from" class="mt-1 {{ $select }}"></label>
                        <label class="text-xs text-gray-500 dark:text-gray-400">{{ __('Until') }}<input type="date" wire:model.live="to" class="mt-1 {{ $select }}"></label>
                    </div>
                @endif
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Several words: all must occur. “in quotes” only together, -word leaves something out.') }}</p>
            </section>

            @if ($searched)
                <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0" role="group" aria-label="{{ __('Area') }}">
                    <button type="button" wire:click="choose('')" class="{{ $chip($shown === '') }}" aria-pressed="{{ $shown === '' ? 'true' : 'false' }}">{{ __('All') }}</button>
                    @foreach ($areas as $key => $label)
                        @php($number = min(count($found[$key] ?? []), $shown === $key ? $limit : $few))
                        <button type="button" wire:key="chip-{{ $key }}" wire:click="choose('{{ $key }}')" class="{{ $chip($shown === $key) }}" aria-pressed="{{ $shown === $key ? 'true' : 'false' }}">{{ $label }} <span class="opacity-70 tabular-nums">{{ $number }}{{ count($found[$key] ?? []) > $number ? '+' : '' }}</span></button>
                    @endforeach
                    @foreach ($sources as $key => $label)
                        <button type="button" wire:key="chip-{{ $key }}" wire:click="choose('{{ $key }}')" class="{{ $chip($shown === $key) }}" aria-pressed="{{ $shown === $key ? 'true' : 'false' }}">{{ $label }} <span class="opacity-70 tabular-nums" x-text="counts['{{ $key }}'] ?? '…'"></span></button>
                    @endforeach
                </div>

                <div class="space-y-4" wire:loading.class="opacity-50" wire:target="q, choose, period, from, to, order, titles, resetFilters">
                    @foreach ($found as $key => $hits)
                        @continue($shown !== '' && $shown !== $key)
                        @php($number = $shown === $key ? $limit : $few)
                        <section wire:key="area-{{ $key }}" class="overflow-hidden rounded-2xl bg-white pt-4 pb-2 shadow-xs dark:bg-gray-800">
                            <h3 class="px-4 pb-1 font-semibold text-gray-900 dark:text-gray-100">{{ $areas[$key] }}</h3>
                            <ul>
                                @foreach (array_slice($hits, 0, $number) as $hit)
                                    <li wire:key="hit-{{ $key }}-{{ $loop->index }}-{{ md5($hit['url'].$hit['label']) }}">
                                        <a href="{{ $hit['url'] }}" wire:navigate class="block px-4 py-2.5 text-gray-900 hover:bg-indigo-50 focus-visible:bg-indigo-50 focus-visible:outline-hidden dark:text-gray-100 dark:hover:bg-gray-700 dark:focus-visible:bg-gray-700">
                                            <span class="flex items-start gap-3">
                                                <span class="min-w-0 flex-1 font-medium break-words">{{ $term->highlight($hit['label']) }} @if ($hit['private'])<x-private-badge />@endif</span>
                                                @php($day = $hit['date'] ? \Illuminate\Support\Carbon::parse($hit['date'])->format('d.m.Y') : '')
                                                @if ($day !== '' && ! str_contains($hit['label'], $day))<span class="shrink-0 pt-0.5 text-xs text-gray-500 tabular-nums dark:text-gray-400">{{ $day }}</span>@endif
                                            </span>
                                            @if ($hit['detail'] !== '')<span class="mt-0.5 line-clamp-2 text-sm break-words text-gray-500 dark:text-gray-400">{{ $term->highlight($hit['detail']) }}</span>@endif
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                            @if (count($hits) > $number)
                                <button type="button" wire:click="{{ $shown === $key ? 'more' : "choose('".$key."')" }}" class="min-h-11 px-4 text-sm font-medium text-indigo-700 underline dark:text-indigo-300">{{ $shown === $key ? __('Show more') : __('All in :area', ['area' => $areas[$key]]) }}</button>
                            @endif
                        </section>
                    @endforeach
                    @if ($found === [] && ($shown === '' || isset($areas[$shown])))
                        <p class="rounded-2xl bg-white p-5 text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-300">{{ $filtered ? __('Nothing found with these filters.') : __('Nothing found in your entries.') }}</p>
                    @elseif ($shown !== '' && isset($areas[$shown]) && ! isset($found[$shown]))
                        <p class="rounded-2xl bg-white p-5 text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-300">{{ __('Nothing found here.') }}</p>
                    @endif
                </div>

                {{-- Each outside source loads by itself; a slow one never holds up the rest. --}}
                @foreach ($sources as $key => $heading)
                    <section wire:key="source-{{ $key }}" x-data="e11SourceSearch(@js(route('search.source', $key)))" x-effect="$dispatch('source-count', { source: '{{ $key }}', count: { done: count + (more ? '+' : ''), failed: '–' }[state] ?? '…' })" @class(['overflow-hidden rounded-2xl bg-white pt-4 pb-2 shadow-xs dark:bg-gray-800', 'hidden' => $shown !== '' && $shown !== $key])>
                        {{-- A new search brings a new element, which starts the request. --}}
                        <span wire:key="ask-{{ $key }}-{{ md5(json_encode($params)) }}" x-init="look(@js($params), 50)" class="hidden"></span>
                        <h3 class="px-4 pb-1 font-semibold text-gray-900 dark:text-gray-100">{{ $heading }}</h3>
                        <div wire:ignore>
                            <p x-show="state === 'loading'" class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400" role="status">{{ __('Searching …') }}</p>
                            <p x-show="state === 'failed'" x-cloak class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Not reachable at the moment.') }}</p>
                            <div x-html="html"></div>
                        </div>
                        <button type="button" x-show="more" x-cloak wire:click="{{ $shown === $key ? 'more' : "choose('".$key."')" }}" class="min-h-11 px-4 text-sm font-medium text-indigo-700 underline dark:text-indigo-300">{{ __('Show more') }}</button>
                    </section>
                @endforeach
            @elseif (trim($q) !== '')
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Type at least two characters.') }}</p>
            @endif
        </div>
    </div>
</div>
