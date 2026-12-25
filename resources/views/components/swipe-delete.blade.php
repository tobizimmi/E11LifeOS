@props(['call' => null, 'tag' => 'div', 'inner' => 'bg-white dark:bg-gray-800'])

{{--
    A list row that can be swiped to the left to delete it (touch; the mouse keeps its button).
    `call` is the Livewire action, null for rows that must not go this way: those with files, which
    ask first (App\Support\UndoDelete::question). `inner` needs the background that covers the red
    layer, and the padding. The row stays as wide as before.
--}}
<{{ $tag }} {{ $attributes->class('relative') }} x-data="e11Swipe({ onLeft: {{ $call ? '() => $wire.'.$call : 'null' }}, leaveOnLeft: true })" x-bind:class="(swiping || leaving) && 'overflow-hidden'">
    <div class="absolute inset-0 flex items-center justify-end rounded-[inherit] bg-red-600 px-4 text-sm text-white" x-show="dx < 0" x-cloak aria-hidden="true">{{ __('Delete') }}</div>
    <div x-ref="content" style="touch-action: pan-y" x-on:pointerdown="start($event)" x-on:pointermove="move($event)" x-on:pointerup="end()" x-on:pointercancel="end()" x-bind:class="leaving && 'opacity-40'" class="relative rounded-[inherit] {{ $inner }}">
        {{ $slot }}
    </div>
</{{ $tag }}>
