{{-- Entries below the open one, and the one it belongs to (variables from collections/show). --}}
@php $openParent = $openEntry->parent_id ? $parentChoices->firstWhere('id', $openEntry->parent_id) : null; @endphp
<section class="space-y-2" x-data="{ choosing: false, title: '' }">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Entries below') }}@if ($openChildren->isNotEmpty()) · {{ $openChildren->count() }}@endif</h3>
        <button type="button" x-on:click="choosing = ! choosing" class="text-sm text-gray-500 hover:text-indigo-600 dark:text-gray-400">{{ $openParent ? __('Belongs to: :title', ['title' => \Illuminate\Support\Str::limit($openParent->title, 40)]) : __('Put below another entry') }}</button>
    </div>
    <div x-show="choosing" x-cloak class="flex items-center gap-2">
        <select wire:change="setEntryParent({{ $openEntry->id }}, $event.target.value)" x-on:change="choosing = false" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" aria-label="{{ __('Belongs to') }}">
            <option value="">{{ __('— Stands on its own —') }}</option>
            @foreach ($parentChoices as $choice)
                @continue($choice->parent_id === $openEntry->id)
                <option value="{{ $choice->id }}" @selected($choice->id === $openEntry->parent_id)>{{ $choice->title }}</option>
            @endforeach
        </select>
        @if ($openParent)
            <x-secondary-button type="button" wire:click="openEntry({{ $openParent->id }})">{{ __('Open the entry') }}</x-secondary-button>
        @endif
    </div>
    @if ($openChildren->isNotEmpty())
        <ul class="divide-y divide-gray-100 rounded-xl ring-1 ring-gray-200 dark:divide-gray-700 dark:ring-gray-700">
            @foreach ($openChildren as $child)
                <li wire:key="child-{{ $child->id }}">
                    <button type="button" wire:click="openEntry({{ $child->id }})" class="flex w-full items-center gap-2 px-3 py-2.5 text-start text-sm text-gray-800 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span @class(['min-w-0 flex-1 truncate', 'text-gray-500 line-through' => $collection->isTasks() && $child->done])>{{ $child->title }}</span>
                        <x-icon name="chevron-right" class="h-4 w-4 text-gray-400" />
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
    <form x-on:submit.prevent="if (title.trim()) { $wire.addChild({{ $openEntry->id }}, title); title = '' }">
        <input x-model="title" type="text" maxlength="255" placeholder="＋ {{ __('Add an entry below') }}" aria-label="{{ __('Add an entry below') }}" class="block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
    </form>
</section>
