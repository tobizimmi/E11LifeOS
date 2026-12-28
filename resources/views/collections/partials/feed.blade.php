{{-- Entries one below the other to read through: who and when, picture, fields and the text. --}}
<div class="mx-auto max-w-2xl space-y-4">
    @forelse ($feed as $entry)
        @php
            $rows = $visibleProperties->reject(fn ($property) => in_array($property->type, [\App\Models\CollectionProperty::TYPE_IMAGE, \App\Models\CollectionProperty::TYPE_FILE, \App\Models\CollectionProperty::TYPE_BUTTON], true))
                ->map(fn ($property) => ['name' => $property->name, 'display' => \App\Support\PropertyDisplay::format($property, $entry, $memberNames, $relationNodes)])
                ->filter(fn (array $row) => $row['display'] !== null && (trim($row['display']['text']) !== '' || $row['display']['options'] !== []));
            $isDone = $collection->isTasks() && $entry->done;
        @endphp
        <article wire:key="feed-{{ $entry->id }}" @class(['overflow-hidden rounded-2xl bg-white shadow-xs ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700', 'e11-tint-'.($entryColors[$entry->id] ?? '') => isset($entryColors[$entry->id])])>
            @if (isset($covers[$entry->id]))
                <button type="button" wire:click="openEntry({{ $entry->id }})" class="block w-full" aria-label="{{ __('Open') }}: {{ $entry->title }}"><img src="{{ $covers[$entry->id]->url() }}" alt="" loading="lazy" decoding="async" class="max-h-96 w-full bg-gray-100 object-cover dark:bg-gray-700"></button>
            @endif
            <div class="space-y-3 p-4 sm:p-5">
                <div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$entry->creator?->name, $entry->created_at?->translatedFormat('j. F Y')])) }}</p>
                    <button type="button" wire:click="openEntry({{ $entry->id }})" @class(['mt-0.5 text-start text-lg font-semibold break-words hover:underline', 'text-gray-500 line-through dark:text-gray-400' => $isDone, 'text-gray-900 dark:text-gray-100' => ! $isDone])>{{ $entry->icon ? $entry->icon.' ' : '' }}{{ $entry->title }}</button>
                </div>
                @if ($rows->isNotEmpty())
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-sm">
                        @foreach ($rows as $row)
                            <dt class="text-gray-500 dark:text-gray-400">{{ $row['name'] }}</dt>
                            <dd class="min-w-0 break-words text-gray-900 dark:text-gray-100">
                                @if ($row['display']['options'] !== [])
                                    <span class="flex flex-wrap gap-1">@foreach ($row['display']['options'] as $option)<x-option-badge :option="$option" />@endforeach</span>
                                @else
                                    {{ $row['display']['text'] }}
                                @endif
                            </dd>
                        @endforeach
                    </dl>
                @endif
                @if (trim($entry->body()) !== '')
                    @php $long = mb_strlen($entry->body()) > 1200; @endphp
                    <div @class(['note-content text-gray-800 dark:text-gray-200', 'max-h-80 overflow-hidden [mask-image:linear-gradient(#000_75%,transparent)]' => $long])>{!! \App\Support\NoteMarkdown::toHtml($entry, auth()->user(), nested: true) !!}</div>
                    @if ($long)<button type="button" wire:click="openEntry({{ $entry->id }})" class="text-sm font-medium text-indigo-600 dark:text-indigo-300">{{ __('Read on') }}</button>@endif
                @endif
            </div>
        </article>
    @empty
        <div class="rounded-2xl border-2 border-dashed border-gray-200 p-10 text-center dark:border-gray-700">
            <p class="text-gray-500 dark:text-gray-400">{{ $search !== '' ? __('No entries match your filter.') : __('No entries yet.') }}</p>
            <x-primary-button type="button" wire:click="newEntry" class="mt-3">＋ {{ __('New entry') }}</x-primary-button>
        </div>
    @endforelse
    @if ($entries->count() > $feed->count())
        <p class="text-center"><x-secondary-button type="button" wire:click="$set('feedLimit', {{ $feedLimit + 20 }})">{{ __('Show more') }} ({{ $entries->count() - $feed->count() }})</x-secondary-button></p>
    @endif
</div>
