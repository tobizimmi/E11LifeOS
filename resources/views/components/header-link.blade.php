@props(['icon', 'label', 'event' => null])

{{--
    A further action or page in the page head: icon only on phones, icon with text from md on.
    With $event it is a button that sends this window event to the page component.
--}}
@php($classes = 'inline-flex h-10 w-10 shrink-0 items-center justify-center gap-1.5 rounded-full bg-white text-sm font-medium text-gray-700 shadow-xs ring-1 ring-gray-200 hover:bg-gray-50 md:w-auto md:rounded-lg md:px-3 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700')
@if ($event)
    <button type="button" x-data x-on:click="$dispatch(@js($event))" {{ $attributes->class($classes) }} aria-label="{{ $label }}" title="{{ $label }}"><x-icon :name="$icon" class="h-5 w-5" /><span class="hidden md:inline">{{ $label }}</span></button>
@else
    <a {{ $attributes->class($classes) }} wire:navigate aria-label="{{ $label }}" title="{{ $label }}"><x-icon :name="$icon" class="h-5 w-5" /><span class="hidden md:inline">{{ $label }}</span></a>
@endif
