@props(['title', 'hint' => null, 'open' => false, 'level' => null])

{{--
    A part of a detail page that opens on tap; the hint says in a few words what is in it. $level
    ("normal", "all") leaves it out below that view level (App\Support\ViewLevel). wire:ignore.self
    keeps it open when Livewire updates the page.
--}}
<details {{ $attributes->class('group rounded-2xl bg-white shadow-xs dark:bg-gray-800') }} @if ($open) open @endif @if ($level) data-level="{{ $level }}" @endif wire:ignore.self>
    <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-2xl px-5 py-3 focus-visible:outline-2 focus-visible:outline-indigo-500 [&::-webkit-details-marker]:hidden">
        <h3 class="max-w-[70%] shrink-0 font-semibold text-gray-900 dark:text-gray-100">{{ $title }}</h3>
        <span class="min-w-0 flex-1 truncate text-end text-sm text-gray-500 dark:text-gray-400">{{ $hint }}</span>
        <x-icon name="chevron-down" class="size-5 shrink-0 text-gray-500 dark:text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
    </summary>
    <div class="px-5 pb-5">{{ $slot }}</div>
</details>
