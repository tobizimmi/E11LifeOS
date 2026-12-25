@props(['area'])

{{-- How much this area shows; opened by its button or by "more sections" (open-view-level). --}}
@php($current = \App\Support\ViewLevel::of(auth()->user(), $area))
<div x-data="{ open: false }" x-on:open-view-level.window="open = true; $nextTick(() => $refs.button.scrollIntoView({ block: 'nearest' }))" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false" {{ $attributes->class('relative shrink-0') }}>
    <button type="button" x-ref="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="flex size-10 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-indigo-600 focus:outline-hidden focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-indigo-300" aria-label="{{ __('How much to show') }}" title="{{ __('How much to show') }}"><x-icon name="adjustments-horizontal" class="size-6" /></button>
    <form method="POST" action="{{ route('view-level') }}" x-show="open" x-cloak x-transition.opacity.duration.150ms class="absolute end-0 top-full z-30 mt-1 w-64 rounded-2xl bg-white p-2 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
        @csrf
        <input type="hidden" name="area" value="{{ $area }}">
        @foreach (\App\Support\ViewLevel::levels() as $key => $level)
            <button name="level" value="{{ $key }}" @if ($key === $current) aria-current="true" @endif class="flex min-h-12 w-full items-center gap-3 rounded-xl px-3 py-2 text-start hover:bg-gray-100 dark:hover:bg-gray-700">
                <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $level['label'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $level['text'] }}</span></span>
                @if ($key === $current)<x-icon name="check" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />@endif
            </button>
        @endforeach
        <a href="{{ \App\Support\ModuleSettings::url($area) }}" wire:navigate class="mt-1 flex min-h-11 items-center gap-3 border-t border-gray-100 px-3 text-sm text-indigo-600 dark:border-gray-700 dark:text-indigo-400">{{ __('All settings of this area') }}</a>
    </form>
</div>
