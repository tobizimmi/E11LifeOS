@props(['count' => 0])

{{-- Filters: always visible on large screens, on phones behind one button that shows how many are set. --}}
<div x-data="{ open: false }" {{ $attributes }}>
    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="inline-flex min-h-10 items-center gap-1.5 rounded-xl bg-white px-3 text-sm font-medium text-gray-700 shadow-xs lg:hidden dark:bg-gray-800 dark:text-gray-200">
        <x-icon name="funnel" class="h-4 w-4" /> {{ __('Filter') }}
        @if ($count > 0)<span class="rounded-full bg-indigo-600 px-1.5 text-xs text-white">{{ $count }}</span>@endif
    </button>
    <div x-bind:class="{ 'max-lg:hidden': ! open }" class="max-lg:mt-3 max-lg:hidden">{{ $slot }}</div>
</div>
