@props(['icon' => null, 'href' => null, 'danger' => false])

@php($classes = 'flex min-h-11 w-full items-center gap-3 rounded-xl px-3 py-2 text-start text-sm hover:bg-gray-100 dark:hover:bg-gray-700 '.($danger ? 'text-red-700 dark:text-red-300' : 'text-gray-800 dark:text-gray-200'))
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>@if ($icon)<x-icon :name="$icon" class="size-5 shrink-0 opacity-70" />@endif<span class="min-w-0 flex-1">{{ $slot }}</span></a>
@else
    <button type="button" {{ $attributes->class($classes) }}>@if ($icon)<x-icon :name="$icon" class="size-5 shrink-0 opacity-70" />@endif<span class="min-w-0 flex-1">{{ $slot }}</span></button>
@endif
