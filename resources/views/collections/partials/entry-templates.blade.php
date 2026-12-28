{{-- What a new entry can start from, next to "New entry" (variables from collections/show). --}}
<div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
    <x-secondary-button type="button" x-on:click="open = ! open" ::aria-expanded="open" title="{{ __('From a template') }}" aria-label="{{ __('From a template') }}">📋 <x-icon name="chevron-down" class="h-4 w-4" /></x-secondary-button>
    <div x-show="open" x-cloak class="absolute start-0 z-30 mt-1 w-64 rounded-lg bg-white p-1.5 shadow-lg ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
        <p class="px-2 pb-1 pt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('New from template') }}</p>
        @foreach ($entryTemplates as $entryTemplate)
            <div wire:key="entry-template-{{ $entryTemplate['id'] }}" class="flex items-center">
                <button type="button" x-on:click="open = false" wire:click="newFromTemplate('{{ $entryTemplate['id'] }}')" class="min-w-0 flex-1 truncate rounded-md px-2 py-2 text-start text-sm text-gray-800 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-gray-700">{{ $entryTemplate['name'] }}</button>
                <button type="button" wire:click="deleteEntryTemplate('{{ $entryTemplate['id'] }}')" wire:confirm="{{ __('Delete this template? Entries made from it stay.') }}" class="p-2 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Delete') }}: {{ $entryTemplate['name'] }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
            </div>
        @endforeach
    </div>
</div>
