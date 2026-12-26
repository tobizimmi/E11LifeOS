<?php

use App\Enums\MailCategory;
use App\Livewire\Actions\Logout;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Models\SupportTicket;
use App\Support\AppVersion;
use App\Support\InAppNotifications;
use App\Support\Navigation;
use App\Support\PageMover;
use App\Support\PageTree;
use App\Support\TaskLists;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    use InteractsWithHousehold;

    /**
     * The page open in the main area, highlighted and expanded in the tree.
     */
    #[Locked]
    public ?int $currentPageId = null;

    #[Locked]
    public ?int $currentCollectionId = null;

    /**
     * Route of the open page, so the current entry stays marked when the menu refreshes itself.
     */
    #[Locked]
    public string $currentRoute = '';

    /**
     * @var array<string, string>
     */
    protected $listeners = ['item-captured' => '$refresh', 'notifications-read' => '$refresh', 'navigation-changed' => '$refresh'];

    protected function requiresHousehold(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->currentRoute = (string) request()->route()?->getName();
        $item = request()->route('item');

        if (request()->routeIs('pages.index') && is_numeric($item)) {
            $this->currentPageId = (int) $item;
        }

        $collection = request()->route('collection');

        if (request()->routeIs('collections.show') && is_numeric($collection)) {
            $this->currentCollectionId = (int) $collection;
        }

        Navigation::recordVisit(Auth::user(), request()->route()?->getName());
    }

    /**
     * Drag & drop in the page tree: new parent (null = top level) and index among its children.
     */
    public function movePage(int $pageId, ?int $parentId, int $index): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $pageId);

        if (! PageMover::move($page, $parentId, $index, Auth::user())) {
            $this->dispatch('toast', message: __('This page cannot be moved there.'));
        }
    }

    /**
     * Log the current user out of the application.
     */
    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect(route('login'), navigate: true);
    }

    /**
     * The modules of the menu with the member's pinned, hidden and often used ones.
     *
     * @return array<string, mixed>
     */
    private function navigation(?int $todayTaskCount = null, int $inboxCount = 0, int $shoppingCount = 0, ?int $tasksCollectionId = null): array
    {
        $user = Auth::user();
        $modules = Navigation::modules($user);
        $preferences = Navigation::preferences($user);

        $mailUnread = isset($modules['mail'])
            ? \App\Models\MailMessage::query()->forUser($user, (int) $this->householdId)->where('folder', 'INBOX')->where('is_read', false)->awake()
                // With groups only what waits for the member counts, not every newsletter.
                ->when($user->mail_groups !== false, fn ($query) => $query->inCategory(MailCategory::Personal))->count()
            : 0;

        return [
            'navModules' => $modules,
            'navHidden' => $preferences['hidden'],
            'navPinned' => array_values(array_filter($preferences['pinned'], fn (string $key) => isset($modules[$key]))),
            // Suggested only until the member has favourites, and only what is not in sight anyway.
            'navFrequent' => $preferences['pinned'] === []
                ? array_values(array_filter(Navigation::frequent($user, 8), fn (string $key) => ! in_array($modules[$key]['group'], ['start', 'everyday'], true)))
                : [],
            'navTabs' => Navigation::tabs($user),
            'supportUnread' => SupportTicket::where('user_id', $user->id)->where('requester_unread', true)->count(),
            'navBadges' => ['inbox' => $inboxCount, 'tasks' => $todayTaskCount, 'shopping' => $shoppingCount, 'mail' => $mailUnread],
            'navActive' => fn (string $key) => isset($modules[$key]) && (Str::is($modules[$key]['active'], $this->currentRoute) || ($key === 'tasks' && $tasksCollectionId !== null && $this->currentCollectionId === $tasksCollectionId)),
        ];
    }

    public function with(): array
    {
        if ($this->householdId === null) {
            return $this->navigation() + ['tree' => null, 'sharedRoots' => [], 'privateRoots' => [], 'openIds' => [], 'inboxCount' => 0, 'shoppingCount' => 0, 'tasksCollection' => null, 'todayTaskCount' => 0, 'collections' => collect(), 'spaces' => collect(), 'unreadNotifications' => InAppNotifications::unreadCount(Auth::user())];
        }

        $tree = new PageTree(
            $this->visibleItems(Item::TYPE_NOTE)->get(['id', 'parent_id', 'title', 'icon', 'visibility', 'created_by', 'position'])
        );
        $roots = collect($tree->roots());
        $tasksCollection = Collection::tasksFor($this->householdId)->load('properties');
        $inboxCount = $this->visibleItems(Item::TYPE_INBOX)->count();
        $shoppingCount = \App\Models\ShoppingListEntry::where('household_id', $this->householdId)->where('checked', false)->count();
        $todayTaskCount = (new TaskLists($tasksCollection, Auth::user()))->counts()[TaskLists::TODAY];

        return $this->navigation($todayTaskCount, $inboxCount, $shoppingCount, $tasksCollection->id) + [
            'tree' => $tree,
            'sharedRoots' => $roots->reject(fn (Item $page) => $page->isPrivate())->values()->all(),
            'privateRoots' => $roots->filter(fn (Item $page) => $page->isPrivate())->values()->all(),
            'openIds' => $this->currentPageId
                ? collect($tree->ancestors($this->currentPageId))->pluck('id')->push($this->currentPageId)->all()
                : [],
            'inboxCount' => $inboxCount,
            'shoppingCount' => $shoppingCount,
            'tasksCollection' => $tasksCollection,
            'unreadNotifications' => InAppNotifications::unreadCount(Auth::user()),
            'todayTaskCount' => $todayTaskCount,
            'collections' => Collection::query()
                ->visibleTo(Auth::user(), $this->householdId)
                ->whereNull('system_key')
                ->orderBy('name')
                ->get(['id', 'name', 'icon', 'visibility']),
            'spaces' => Space::query()->visibleTo(Auth::user(), $this->householdId)->get(['id', 'name', 'icon']),
        ];
    }
}; ?>

