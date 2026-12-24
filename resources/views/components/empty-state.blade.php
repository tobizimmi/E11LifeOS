@props(['icon', 'title', 'text' => null])

{{-- Nothing here yet: icon, one sentence on what this is for, and the next step in the slot. --}}
<div {{ $attributes->class(['rounded-2xl bg-white px-6 py-10 text-center shadow-xs dark:bg-gray-800']) }}>
    <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300"><x-icon :name="$icon" class="h-6 w-6" /></span>
    <p class="mt-3 font-semibold text-gray-900 dark:text-gray-100">{{ $title }}</p>
    @if ($text)
        <p class="mx-auto mt-1 max-w-md text-sm text-gray-600 dark:text-gray-400">{{ $text }}</p>
    @endif
    @if ($slot->isNotEmpty())
        <div class="mt-4 flex flex-wrap justify-center gap-2">{{ $slot }}</div>
    @endif
</div>
