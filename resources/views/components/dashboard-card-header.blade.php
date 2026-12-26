@props(['title', 'href' => null, 'count' => null])

{{-- Head of a dashboard card: the whole line opens the area. --}}
<div class="-mt-1.5">
    @if ($href)
        <a href="{{ $href }}" wire:navigate class="group/head flex min-h-9 items-center justify-between gap-3">
    @else
        <div class="flex min-h-9 items-center">
    @endif
        <h3 class="font-semibold text-gray-900 group-hover/head:text-indigo-700 dark:text-gray-100 dark:group-hover/head:text-indigo-300">
            {{ $title }}
            @if ($count !== null)
                <span class="ms-1 text-sm font-normal text-gray-500 dark:text-gray-400">{{ $count }}</span>
            @endif
        </h3>
    @if ($href)
            <x-icon name="chevron-right" class="h-5 w-5 text-gray-500 dark:text-gray-400 group-hover/head:text-indigo-600" stroke-width="2" />
        </a>
    @else
        </div>
    @endif
</div>
