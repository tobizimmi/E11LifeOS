@props(['views', 'active', 'label'])

{{-- Different views of the same content: one button with a menu on phones, side by side from sm on (icon and text from lg on). $views: [key => [icon, label, href]]. --}}
<div class="relative shrink-0 sm:hidden" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="flex h-10 items-center gap-1 rounded-xl bg-gray-100 px-2.5 text-gray-700 dark:bg-gray-800 dark:text-gray-200" aria-label="{{ $label }}: {{ $views[$active][1] }}"><x-icon :name="$views[$active][0]" class="size-5" /><x-icon name="chevron-down" class="size-4 text-gray-500 dark:text-gray-400" /></button>
    <div x-show="open" x-cloak x-transition.opacity.duration.150ms class="absolute end-0 top-full z-30 mt-1 w-52 rounded-2xl bg-white p-1.5 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
        @foreach ($views as $key => [$viewIcon, $viewLabel, $viewHref])
            <a href="{{ $viewHref }}" wire:navigate @if ($key === $active) aria-current="page" @endif class="flex min-h-11 items-center gap-3 rounded-xl px-3 text-sm text-gray-900 hover:bg-gray-100 dark:text-gray-100 dark:hover:bg-gray-700"><x-icon :name="$viewIcon" class="size-5 text-gray-500 dark:text-gray-400" /><span class="flex-1">{{ $viewLabel }}</span>@if ($key === $active)<x-icon name="check" class="size-5 text-indigo-600 dark:text-indigo-400" />@endif</a>
        @endforeach
    </div>
</div>
<div class="hidden shrink-0 rounded-xl bg-gray-100 p-0.5 text-sm sm:inline-flex dark:bg-gray-800" role="group" aria-label="{{ $label }}">
    @foreach ($views as $key => [$viewIcon, $viewLabel, $viewHref])
        <a href="{{ $viewHref }}" wire:navigate title="{{ $viewLabel }}" @if ($key === $active) aria-current="page" @endif
            @class(['flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-lg px-2 lg:px-3', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $key === $active, 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-100' => $key !== $active])>
            <x-icon :name="$viewIcon" class="h-5 w-5" /><span class="sr-only lg:not-sr-only">{{ $viewLabel }}</span>
        </a>
    @endforeach
</div>
