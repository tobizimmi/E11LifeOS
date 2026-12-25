@props(['module'])

{{-- Head of every tool of "Focus & future": back to the way it belongs to, and on to the next open step. --}}
@php
    $part = \App\Support\Life\FocusWay::partOf($module);
    $user = auth()->user();
    $next = $user ? (new \App\Support\Life\FocusWay($user, $user->currentHousehold()?->id))->next($part, $module) : null;
@endphp

@if (isset(\App\Support\Navigation::modules($user)['focus_hub']))
    <nav {{ $attributes->class('flex items-center justify-between gap-4 text-sm') }} aria-label="{{ __('Focus overview') }}">
        <a href="{{ route('focus-hub.index', $part === 'day' ? [] : ['way' => $part]) }}" wire:navigate class="shrink-0 py-1 text-gray-600 hover:text-gray-900 hover:underline dark:text-gray-400 dark:hover:text-gray-100">← {{ \App\Support\Life\FocusWay::parts()[$part]['label'] }}</a>
        @if ($next)
            <a href="{{ $next['url'] }}" wire:navigate class="min-w-0 truncate py-1 font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Next: :step', ['step' => $next['title']]) }} →</a>
        @endif
    </nav>
@endif
