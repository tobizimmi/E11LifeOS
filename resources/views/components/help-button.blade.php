@props(['class' => ''])

{{-- The "?" of a page: opens the guide's card for the open area (livewire/guide/panel knows which one). --}}
<button type="button" x-data x-on:click="$dispatch('open-guide')" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-indigo-600 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-indigo-300 {{ $class }}" aria-label="{{ __('Help for this area') }}" title="{{ __('Help for this area') }}"><x-icon name="question-mark-circle" class="h-6 w-6" /></button>
