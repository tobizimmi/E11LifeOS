@props(['title', 'subtitle' => null, 'action' => null, 'actionHref' => null, 'icon' => 'plus', 'back' => null])

{{--
    Head of a page, the same everywhere: title on the left, the ONE main action on the right (a round
    "+" on phones, with text from sm on), further actions in the slot before it, a menu in the slot "after".
    The header is rendered outside of the page component: without $actionHref the button sends
    `page-primary`, and the page listens with x-on:page-primary.window="$wire.…".
    Detail pages pass :back="[url, label]".
--}}
<div class="flex min-h-10 items-center gap-2 sm:gap-3">
    <div class="min-w-0 flex-1">
        @if ($back)<a href="{{ $back[0] }}" wire:navigate class="inline-block py-1 text-sm text-gray-500 hover:underline dark:text-gray-400">← {{ $back[1] }}</a>@endif
        <h2 class="text-xl leading-tight font-semibold text-gray-800 dark:text-gray-200">{{ $title }}</h2>
        @if ($subtitle)
            <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ $subtitle }}</p>
        @endif
    </div>
    {{ $slot }}
    @if ($action)
        @php($classes = 'inline-flex h-10 w-10 shrink-0 items-center justify-center gap-1.5 rounded-full bg-indigo-600 text-sm font-semibold text-white shadow-xs transition hover:bg-indigo-500 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 sm:w-auto sm:rounded-lg sm:px-4 dark:bg-indigo-500 dark:hover:bg-indigo-400 dark:focus-visible:ring-offset-gray-900')
        @if ($actionHref)
            <a href="{{ $actionHref }}" wire:navigate class="{{ $classes }}" aria-label="{{ $action }}"><x-icon :name="$icon" class="h-5 w-5" stroke-width="2" /><span class="hidden sm:inline">{{ $action }}</span></a>
        @else
            <button type="button" x-data x-on:click="$dispatch('page-primary')" class="{{ $classes }}" aria-label="{{ $action }}"><x-icon :name="$icon" class="h-5 w-5" stroke-width="2" /><span class="hidden sm:inline">{{ $action }}</span></button>
        @endif
    @endif
    {{ $after ?? '' }}
</div>
