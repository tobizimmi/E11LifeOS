{{-- A collection inside a page: its name, the way it is shown, tools on demand and a new entry. --}}
@php
    $embedModes = array_filter([
        'table' => '▤ '.__('Table'),
        'list' => '☰ '.__('List'),
        'cards' => '▦ '.__('Cards'),
        'board' => $selectProperties->isNotEmpty() ? '▥ '.__('Board') : null,
        'calendar' => $dateProperty ? '📅 '.__('Calendar') : null,
        'timeline' => $dateProperty ? '📊 '.__('Timeline') : null,
        'map' => $addressProperty ? '🗺️ '.__('Map') : null,
        'chart' => $canChart ? '📈 '.__('Diagram') : null,
        'gallery' => $hasPictures ? '🖼️ '.__('Gallery') : null,
        'feed' => '📰 '.__('Feed'),
    ]);
    $embedSelect = 'min-w-0 max-w-[11rem] rounded-full border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100';
@endphp
<div class="flex flex-wrap items-center gap-2">
    <a href="{{ route('collections.show', $collection->id) }}" wire:navigate class="min-w-0 flex-1 basis-40 truncate font-semibold text-gray-900 hover:underline dark:text-gray-100" title="{{ __('Open collection') }}">{{ $collection->displayIcon() }} {{ $collection->name }}</a>
    @if ($savedViews->isNotEmpty())
        <select wire:key="embed-view-{{ $activeView }}" wire:change="chooseEmbedView($event.target.value)" aria-label="{{ __('Saved view') }}" class="{{ $embedSelect }}">
            <option value="">{{ __('All') }}</option>
            @foreach ($savedViews as $savedView)
                <option value="{{ $savedView->id }}" @selected($activeView === (string) $savedView->id)>{{ $savedView->name }}</option>
            @endforeach
        </select>
    @endif
    <select wire:key="embed-mode-{{ $currentView }}" wire:change="$set('viewMode', $event.target.value)" aria-label="{{ __('View') }}" class="{{ $embedSelect }}">
        @foreach ($embedModes as $modeKey => $modeLabel)
            <option value="{{ $modeKey }}" @selected($currentView === $modeKey)>{{ $modeLabel }}</option>
        @endforeach
    </select>
    @unless ($showTools)@include('collections.partials.steps')@endunless
    <button type="button" wire:click="$toggle('showTools')" aria-expanded="{{ $showTools ? 'true' : 'false' }}" title="{{ __('Search, filter and sort') }}" aria-label="{{ __('Search, filter and sort') }}" @class(['rounded-full p-2 ring-1', 'bg-indigo-50 text-indigo-700 ring-indigo-300 dark:bg-indigo-900/40 dark:text-indigo-200' => $showTools || $filterRows !== [] || $search !== '', 'text-gray-600 ring-gray-300 dark:text-gray-300 dark:ring-gray-600' => ! $showTools && $filterRows === [] && $search === ''])><x-icon name="magnifying-glass" class="h-4 w-4" /></button>
    <button type="button" wire:click="newEntry" title="{{ __('New entry') }}" aria-label="{{ __('New entry') }}" class="rounded-full bg-indigo-600 p-2 text-white hover:bg-indigo-700"><x-icon name="plus" class="h-4 w-4" stroke-width="2" /></button>
</div>
