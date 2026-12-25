@props(['label' => null])

{{--
    "More": everything that is not the main action, one tap away. Entries are x-more-item. The panel
    (16rem) ends where the button ends, but never leaves the screen on the left.
--}}
<div {{ $attributes->class('relative') }} x-data="{ open: false, left: 0 }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
    <button type="button" x-on:click="const box = $root.getBoundingClientRect(), width = 16 * parseFloat(getComputedStyle(document.documentElement).fontSize); left = Math.max(16, box.right - width) - box.left; open = ! open" x-bind:aria-expanded="open" class="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700">{{ $label ?? __('More') }}</button>
    <div x-show="open" x-cloak x-bind:style="{ left: left + 'px' }" x-transition.opacity.duration.150ms x-on:click="open = false" class="absolute top-full z-20 mt-1 w-64 rounded-2xl bg-white p-1.5 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">{{ $slot }}</div>
</div>
