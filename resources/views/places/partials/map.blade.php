{{-- The filtered places on a map; nothing goes to the map service before the household switched it on. --}}
<section class="space-y-3 rounded-2xl bg-white p-3 shadow-xs dark:bg-gray-800 sm:p-4">
    @if (! $mapOn)
        <div class="mx-auto max-w-md py-8 text-center">
            <p class="text-4xl" aria-hidden="true">🗺️</p>
            <h2 class="mt-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Switch on the map?') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('Name, address and city of your places then go to the map services of OpenStreetMap, to find them on the map. Hints, notes and ratings stay here. Your device loads the map pictures from there, so they see its internet address. This applies to the whole household.') }}</p>
            <x-primary-button type="button" wire:click="setMap(true)" class="mt-4">{{ __('Switch on the map') }}</x-primary-button>
        </div>
    @else
        @if ($map['waiting'] > 0 && ! $mapFailed)
            <p wire:poll.1500ms="locateNext" class="text-sm text-gray-500 dark:text-gray-400" role="status">{{ trans_choice('Still looking for :count place …|Still looking for :count places …', $map['waiting']) }}</p>
        @elseif ($mapFailed)
            <p class="text-sm text-amber-700 dark:text-amber-300">{{ __('The map service does not answer at the moment.') }} <button type="button" wire:click="locateNext" class="underline">{{ __('Try again') }}</button></p>
        @endif
        <div x-data="entryMap" class="isolate">
            <div x-ref="data" data-pins="{{ json_encode($places->whereNotNull('latitude')->map(fn ($spot) => ['id' => $spot->id, 'lat' => $spot->latitude, 'lng' => $spot->longitude, 'icon' => $categories[$spot->category]['icon'] ?? '📍', 'title' => $spot->name.($spot->hint ? ' – '.$spot->hint : '')])->values()) }}" data-here="{{ json_encode($here) }}" hidden></div>
            <div wire:ignore x-ref="map" class="h-[60vh] min-h-[20rem] w-full rounded-xl bg-gray-100 dark:bg-gray-700" role="region" aria-label="{{ __('Map') }}"></div>
            <p x-show="failed" x-cloak class="mt-2 text-sm text-red-600">{{ __('The map could not be loaded.') }}</p>
        </div>
        @if ($map['unknown']->isNotEmpty())
            <details class="text-sm text-gray-600 dark:text-gray-300">
                <summary class="cursor-pointer py-1">{{ trans_choice(':count place was not found|:count places were not found', $map['unknown']->count()) }}</summary>
                <ul class="mt-1">
                    @foreach ($map['unknown'] as $lost)
                        <li wire:key="map-lost-{{ $lost->id }}"><button type="button" wire:click="edit({{ $lost->id }})" class="min-h-[2.5rem] text-start underline">{{ $lost->name }}</button> <span class="text-gray-500 dark:text-gray-400">{{ $lost->address ?: $lost->city }}</span></li>
                    @endforeach
                </ul>
            </details>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
            <span>{{ $map['without'] > 0 ? trans_choice(':count place without address or city|:count places without address or city', $map['without']) : '' }}</span>
            <button type="button" wire:click="setMap(false)" class="min-h-[2.5rem] underline">{{ __('Switch off the map') }}</button>
        </div>
    @endif
</section>
