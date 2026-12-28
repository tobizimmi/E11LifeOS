{{-- Entries by their pictures (EntryCovers). --}}
<div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
    @forelse ($entries as $entry)
        @php
            $line = $visibleProperties->reject(fn ($property) => in_array($property->type, [\App\Models\CollectionProperty::TYPE_IMAGE, \App\Models\CollectionProperty::TYPE_FILE], true))
                ->map(fn ($property) => \App\Support\PropertyDisplay::format($property, $entry, $memberNames, $relationNodes))
                ->map(fn ($display) => $display === null ? '' : (trim($display['text']) ?: implode(', ', array_column($display['options'], 'name'))))->filter()->take(2)->implode(' · ');
        @endphp
        <button type="button" wire:key="gallery-{{ $entry->id }}" wire:click="openEntry({{ $entry->id }})" class="flex flex-col overflow-hidden rounded-2xl bg-white text-start shadow-xs ring-1 ring-gray-200 transition hover:shadow-md hover:ring-indigo-300 dark:bg-gray-800 dark:ring-gray-700">
            @if (isset($covers[$entry->id]))
                <img src="{{ $covers[$entry->id]->url() }}" alt="" loading="lazy" decoding="async" class="aspect-[4/3] w-full bg-gray-100 object-cover dark:bg-gray-700">
            @else
                <span class="flex aspect-[4/3] w-full items-center justify-center bg-gray-100 text-3xl dark:bg-gray-700" aria-hidden="true">{{ $entry->icon ?: $collection->displayIcon() }}</span>
            @endif
            <span class="block w-full min-w-0 {{ isset($entryColors[$entry->id]) ? 'e11-tint-'.$entryColors[$entry->id] : '' }} p-3">
                <span @class(['line-clamp-2 text-sm font-semibold', 'text-gray-500 line-through dark:text-gray-400' => $collection->isTasks() && $entry->done, 'text-gray-900 dark:text-gray-100' => ! ($collection->isTasks() && $entry->done)])>{{ $entry->title }}</span>
                @if ($line !== '')<span class="mt-0.5 block truncate text-xs text-gray-500 dark:text-gray-400">{{ $line }}</span>@endif
            </span>
        </button>
    @empty
        <div class="col-span-full rounded-2xl border-2 border-dashed border-gray-200 p-10 text-center dark:border-gray-700">
            <p class="text-gray-500 dark:text-gray-400">{{ $search !== '' ? __('No entries match your filter.') : __('No entries yet.') }}</p>
            <x-primary-button type="button" wire:click="newEntry" class="mt-3">＋ {{ __('New entry') }}</x-primary-button>
        </div>
    @endforelse
</div>
