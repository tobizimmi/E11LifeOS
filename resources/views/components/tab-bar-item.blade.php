@props(['href', 'icon', 'label', 'active' => false, 'badge' => 0])

{{-- One place of the phone's tab bar. --}}
<li class="min-w-0">
    <a href="{{ $href }}" wire:navigate @if ($active) aria-current="page" @endif
        @class(['flex flex-col items-center gap-0.5 px-0.5 py-2', 'font-medium text-indigo-600 dark:text-indigo-400' => $active, 'text-gray-600 dark:text-gray-400' => ! $active])>
        <span class="relative">
            <x-icon :name="$icon" class="h-6 w-6" />
            @if ($badge > 0)
                <span class="absolute -end-2.5 -top-1 min-w-4 rounded-full bg-rose-500 px-1 text-center text-[0.625rem] font-semibold leading-4 text-white">{{ $badge > 99 ? '99+' : $badge }}</span>
            @endif
        </span>
        <span class="max-w-full truncate">{{ $label }}</span>
    </a>
</li>
