<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Birkenbihl;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Learning area with short impulses in the spirit of Vera F. Birkenbihl's publicly known methods
 * ("gehirn-gerechtes Lernen"). Personal: each member marks impulses as read or kept. Today's impulse
 * is highlighted and also shown on the dashboard.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    public bool $onlyKept = false;

    protected function requiresHousehold(): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    private function listOf(string $kind): array
    {
        $data = $this->currentUser()->focus_data ?? [];

        return array_values(array_filter((array) ($data[$kind] ?? []), 'is_string'));
    }

    private function toggle(string $kind, string $key): void
    {
        if (Birkenbihl::method($key) === null) {
            return;
        }

        $user = $this->currentUser();
        $data = $user->focus_data ?? [];
        $current = array_values(array_filter((array) ($data[$kind] ?? []), 'is_string'));
        $data[$kind] = in_array($key, $current, true)
            ? array_values(array_diff($current, [$key]))
            : [...$current, $key];

        $user->forceFill(['focus_data' => $data])->save();
    }

    public function toggleRead(string $key): void
    {
        $this->toggle('read', $key);
    }

    public function toggleKept(string $key): void
    {
        $this->toggle('kept', $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $kept = $this->listOf('kept');
        $methods = collect(Birkenbihl::methods());

        return [
            'methods' => ($this->onlyKept ? $methods->filter(fn (array $method) => in_array($method['key'], $kept, true)) : $methods)->values(),
            'today' => Birkenbihl::impulseFor(now()),
            'read' => $this->listOf('read'),
            'kept' => $kept,
            'keptCount' => count($kept),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">💡 {{ __('Impulses (Birkenbihl)') }}</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 p-4 sm:p-6">
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Short impulses for learning and getting better, in the spirit of Vera F. Birkenbihl\'s publicly known methods (summaries, not quotes).') }}</p>

        {{-- Today's impulse --}}
        <section class="rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 p-5 text-white shadow-xs">
            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-100">{{ __('Today\'s impulse') }}</p>
            <h3 class="mt-1 text-lg font-semibold">{{ $today['icon'] }} {{ $today['title'] }}</h3>
            <p class="mt-1 text-sm text-indigo-50">{{ $today['tip'] }}</p>
        </section>

        <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-400">{{ __('All impulses') }}</h3>
            @if ($keptCount > 0 || $onlyKept)
                <button type="button" wire:click="$toggle('onlyKept')" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ $onlyKept ? __('Show all') : __('Only kept (:count)', ['count' => $keptCount]) }}</button>
            @endif
        </div>

        <div class="space-y-2">
            @forelse ($methods as $method)
                @php($diagram = \App\Support\Birkenbihl::diagram($method['key']))
                <div class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="m-{{ $method['key'] }}" x-data="{ open: false }">
                    <div class="flex items-start gap-3">
                        <span class="text-2xl" aria-hidden="true">{{ $method['icon'] }}</span>
                        <div class="min-w-0 flex-1">
                            <h4 @class(['font-medium text-gray-900 dark:text-gray-100', 'line-through opacity-60' => in_array($method['key'], $read, true)])>{{ $method['title'] }}</h4>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $method['summary'] }}</p>
                            <p class="mt-1.5 text-sm font-medium text-indigo-700 dark:text-indigo-300">💡 {{ $method['tip'] }}</p>
                        </div>
                    </div>

                    {{-- Deep-dive: longer explanation, exercise and a diagram --}}
                    <div x-show="open" x-collapse x-cloak class="mt-3 space-y-3 border-t border-gray-100 pt-3 dark:border-gray-700">
                        <p class="text-sm leading-relaxed text-gray-700 dark:text-gray-200">{{ $method['detail'] }}</p>
                        <div class="rounded-xl bg-indigo-50 p-3 dark:bg-indigo-900/30">
                            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-500 dark:text-indigo-300">{{ __('Try it') }}</p>
                            <p class="mt-1 text-sm text-indigo-900 dark:text-indigo-100">{{ $method['practice'] }}</p>
                        </div>
                        @if ($diagram)
                            <div class="rounded-xl border border-gray-100 bg-gray-50/60 p-3 text-indigo-600 dark:border-gray-700 dark:bg-gray-900/40 dark:text-indigo-300">
                                {!! $diagram !!}
                            </div>
                        @endif
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                        <button type="button" @click="open = ! open" class="flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-indigo-900/30">
                            <span x-text="open ? '{{ __('Show less') }}' : '{{ __('Learn more') }}'"></span>
                            <span x-show="! open" aria-hidden="true">↓</span>
                            <span x-show="open" aria-hidden="true">↑</span>
                        </button>
                        <button type="button" wire:click="toggleKept('{{ $method['key'] }}')" @class(['rounded-lg px-3 py-1.5 text-sm', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' => in_array($method['key'], $kept, true), 'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700' => ! in_array($method['key'], $kept, true)])>{{ in_array($method['key'], $kept, true) ? '★ '.__('Kept') : '☆ '.__('Keep') }}</button>
                        <button type="button" wire:click="toggleRead('{{ $method['key'] }}')" @class(['rounded-lg px-3 py-1.5 text-sm', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' => in_array($method['key'], $read, true), 'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700' => ! in_array($method['key'], $read, true)])>{{ in_array($method['key'], $read, true) ? '✓ '.__('Read') : __('Mark as read') }}</button>
                    </div>
                </div>
            @empty
                <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('Nothing kept yet – tap "Keep" on an impulse to collect your favourites here.') }}</p>
            @endforelse
        </div>

        <p class="text-xs text-gray-400 dark:text-gray-500">{{ __('Based on the approaches of Vera F. Birkenbihl. Original summaries for learning purposes.') }}</p>
    </div>
</div>
