@props(['links', 'only' => null])

{{-- Further pages behind one button in the page head on phones, where x-header-link would push the title aside; from sm on they stand side by side. $links: [[href, icon, label, level or null]]. With only="phone" or only="wide" just one of the two, to put them in different places. --}}
@if ($only !== 'wide')
<div class="relative shrink-0 sm:hidden" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="flex size-10 items-center justify-center rounded-full bg-white text-gray-700 shadow-xs ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700" aria-label="{{ __('More') }}"><x-icon name="ellipsis-horizontal" class="size-5" /></button>
    <div x-show="open" x-cloak x-transition.opacity.duration.150ms class="absolute end-0 top-full z-30 mt-1 w-52 rounded-2xl bg-white p-1.5 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
        @foreach ($links as [$href, $linkIcon, $label, $level])
            <a href="{{ $href }}" wire:navigate @if ($level) data-level="{{ $level }}" @endif class="flex min-h-11 items-center gap-3 rounded-xl px-3 text-sm text-gray-900 hover:bg-gray-100 dark:text-gray-100 dark:hover:bg-gray-700"><x-icon :name="$linkIcon" class="size-5 text-gray-500 dark:text-gray-400" />{{ $label }}</a>
        @endforeach
    </div>
</div>
@endif
@if ($only !== 'phone')
@foreach ($links as [$href, $linkIcon, $label, $level])
    <x-header-link class="max-sm:hidden" :data-level="$level" :href="$href" :icon="$linkIcon" :label="$label" />
@endforeach
@endif
