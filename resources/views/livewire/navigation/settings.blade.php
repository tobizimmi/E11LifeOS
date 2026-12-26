<?php

use App\Livewire\Actions\Logout;
use App\Models\SupportTicket;
use App\Support\AppVersion;
use App\Support\Navigation;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * All areas of the app at a glance (behind "All areas" of the tab bar and the sidebar) and, in edit
 * mode, the member's menu: favourites, hidden modules and the two free places of the phone's tab
 * bar. Hidden modules stay reachable here and through the search (Ctrl K).
 */
new #[Layout('layouts.app')] class extends Component
{
    #[Url(as: 'edit')]
    public bool $editing = false;

    public function applyPreset(string $preset): void
    {
        abort_unless(array_key_exists($preset, Navigation::presets()), 404);
        Navigation::applyPreset(Auth::user(), $preset);
        $this->dispatch('toast', message: __('Menu updated.'));
        $this->dispatch('navigation-changed');
    }

    public function togglePinned(string $key): void
    {
        $this->assertModule($key);
        Navigation::togglePinned(Auth::user(), $key);
        $this->dispatch('navigation-changed');
    }

    public function movePinned(string $key, int $position): void
    {
        $this->assertModule($key);
        Navigation::movePinned(Auth::user(), $key, $position);
        $this->dispatch('navigation-changed');
    }

    public function toggleHidden(string $key): void
    {
        $this->assertModule($key);
        abort_unless(Navigation::isHideable($key), 404);
        Navigation::toggleHidden(Auth::user(), $key);
        $this->dispatch('navigation-changed');
    }

    public function setTab(int $place, string $key): void
    {
        $this->assertModule($key);
        abort_unless(in_array($place, [0, 1], true) && Navigation::isHideable($key), 404);
        Navigation::setTab(Auth::user(), $place, $key);
        $this->dispatch('navigation-changed');
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }

    private function assertModule(string $key): void
    {
        abort_unless(array_key_exists($key, Navigation::modules(Auth::user())), 404);
    }

    public function with(): array
    {
        $user = Auth::user();
        $modules = Navigation::modules($user);
        $preferences = Navigation::preferences($user);
        $visible = array_diff_key($modules, array_flip($preferences['hidden']));

        // Pages, collections and spaces are no modules of the menu, but areas like the others.
        $content = [
            ['label' => __('Pages'), 'icon' => 'document-duplicate', 'href' => route('pages.index')],
            ['label' => __('Collections'), 'icon' => 'table-cells', 'href' => route('collections.index')],
            ['label' => __('Spaces'), 'icon' => 'folder', 'href' => route('spaces.index')],
        ];
        $tile = fn (array $module): array => ['label' => $module['label'], 'icon' => $module['icon'], 'href' => route($module['route'])];

        $sections = [];

        foreach (Navigation::groups() as $group => $title) {
            if ($group === 'start') {
                continue;
            }

            // The overview has its own place in both menus; the inbox belongs to everyday life here.
            $tiles = array_map($tile, array_filter($visible, fn (array $module) => $module['group'] === $group || ($group === 'everyday' && $module['route'] === 'inbox.index')));

            if ($group === 'notes') {
                $tiles = [...array_values($tiles), ...$content];
            }

            if ($tiles !== []) {
                $sections[$title] = array_values($tiles);
            }
        }

        return [
            'modules' => $modules,
            'groups' => Navigation::groups(),
            'preferences' => $preferences,
            'pinned' => array_values(array_filter($preferences['pinned'], fn (string $key) => isset($modules[$key]))),
            'presets' => Navigation::presets(),
            'tabs' => Navigation::tabs($user),
            'sections' => $sections,
            'hiddenTiles' => array_values(array_map($tile, array_intersect_key($modules, array_flip($preferences['hidden'])))),
            'supportUnread' => SupportTicket::where('user_id', $user->id)->where('requester_unread', true)->count(),
        ];
    }
}; ?>

