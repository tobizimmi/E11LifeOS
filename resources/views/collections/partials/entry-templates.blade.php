{{-- What a new entry can start from, next to "New entry", and what comes again by itself (variables from collections/show). --}}
<div class="relative" x-data="{ open: false, set: '' }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
    <x-secondary-button type="button" x-on:click="open = ! open" ::aria-expanded="open" title="{{ __('From a template') }}" aria-label="{{ __('From a template') }}">📋 <x-icon name="chevron-down" class="h-4 w-4" /></x-secondary-button>
    <div x-show="open" x-cloak class="absolute start-0 z-30 mt-1 w-72 rounded-lg bg-white p-1.5 shadow-lg ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
        <p class="px-2 pb-1 pt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('New from template') }}</p>
        <button type="button" x-on:click="open = false" wire:click="newEntry(null, null, true)" class="block w-full rounded-md px-2 py-2 text-start text-sm text-gray-800 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-gray-700">{{ __('Empty entry') }}</button>
        @foreach ($entryTemplates as $entryTemplate)
            <div wire:key="entry-template-{{ $entryTemplate['id'] }}-{{ $entryTemplate['repeat'] }}-{{ $entryTemplate['next'] }}-{{ (int) $entryTemplate['standard'] }}">
                <div class="flex items-center">
                    <button type="button" x-on:click="open = false" wire:click="newFromTemplate('{{ $entryTemplate['id'] }}')" class="min-w-0 flex-1 rounded-md px-2 py-2 text-start text-sm text-gray-800 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span class="block truncate">{{ $entryTemplate['name'] }}</span>
                        @if ($entryTemplate['standard'] || $entryTemplate['repeat'] !== '')
                            <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ collect([$entryTemplate['standard'] ? __('Usual start') : null, $entryTemplate['repeat'] !== '' ? \App\Support\Collections\EntryRepeats::choices()[$entryTemplate['repeat']].', '.__('again on :date', ['date' => \Illuminate\Support\Carbon::parse($entryTemplate['next'])->translatedFormat('j. M')]) : null])->filter()->implode(' · ') }}</span>
                        @endif
                    </button>
                    <button type="button" x-on:click="set = set === '{{ $entryTemplate['id'] }}' ? '' : '{{ $entryTemplate['id'] }}'" x-bind:aria-expanded="set === '{{ $entryTemplate['id'] }}'" class="p-2 text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200" aria-label="{{ __('Settings') }}: {{ $entryTemplate['name'] }}"><x-icon name="ellipsis-horizontal" class="h-5 w-5" /></button>
                </div>
                <div x-show="set === '{{ $entryTemplate['id'] }}'" x-cloak class="space-y-2 rounded-md bg-gray-50 p-2 text-sm dark:bg-gray-900/40">
                    <label class="flex min-h-9 items-center gap-2 text-gray-700 dark:text-gray-200"><input type="checkbox" @checked($entryTemplate['standard']) wire:click="toggleStandardTemplate('{{ $entryTemplate['id'] }}')" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600"> {{ __('New entries begin with it') }}</label>
                    @unless ($collection->isTasks())
                        <div x-data="{ rule: @js($entryTemplate['repeat']), from: @js($entryTemplate['next'] ?: today()->addDay()->toDateString()) }" class="flex flex-wrap items-center gap-2">
                            <select x-model="rule" x-on:change="$wire.repeatTemplate('{{ $entryTemplate['id'] }}', rule, from)" aria-label="{{ __('Repeat') }}" class="w-full rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                @foreach (\App\Support\Collections\EntryRepeats::choices() as $rule => $ruleName)<option value="{{ $rule }}">{{ $ruleName }}</option>@endforeach
                            </select>
                            <input type="date" x-show="rule !== ''" x-model="from" min="{{ today()->addDay()->toDateString() }}" x-on:change="$wire.repeatTemplate('{{ $entryTemplate['id'] }}', rule, from)" aria-label="{{ __('Next time') }}" class="w-full rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        </div>
                    @endunless
                    <button type="button" wire:click="deleteEntryTemplate('{{ $entryTemplate['id'] }}')" wire:confirm="{{ __('Delete this template? Entries made from it stay.') }}" class="min-h-9 text-red-600 hover:underline dark:text-red-400">{{ __('Delete template') }}</button>
                </div>
            </div>
        @endforeach
    </div>
</div>