<div x-data="{ sidebarOpen: false }" x-on:keydown.escape.window="sidebarOpen = false">
    {{-- Phone top bar: menu, where am I, notifications, search (spacer keeps the content clear of it) --}}
    <div class="h-14 lg:hidden" aria-hidden="true"></div>
    <div class="e11-material fixed inset-x-0 top-0 z-30 flex h-14 items-center justify-between gap-2 border-b bg-white/80 px-3 backdrop-blur-sm transition-colors duration-200 lg:hidden dark:bg-gray-900/80" :class="$store.chrome.compact ? 'border-gray-200/70 dark:border-gray-800' : 'border-transparent'">
        <button type="button" x-on:click="sidebarOpen = true" :aria-expanded="sidebarOpen" aria-controls="e11-sidebar" class="-ms-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Open menu') }}">
            <x-icon name="bars-3" class="h-6 w-6" />
        </button>
        <div class="relative flex min-w-0 flex-1 items-center">
            <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2 px-1 font-semibold text-gray-800 transition duration-200 dark:text-gray-200" :class="$store.chrome.compact && $store.chrome.title ? 'opacity-0 -translate-y-1 pointer-events-none' : ''">
                <x-application-logo class="h-7 w-auto fill-current" />
                {{ config('app.name') }}
            </a>
            <span x-cloak x-show="$store.chrome.compact && $store.chrome.title" x-text="$store.chrome.title"
                x-transition:enter="transition duration-200 ease-out" x-transition:enter-start="opacity-0 translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition duration-150 ease-in" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                class="absolute inset-x-1 top-1/2 -translate-y-1/2 truncate text-[17px] font-semibold text-gray-900 dark:text-gray-100"></span>
        </div>
        <div class="flex items-center gap-1">
            <button type="button" x-on:click="$dispatch('open-search')" class="rounded-full p-2 text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __('Search') }}">
                <x-search-icon class="h-6 w-6" />
            </button>
            <x-notification-bell :count="$unreadNotifications" />
        </div>
    </div>

    {{-- Phone tab bar: start, two modules of choice, "create" in the middle and all areas --}}
    <nav class="e11-material fixed inset-x-0 bottom-0 z-30 border-t border-gray-200/70 bg-white/90 backdrop-blur-sm lg:hidden dark:border-gray-800 dark:bg-gray-900/90" style="padding-bottom: env(safe-area-inset-bottom)" aria-label="{{ __('Quick navigation') }}">
        <ul class="mx-auto grid max-w-md grid-cols-5 text-[0.6875rem]">
            <x-tab-bar-item :href="route('dashboard')" icon="home" :label="__('Start')" :active="$currentRoute === 'dashboard'" />
            @if (isset($navTabs[0]))
                <x-tab-bar-item :href="route($navModules[$navTabs[0]]['route'])" :icon="$navModules[$navTabs[0]]['icon']" :label="$navModules[$navTabs[0]]['label']" :active="$navActive($navTabs[0])" :badge="$navBadges[$navTabs[0]] ?? 0" />
            @endif
            <li>
                <button type="button" x-data x-on:click="$dispatch('open-create')" class="flex w-full flex-col items-center gap-0.5 py-1.5 text-gray-600 dark:text-gray-400">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-white shadow-sm" aria-hidden="true"><x-icon name="plus" class="h-5 w-5" stroke-width="2" /></span>{{ __('Create') }}
                </button>
            </li>
            @if (isset($navTabs[1]))
                <x-tab-bar-item :href="route($navModules[$navTabs[1]]['route'])" :icon="$navModules[$navTabs[1]]['icon']" :label="$navModules[$navTabs[1]]['label']" :active="$navActive($navTabs[1])" :badge="$navBadges[$navTabs[1]] ?? 0" />
            @endif
            <x-tab-bar-item :href="route('navigation.settings')" icon="squares-2x2" :label="__('Areas')" :active="$currentRoute === 'navigation.settings'" />
        </ul>
    </nav>

    <div id="e11-drawer-backdrop" x-show="sidebarOpen" x-cloak x-transition.opacity.duration.300ms x-on:click="sidebarOpen = false" class="fixed inset-0 z-40 bg-gray-900/40 lg:hidden" aria-hidden="true"></div>

    {{-- Sidebar: always there on larger screens, a drawer behind the menu button on phones --}}
    <aside id="e11-sidebar"
        x-data="e11Drawer"
        x-on:pointerdown="drawerStart($event)"
        x-on:pointermove="drawerMove($event)"
        x-on:pointerup="drawerEnd()"
        x-on:pointercancel="drawerEnd()"
        :class="{ 'max-lg:-translate-x-full': ! sidebarOpen, 'max-lg:invisible': ! sidebarOpen }"
        class="e11-material fixed inset-y-0 start-0 z-50 flex w-72 touch-pan-y flex-col border-e border-gray-200/70 bg-white/95 backdrop-blur-sm max-lg:invisible max-lg:-translate-x-full max-lg:pb-[env(safe-area-inset-bottom)] max-lg:shadow-xl max-lg:transition-[translate,visibility] max-lg:duration-300 max-lg:ease-[cubic-bezier(0.32,0.72,0,1)] lg:z-40 lg:w-64 lg:bg-white/90 dark:border-gray-800 dark:bg-gray-900" aria-label="{{ __('Main navigation') }}">
        <div class="flex h-14 items-center justify-between gap-2 px-4">
            <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2 font-semibold text-gray-800 dark:text-gray-200">
                <x-application-logo class="h-7 w-auto fill-current" />
                {{ config('app.name') }}
            </a>
            <x-notification-bell :count="$unreadNotifications" class="hidden lg:block" />
            <button type="button" x-on:click="sidebarOpen = false" class="-me-2 flex h-11 w-11 items-center justify-center rounded-full text-gray-500 dark:text-gray-400 hover:bg-gray-100 lg:hidden dark:hover:bg-gray-700" aria-label="{{ __('Close menu') }}">
                <x-icon name="x-mark" class="h-5 w-5" stroke-width="2" />
            </button>
        </div>

        <div class="flex gap-2 px-3 pb-3">
            <button type="button" x-on:click="sidebarOpen = false; $dispatch('open-search')" class="flex min-w-0 flex-1 items-center justify-between gap-2 rounded-lg bg-gray-100 px-2.5 py-2 text-sm text-gray-500 hover:bg-gray-200/70 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700">
                <span class="flex min-w-0 items-center gap-2"><x-search-icon /> {{ __('Search') }}</span>
                <kbd class="hidden shrink-0 text-xs lg:inline text-gray-500 dark:text-gray-400">Ctrl K</kbd>
            </button>
            <button type="button" x-on:click="sidebarOpen = false; $dispatch('open-create')" class="flex w-10 shrink-0 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-xs hover:bg-indigo-500" aria-label="{{ __('Create') }}" title="{{ __('Create') }} (N)">
                <x-icon name="plus" class="h-5 w-5" stroke-width="2" />
            </button>
        </div>

        <nav class="flex-1 touch-pan-y space-y-4 overflow-y-auto overscroll-contain px-3 pb-4" aria-label="{{ __('Areas') }}" x-data x-init="$nextTick(() => $el.querySelector('[aria-current=page]')?.scrollIntoView({ block: 'nearest' }))">
            <div class="space-y-0.5">
                @foreach ($navModules as $key => $module)
                    @if ($module['group'] === 'start' && ! in_array($key, $navHidden, true))
                        <x-sidebar-module :key="$key" :module="$module" :badge="$navBadges[$key] ?? null" :active="$navActive($key)" />
                    @endif
                @endforeach
            </div>

            @if ($householdId !== null)
                @if ($navPinned !== [] || $navFrequent !== [])
                    <div class="space-y-0.5">
                        <p class="px-2 pb-1 text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $navPinned !== [] ? __('Favourites') : __('Often used') }}</p>
                        @foreach ([...$navPinned, ...array_slice($navFrequent, 0, 3)] as $key)
                            <x-sidebar-module :key="$key" :module="$navModules[$key]" :badge="$navBadges[$key] ?? null" :active="$navActive($key)" wire:key="nav-top-{{ $key }}" />
                        @endforeach
                    </div>
                @endif

                <div class="space-y-1.5">
                    @foreach (Navigation::groups() as $group => $title)
                        @continue($group === 'start')
                        @php($groupModules = collect($navModules)->filter(fn ($module, $key) => $module['group'] === $group && ! in_array($key, $navHidden, true) && ! in_array($key, $navPinned, true)))
                        @if ($groupModules->isNotEmpty())
                            <x-sidebar-group :title="$title" :section="$group" :default="$group === 'everyday'" :active="$groupModules->keys()->contains(fn ($key) => $navActive($key))">
                                @foreach ($groupModules as $key => $module)
                                    <x-sidebar-module :key="$key" :module="$module" :badge="$navBadges[$key] ?? null" :active="$navActive($key)" wire:key="nav-{{ $key }}" />
                                @endforeach
                            </x-sidebar-group>
                        @endif
                    @endforeach
                </div>

                <x-sidebar-link :href="route('navigation.settings')" icon="squares-2x2" :active="$currentRoute === 'navigation.settings'" wire:navigate>{{ __('All areas') }}</x-sidebar-link>

                <div class="space-y-4 border-t border-gray-100 pt-4 dark:border-gray-800">
                    @if ($spaces->isNotEmpty())
                        <x-sidebar-section :title="__('Spaces')" :add-href="route('spaces.index', ['create' => 1])" :all-href="route('spaces.index')" :add-label="__('New space')">
                            @foreach ($spaces as $sidebarSpace)
                                <x-sidebar-link :href="route('spaces.show', $sidebarSpace)" :active="$currentRoute === 'spaces.show' && (int) request()->route('space')?->id === $sidebarSpace->id" wire:navigate wire:key="sidebar-space-{{ $sidebarSpace->id }}">
                                    {{ $sidebarSpace->icon }} {{ $sidebarSpace->name }}
                                </x-sidebar-link>
                            @endforeach
                        </x-sidebar-section>
                    @endif

                    <x-sidebar-section :title="__('Pages')" :add-href="route('pages.index', ['create' => 1])" :all-href="route('pages.index')">
                        @if ($sharedRoots !== [])
                            <x-page-tree :tree="$tree" :pages="$sharedRoots" :current-id="$currentPageId" :open-ids="$openIds" sort-group="pages-shared" />
                        @else
                            <p class="px-2 text-xs text-gray-500 dark:text-gray-400">{{ __('No shared pages yet.') }}</p>
                        @endif
                    </x-sidebar-section>

                    @if ($privateRoots !== [])
                        <x-sidebar-section :title="__('Private')" :add-href="route('pages.index', ['create' => 1, 'private' => 1])">
                            <x-page-tree :tree="$tree" :pages="$privateRoots" :current-id="$currentPageId" :open-ids="$openIds" :private-section="true" sort-group="pages-private" />
                        </x-sidebar-section>
                    @endif

                    <x-sidebar-section :title="__('Collections')" :add-href="route('collections.index', ['create' => 1])" :all-href="route('collections.index')" :add-label="__('New collection')">
                        @forelse ($collections as $sidebarCollection)
                            <x-sidebar-link :href="route('collections.show', $sidebarCollection)" :active="$currentCollectionId === $sidebarCollection->id" wire:navigate wire:key="sidebar-collection-{{ $sidebarCollection->id }}">
                                {{ $sidebarCollection->displayIcon() }} {{ $sidebarCollection->name }}
                            </x-sidebar-link>
                        @empty
                            <p class="px-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Tables and boards with your own properties.') }}</p>
                        @endforelse
                    </x-sidebar-section>
                </div>
            @endif
        </nav>

        {{-- Everything about the account in one menu; the dot marks a new version or an answer from support. --}}
        <div class="relative border-t border-gray-100 p-2 dark:border-gray-800"
            x-data="{ menuOpen: false, fresh: false }"
            x-init="fresh = (() => { try { return localStorage.getItem('e11-seen-version') !== @js(AppVersion::version()) } catch (e) { return false } })()"
            x-on:version-seen.window="fresh = false"
            x-on:keydown.escape.window="menuOpen = false"
            x-on:click.outside="menuOpen = false">
            <div x-show="menuOpen" x-cloak x-transition.origin.bottom class="absolute inset-x-2 bottom-full z-10 mb-1 space-y-0.5 rounded-xl border border-gray-200 bg-white p-1.5 shadow-lg dark:border-gray-700 dark:bg-gray-800">
                <x-account-links :support-unread="$supportUnread" :current-route="$currentRoute" />
                <button type="button" wire:click="logout" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-start text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60">
                    <x-icon name="arrow-right-start-on-rectangle" class="h-5 w-5 text-gray-500 dark:text-gray-400" /> {{ __('Log Out') }}
                </button>
                <p class="px-2 pt-1 text-[0.6875rem] text-gray-500 dark:text-gray-400">{{ AppVersion::label() }}</p>
            </div>
            <button type="button" x-on:click="menuOpen = ! menuOpen" class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60" :aria-expanded="menuOpen" aria-label="{{ __('Profile and settings') }}">
                <span class="relative flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-semibold text-indigo-700 dark:bg-indigo-900/60 dark:text-indigo-200" aria-hidden="true">
                    {{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}
                    <span x-show="fresh || {{ $supportUnread > 0 ? 'true' : 'false' }}" x-cloak class="absolute -end-0.5 -top-0.5 h-2.5 w-2.5 rounded-full border-2 border-white bg-indigo-500 dark:border-gray-900"></span>
                </span>
                <span class="min-w-0 flex-1 truncate text-start font-medium" x-data="{{ json_encode(['name' => auth()->user()->name]) }}" x-text="name" x-on:profile-updated.window="name = $event.detail.name"></span>
                <x-icon name="chevron-down" class="h-4 w-4 text-gray-500 dark:text-gray-400 transition-transform" ::class="menuOpen || 'rotate-180'" stroke-width="2" />
            </button>
        </div>
    </aside>

    <livewire:search-palette />
</div>
