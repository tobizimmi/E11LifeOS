@props(['views', 'active', 'label'])

{{-- Different views of the same content, side by side: icons on phones, icon and text from lg on. $views: [key => [icon, label, href]]. --}}
<div class="inline-flex shrink-0 rounded-xl bg-gray-100 p-0.5 text-sm dark:bg-gray-800" role="group" aria-label="{{ $label }}">
    @foreach ($views as $key => [$viewIcon, $viewLabel, $viewHref])
        <a href="{{ $viewHref }}" wire:navigate title="{{ $viewLabel }}" @if ($key === $active) aria-current="page" @endif
            @class(['flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-lg px-2 lg:px-3', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $key === $active, 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-100' => $key !== $active])>
            <x-icon :name="$viewIcon" class="h-5 w-5" /><span class="sr-only lg:not-sr-only">{{ $viewLabel }}</span>
        </a>
    @endforeach
</div>
