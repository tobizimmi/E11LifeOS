<?php

use App\Support\ModuleSettings;
use App\Support\ViewLevel;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * One panel per area of the settings page; `tab` of the page (Alpine) says which one is open.
 */
new class extends Component
{
    public function setLevel(string $area, string $level): void
    {
        ViewLevel::set(Auth::user(), $level, $area);
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function with(): array
    {
        return ['modules' => ModuleSettings::for(Auth::user()), 'levels' => ViewLevel::levels()];
    }
}; ?>

<div>
    @php($card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-6 dark:bg-gray-800')
    @foreach ($modules as $module)
        <div x-show="tab === '{{ $module['key'] }}'" x-cloak data-tab="{{ $module['key'] }}" wire:key="module-{{ $module['key'] }}" class="space-y-4">
            <h2 class="flex items-center gap-2 px-1 text-xl font-semibold text-gray-900 dark:text-gray-100"><x-icon :name="$module['icon']" class="size-6 text-gray-500 dark:text-gray-400" />{{ $module['label'] }}</h2>

            @if ($module['form'])
                <section class="{{ $card }}"><livewire:dynamic-component :is="$module['form']" lazy :key="'form-'.$module['key']" /></section>
            @endif

            @if ($module['links'] !== [])
                <ul class="overflow-hidden rounded-2xl bg-white shadow-xs divide-y divide-gray-100 dark:divide-gray-700 dark:bg-gray-800">
                    @foreach ($module['links'] as $link)
                        <li>
                            {{-- Links to another part of this page only change the hash. --}}
                            <a href="{{ $link['url'] }}" @unless (str_contains($link['url'], '#')) wire:navigate @endunless class="flex min-h-14 items-center gap-3 px-4 py-2 hover:bg-gray-50 sm:px-6 dark:hover:bg-gray-700/50">
                                <x-icon :name="$link['icon']" class="size-5 shrink-0 text-gray-500 dark:text-gray-400" />
                                <span class="min-w-0 flex-1"><span class="block font-medium text-gray-900 dark:text-gray-100">{{ $link['label'] }}</span><span class="block text-sm text-gray-600 dark:text-gray-400">{{ $link['text'] }}@if ($link['shared']) · {{ __('for the whole household') }}@endif</span></span>
                                <x-icon name="chevron-right" class="size-4 shrink-0 text-gray-500 dark:text-gray-400" />
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($module['level'])
                <section class="{{ $card }}">
                    <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('How much to show') }}</h3>
                    <div class="mt-3 grid gap-2 sm:grid-cols-3" role="group" aria-label="{{ __('How much to show') }}">
                        @foreach ($levels as $key => $row)
                            <button type="button" wire:click="setLevel('{{ $module['key'] }}', '{{ $key }}')" aria-pressed="{{ $module['level'] === $key ? 'true' : 'false' }}" @class(['min-h-14 rounded-xl px-4 py-2 text-start ring-1', 'bg-indigo-50 ring-indigo-400 dark:bg-indigo-900/30 dark:ring-indigo-600' => $module['level'] === $key, 'ring-gray-200 hover:bg-gray-50 dark:ring-gray-700 dark:hover:bg-gray-700/50' => $module['level'] !== $key])><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block text-sm text-gray-600 dark:text-gray-400">{{ $row['text'] }}</span></button>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    @endforeach
</div>
