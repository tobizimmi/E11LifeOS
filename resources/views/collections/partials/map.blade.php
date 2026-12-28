{{-- Entries on a map; nothing goes to the map service before it is switched on for the collection. --}}
<section class="space-y-3 rounded-2xl bg-white p-3 shadow-xs dark:bg-gray-800 sm:p-4">
    @if (! $collection->map_enabled)
        <div class="mx-auto max-w-md py-8 text-center">
            <p class="text-4xl" aria-hidden="true">🗺️</p>
            <h2 class="mt-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Switch on the map?') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('The addresses in “:field” then go to the map services of OpenStreetMap, to find them on the map. Titles and other fields stay here. Your device loads the map pictures from there, so they see its internet address.', ['field' => $addressProperty->name]) }}</p>
            <x-primary-button type="button" wire:click="setMap(true)" class="mt-4">{{ __('Switch on the map') }}</x-primary-button>
        </div>
    @else
        @if ($map['waiting'] > 0 && ! $mapFailed)
            <p wire:poll.1500ms="locateNext" class="text-sm text-gray-500 dark:text-gray-400" role="status">{{ trans_choice('Still looking for :count address …|Still looking for :count addresses …', $map['waiting']) }}</p>
        @elseif ($mapFailed)
            <p class="text-sm text-amber-700 dark:text-amber-300">{{ __('The map service does not answer at the moment.') }} <button type="button" wire:click="locateNext" class="underline">{{ __('Try again') }}</button></p>
        @endif
        <div x-data="entryMap" class="isolate">
            <div x-ref="data" data-pins="{{ json_encode($map['pins']) }}" hidden></div>
            <div wire:ignore x-ref="map" class="h-[60vh] min-h-[20rem] w-full rounded-xl bg-gray-100 dark:bg-gray-700" role="region" aria-label="{{ __('Map') }}"></div>
            <p x-show="failed" x-cloak class="mt-2 text-sm text-red-600">{{ __('The map could not be loaded.') }}</p>
        </div>
        @if ($map['unknown'] !== [])
            <details class="text-sm text-gray-600 dark:text-gray-300">
                <summary class="cursor-pointer py-1">{{ trans_choice(':count address was not found|:count addresses were not found', count($map['unknown'])) }}</summary>
                <ul class="mt-1">
                    @foreach ($map['unknown'] as $lost)
                        <li wire:key="map-lost-{{ $lost->id }}"><button type="button" wire:click="openEntry({{ $lost->id }})" class="min-h-[2.5rem] text-start underline">{{ $lost->title }}</button> <span class="text-gray-500">{{ $lost->propertyValue($addressProperty) }}</span></li>
                    @endforeach
                </ul>
            </details>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
            <span>{{ $map['without'] > 0 ? trans_choice(':count entry without an address|:count entries without an address', $map['without']) : '' }}</span>
            <button type="button" wire:click="setMap(false)" class="min-h-[2.5rem] underline">{{ __('Switch off the map') }}</button>
        </div>
    @endif
</section>