@php($card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-5 dark:bg-gray-800')

<div>
    <x-slot name="header">
        <x-page-header :title="__('All areas')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8" x-data="{ filter: '', hit(label) { return ! this.filter.trim() || label.toLowerCase().includes(this.filter.trim().toLowerCase()) } }">
            <div class="flex items-center gap-2">
                @if ($editing)
                    <p class="min-w-0 flex-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Star what you use every day, switch off what you never need. Everything stays reachable through the search.') }}</p>
                @else
                    <label class="relative min-w-0 flex-1">
                        <span class="sr-only">{{ __('Find an area') }}</span>
                        <x-search-icon class="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-500 dark:text-gray-400" />
                        <x-text-input type="search" x-model="filter" class="block w-full rounded-xl ps-9" placeholder="{{ __('Find an area') }}" />
                    </label>
                @endif
                <x-secondary-button type="button" wire:click="$toggle('editing')" class="shrink-0" aria-pressed="{{ $editing ? 'true' : 'false' }}">
                    @unless ($editing)<x-icon name="adjustments-horizontal" class="h-5 w-5" />@endunless
                    {{ $editing ? __('Finish editing') : __('Customize') }}
                </x-secondary-button>
            </div>

            @if (! $editing)
                @if ($pinned !== [])
                    <x-area-tiles :title="__('Favourites')" :tiles="array_map(fn ($key) => ['label' => $modules[$key]['label'], 'icon' => $modules[$key]['icon'], 'href' => route($modules[$key]['route'])], $pinned)" highlight />
                @endif
                @foreach ($sections as $title => $tiles)
                    <x-area-tiles :title="$title" :tiles="$tiles" wire:key="areas-{{ md5($title) }}" />
                @endforeach
                @if ($hiddenTiles !== [])
                    <details class="group" x-bind:open="filter.trim() !== ''">
                        <summary class="flex min-h-10 cursor-pointer items-center gap-1.5 text-sm font-medium text-gray-500 dark:text-gray-400"><x-icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" stroke-width="2" /> {{ __('Hidden from the menu') }} ({{ count($hiddenTiles) }})</summary>
                        <x-area-tiles :tiles="$hiddenTiles" class="mt-2" />
                    </details>
                @endif

                {{-- Phones have no sidebar: account, help and sign-out live here. --}}
                <section class="{{ $card }} lg:hidden" x-show="! filter.trim()">
                    <h3 class="mb-1 truncate px-2 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ auth()->user()->name }}</h3>
                    <x-account-links :support-unread="$supportUnread" />
                    <button type="button" wire:click="logout" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60">
                        <x-icon name="arrow-right-start-on-rectangle" class="h-5 w-5 text-gray-500 dark:text-gray-400" /> {{ __('Log Out') }}
                    </button>
                    <p class="mt-2 px-2 text-xs text-gray-500 dark:text-gray-400">{{ AppVersion::label() }}</p>
                </section>
            @else
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Ready-made selections') }}</h3>
                    <div class="mt-3 grid grid-cols-2 gap-2 lg:grid-cols-4">
                        @foreach ($presets as $key => $preset)
                            <button type="button" wire:click="applyPreset('{{ $key }}')" wire:key="preset-{{ $key }}" class="rounded-xl p-3 text-start ring-1 ring-gray-200 hover:bg-indigo-50/60 hover:ring-indigo-400 dark:ring-gray-700 dark:hover:bg-indigo-900/20">
                                <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $preset['label'] }}</span>
                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $preset['description'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </section>

                <div class="grid items-start gap-5 lg:grid-cols-2">
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Bar at the bottom of the phone') }}</h3>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Start, Create and All areas are always there – you choose the two places in between.') }}</p>
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            @foreach ($tabs as $place => $tabKey)
                                <label class="text-xs font-medium text-gray-600 dark:text-gray-300" wire:key="tab-{{ $place }}-{{ $tabKey }}">{{ $place === 0 ? __('Left of Create') : __('Right of Create') }}
                                    <select wire:change="setTab({{ $place }}, $event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                        @foreach ($modules as $key => $module)
                                            @continue($key === 'dashboard')
                                            <option value="{{ $key }}" @selected($key === $tabKey)>{{ $module['label'] }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endforeach
                        </div>
                    </section>

                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Favourites') }}</h3>
                        @if ($pinned === [])
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Tap the star next to an area below – it then appears at the top of the menu.') }}</p>
                        @else
                            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700" x-sort="$wire.movePinned($item, $position)">
                                @foreach ($pinned as $key)
                                    <li wire:key="pinned-{{ $key }}" x-sort:item="'{{ $key }}'" class="flex items-center gap-3 py-1.5">
                                        <span x-sort:handle class="cursor-grab touch-none px-1 text-gray-500 dark:text-gray-400" title="{{ __('Drag to move') }}" aria-hidden="true">⠿</span>
                                        <x-icon :name="$modules[$key]['icon']" class="h-5 w-5 text-gray-500 dark:text-gray-400" />
                                        <span class="flex-1 text-sm text-gray-900 dark:text-gray-100">{{ $modules[$key]['label'] }}</span>
                                        <button type="button" wire:click="togglePinned('{{ $key }}')" class="rounded-full p-1.5 text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Remove from favourites') }}: {{ $modules[$key]['label'] }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                </div>

                <div class="gap-5 space-y-5 lg:columns-2 lg:space-y-0">
                    @foreach ($groups as $group => $title)
                        @php($groupModules = collect($modules)->where('group', $group))
                        @continue($groupModules->isEmpty())
                        <section class="{{ $card }} break-inside-avoid lg:mb-5" wire:key="group-{{ $group }}">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $title }}</h3>
                            <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($groupModules as $key => $module)
                                    @php($hidden = in_array($key, $preferences['hidden'], true))
                                    @php($isPinned = in_array($key, $preferences['pinned'], true))
                                    <li class="flex min-h-12 items-center gap-3 py-1.5" wire:key="module-{{ $key }}">
                                        <x-icon :name="$module['icon']" @class(['h-5 w-5', 'text-gray-300 dark:text-gray-600' => $hidden, 'text-gray-500 dark:text-gray-400' => ! $hidden]) />
                                        <span @class(['flex-1 text-sm', 'text-gray-500 dark:text-gray-400' => $hidden, 'text-gray-900 dark:text-gray-100' => ! $hidden])>{{ $module['label'] }}</span>
                                        @if (! $hidden && Navigation::isHideable($key))
                                            <button type="button" wire:click="togglePinned('{{ $key }}')" aria-pressed="{{ $isPinned ? 'true' : 'false' }}" aria-label="{{ __('Favourite') }}: {{ $module['label'] }}" @class(['rounded-full p-1.5 hover:bg-gray-100 dark:hover:bg-gray-700', 'text-amber-500' => $isPinned, 'text-gray-300 dark:text-gray-600' => ! $isPinned])>
                                                <x-icon name="star" @class(['h-5 w-5', 'fill-current' => $isPinned]) />
                                            </button>
                                        @endif
                                        @if (Navigation::isHideable($key))
                                            <button type="button" role="switch" aria-checked="{{ $hidden ? 'false' : 'true' }}" aria-label="{{ __('Show :module in the menu', ['module' => $module['label']]) }}" wire:click="toggleHidden('{{ $key }}')"
                                                @class(['relative inline-flex h-6 w-11 shrink-0 rounded-full transition', 'bg-emerald-500' => ! $hidden, 'bg-gray-300 dark:bg-gray-600' => $hidden])>
                                                <span @class(['absolute top-0.5 size-5 rounded-full bg-white shadow transition-all', 'start-[1.375rem]' => ! $hidden, 'start-0.5' => $hidden])></span>
                                            </button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>
