<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\CollectionTemplate;
use App\Models\Item;
use App\Models\LibraryMark;
use App\Models\Space;
use App\Support\LibraryActions;
use App\Support\LibraryTree;
use App\Support\PageTemplates;
use App\Support\UndoDelete;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The tree of pages and collections in the side menu: open, find, rename, move, sort, mark, copy and
 * delete right there; every member arranges its parts as they like (LibraryTree).
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public ?int $currentPageId = null;

    #[Locked]
    public ?int $currentCollectionId = null;

    public string $find = '';

    /** The node whose menu is open: "page:12" or "collection:3". */
    public string $chosen = '';

    public string $name = '';

    public string $icon = '';

    public bool $arranging = false;

    /** Instead of its menu a small bar moves the chosen node, so that the tree stays in view. */
    public bool $moving = false;

    /**
     * @var array<string, string>
     */
    protected $listeners = ['navigation-changed' => '$refresh', 'item-captured' => '$refresh'];

    protected function requiresHousehold(): bool
    {
        return false;
    }

    private function tree(): LibraryTree
    {
        return new LibraryTree(Auth::user(), (int) $this->householdId);
    }

    /**
     * Drag & drop: "page:12" below another page (null = top of its part) at a place.
     */
    public function moveNode(string $key, ?int $parentId, int $index): void
    {
        $this->tree()->move($key, $parentId, $index) || $this->dispatch('toast', message: __('This cannot be moved there.'));
    }

    public function moveTo(string $parentId): void
    {
        $this->moveNode($this->chosen, ctype_digit($parentId) ? (int) $parentId : null, 100000);
        $this->startMoving();
    }

    public function shift(int $by): void
    {
        $this->tree()->shift($this->chosen, $by < 0 ? -1 : 1) || $this->dispatch('toast', message: __('This cannot be moved there.'));
        $this->showChosen();
    }

    public function startMoving(): void
    {
        $this->moving = true;
        $this->showChosen();
    }

    /** Opens the pages above the chosen node and scrolls to it. */
    private function showChosen(): void
    {
        $this->dispatch('tree-show', key: $this->chosen, path: array_column($this->tree()->path($this->chosen), 'key'));
    }

    public function openMenu(string $key): void
    {
        $node = $this->tree()->node($key) ?? abort(404);
        $this->chosen = $key;
        $this->moving = false;
        $this->name = $node['title'];
        $this->icon = LibraryTree::isMark($node) ? '' : (string) $this->record()->icon;
    }

    public function closeMenu(): void
    {
        $this->reset('chosen', 'name', 'icon', 'moving');
    }

    private function record(): Item|Collection|LibraryMark
    {
        [$type, $id] = array_pad(explode(':', $this->chosen, 2), 2, '');

        if ($type === 'mark') {
            abort_if($this->tree()->node($this->chosen) === null, 404);

            return LibraryMark::findOrFail((int) $id);
        }

        return $type === 'page'
            ? $this->findVisibleItem(Item::TYPE_NOTE, (int) $id)
            : Collection::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereNull('system_key')->findOrFail((int) $id);
    }

    /** A protected collection only changes while the protected areas are open. */
    private function mayChange(): bool
    {
        $tree = $this->tree();
        $may = $tree->mayChange($tree->node($this->chosen) ?? abort(404));

        if (! $may) {
            $this->dispatch('toast', message: __('This table is protected.').' '.__('Open it first'));
        }

        return $may;
    }

    public function rename(): void
    {
        $record = $this->record();

        if (trim($this->name) === '' || ! $this->mayChange()) {
            return;
        }

        LibraryActions::rename($record, $this->name, $this->icon, Auth::user());
        $isOpen = $this->isCurrent();
        $this->closeMenu();
        // The page itself shows the name, too.
        $isOpen ? $this->js('Livewire.navigate(window.location.href)') : null;
    }

    private function isCurrent(): bool
    {
        return in_array($this->chosen, ['page:'.$this->currentPageId, 'collection:'.$this->currentCollectionId], true);
    }

    /**
     * A heading or a line: above the node whose menu is open, or first in the shared or private part.
     */
    public function addMark(string $kind, string $part = ''): void
    {
        abort_unless(in_array($kind, LibraryMark::KINDS, true) && ($part === '' || in_array($part, ['shared', 'private'], true)), 422);
        $key = $this->tree()->addMark($kind, __('New heading'), $part !== '' ? $part : $this->chosen) ?? abort(404);
        $this->closeMenu();

        // A heading gets its name right away.
        if ($kind === LibraryMark::HEADING) {
            $this->openMenu($key);
        }
    }

    public function toggleFavorite(): void
    {
        $this->tree()->toggleFavorite($this->chosen);
    }

    public function duplicate(): void
    {
        $record = $this->record();
        abort_if($record instanceof LibraryMark, 422);

        if (! $this->mayChange()) {
            return;
        }

        $copy = LibraryActions::duplicate($record, Auth::user(), (int) $this->householdId);
        $this->redirectRoute($copy instanceof Item ? 'pages.index' : 'collections.show', [$copy instanceof Item ? 'item' : 'collection' => $copy->id], navigate: true);
    }

    public function saveAsTemplate(): void
    {
        $record = $this->record();
        abort_if($record instanceof LibraryMark, 422);

        if ($record instanceof Item) {
            PageTemplates::saveFrom($record, Auth::user());
        } else {
            CollectionTemplate::updateOrCreate(['household_id' => $this->householdId, 'name' => $record->name], ['icon' => $record->icon, 'definition' => CollectionTemplate::definitionOf($record), 'created_by' => Auth::id()]);
        }

        $this->closeMenu();
        $this->dispatch('toast', message: __('Saved as a template.'));
    }

    /** A new empty table below the page. */
    public function addTable(?int $parentId = null, bool $private = false): void
    {
        $parent = $parentId === null ? null : $this->findVisibleItem(Item::TYPE_NOTE, $parentId);
        $collection = Collection::create([
            'household_id' => $this->householdId, 'parent_id' => $parent?->id, 'name' => __('New table'), 'icon' => Collection::DEFAULT_ICON, 'created_by' => Auth::id(),
            'visibility' => $private || $parent?->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
        ]);
        $this->redirectRoute('collections.show', ['collection' => $collection->id], navigate: true);
    }

    public function delete(): void
    {
        $record = $this->record();

        if (! $this->mayChange()) {
            return;
        }

        $isOpen = $this->isCurrent();

        if ($record instanceof Item) {
            $this->deleteWithUndo($record, __('Deleted: :title', ['title' => $record->title]), leaving: $isOpen);
        } elseif ($record instanceof LibraryMark) {
            $this->deleteWithUndo($record);
        } else {
            $record->delete();
            $this->dispatch('toast', message: __('Deleted.'));
        }

        $this->closeMenu();
        $isOpen ? $this->redirectRoute($record instanceof Item ? 'pages.index' : 'collections.index', navigate: true) : null;
    }

    public function toggleSection(string $section): void
    {
        LibraryTree::toggleSection(Auth::user(), $section);
    }

    public function moveSection(string $section, int $by): void
    {
        LibraryTree::moveSection(Auth::user(), $section, $by);
    }

    public function with(): array
    {
        if ($this->householdId === null) {
            return ['library' => null, 'sections' => [], 'current' => '', 'openKeys' => [], 'node' => null, 'record' => null, 'spaces' => collect(), 'favoriteKeys' => []];
        }

        $library = $this->tree();
        $current = $this->currentPageId !== null ? 'page:'.$this->currentPageId : ($this->currentCollectionId !== null ? 'collection:'.$this->currentCollectionId : '');
        $node = $this->chosen === '' ? null : $library->node($this->chosen);
        $preferences = LibraryTree::preferences(Auth::user());

        return [
            'library' => $library,
            'sections' => $preferences['order'],
            'hiddenSections' => $preferences['hidden'],
            'current' => $current,
            'openKeys' => $current === '' ? [] : [...array_column($library->path($current), 'key'), $current],
            'node' => $node,
            'record' => $node === null ? null : $this->record(),
            'favoriteKeys' => array_column($library->favorites(), 'key'),
            'spaces' => Space::query()->visibleTo(Auth::user(), (int) $this->householdId)->get(['id', 'name', 'icon']),
        ];
    }
}; ?>

@php
    $action = 'flex min-h-11 w-full items-center gap-3 rounded-lg px-3 text-start text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700';
    $small = 'flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700';
    $heading = 'text-xs font-semibold text-gray-500 dark:text-gray-400';
@endphp

<div>
@if ($library)
    <div class="mb-2 flex items-center gap-1">
        <input type="search" wire:model.live.debounce.250ms="find" placeholder="{{ __('Find a page or table …') }}" aria-label="{{ __('Find a page or table …') }}" class="block h-9 w-full min-w-0 rounded-lg border-gray-200 bg-white/70 px-2.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
        <button type="button" wire:click="$toggle('arranging')" class="{{ $small }}" aria-expanded="{{ $arranging ? 'true' : 'false' }}" aria-label="{{ __('Arrange the menu') }}" title="{{ __('Arrange the menu') }}"><x-icon name="adjustments-horizontal" class="h-5 w-5" /></button>
    </div>

    @if ($arranging)
        <div class="mb-3 rounded-xl bg-gray-50 p-2 dark:bg-gray-800" aria-label="{{ __('Arrange the menu') }}">
            @foreach ($sections as $section)
                <div wire:key="arrange-{{ $section }}" class="flex items-center gap-1">
                    <label class="flex min-h-9 min-w-0 flex-1 items-center gap-2 px-1 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" wire:key="on-{{ $section }}-{{ in_array($section, $hiddenSections, true) ? 0 : 1 }}" @checked(! in_array($section, $hiddenSections, true)) wire:change="toggleSection('{{ $section }}')" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ LibraryTree::sectionNames()[$section] }}
                    </label>
                    <button type="button" wire:click="moveSection('{{ $section }}', -1)" @disabled($loop->first) class="{{ $small }} disabled:opacity-30" aria-label="{{ __('Move up') }}">↑</button>
                    <button type="button" wire:click="moveSection('{{ $section }}', 1)" @disabled($loop->last) class="{{ $small }} disabled:opacity-30" aria-label="{{ __('Move down') }}">↓</button>
                </div>
            @endforeach
            <button type="button" wire:click="$set('arranging', false)" class="mt-1 min-h-9 w-full rounded-lg text-sm font-medium text-indigo-700 hover:bg-white dark:text-indigo-300 dark:hover:bg-gray-700">{{ __('Finish') }}</button>
        </div>
    @endif

    @if (trim($find) !== '')
        <ul class="space-y-0.5" wire:key="found">
            @forelse ($library->search($find) as $found)
                <li wire:key="found-{{ $found['key'] }}">
                    <a href="{{ $found['url'] }}" wire:navigate class="flex min-h-10 min-w-0 items-center gap-2 rounded-md px-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700/60">
                        <span aria-hidden="true">{{ $found['icon'] }}</span>
                        <span class="min-w-0"><span class="block truncate">{{ $found['title'] }}</span>@if ($library->path($found['key']) !== [])<span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ implode(' › ', array_column($library->path($found['key']), 'title')) }}</span>@endif</span>
                    </a>
                </li>
            @empty
                <li class="px-2 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing found.') }}</li>
            @endforelse
        </ul>
    @else
        <div class="space-y-4">
            @foreach ($sections as $section)
                @continue(in_array($section, $hiddenSections, true) || ($section === 'favorites' && $favoriteKeys === []) || ($section === 'spaces' && $spaces->isEmpty()))
                <section wire:key="section-{{ $section }}" x-data="e11Remember('tree-section:{{ $section }}', true)">
                    <div class="relative flex items-center justify-between ps-1">
                        <button type="button" x-on:click="toggle()" :aria-expanded="open" class="{{ $heading }} flex min-h-9 flex-1 items-center gap-1 text-start"><x-icon name="chevron-right" class="h-3 w-3 transition-transform" stroke-width="2.5" ::class="open && 'rotate-90'" /> {{ LibraryTree::sectionNames()[$section] }}</button>
                        @if (in_array($section, ['pages', 'private'], true))
                            <div x-data="{ more: false }">
                                <button type="button" x-on:click="more = ! more" :aria-expanded="more" class="{{ $small }}" title="{{ __('Heading or line') }}" aria-label="{{ __('Heading or line') }}"><x-icon name="bars-3" class="h-4 w-4" /></button>
                                <div x-show="more" x-cloak x-on:click.outside="more = false" x-on:keydown.escape.window="more = false" class="absolute end-0 top-full z-10 w-48 rounded-xl bg-white p-1 shadow-lg ring-1 ring-gray-900/5 dark:bg-gray-800 dark:ring-white/10">
                                    <button type="button" x-on:click="more = false" wire:click="addMark('heading', '{{ $section === 'private' ? 'private' : 'shared' }}')" class="{{ $action }}">{{ __('Heading') }}</button>
                                    <button type="button" x-on:click="more = false" wire:click="addMark('divider', '{{ $section === 'private' ? 'private' : 'shared' }}')" class="{{ $action }}">{{ __('Divider') }}</button>
                                </div>
                            </div>
                            <button type="button" wire:click="addTable(null, {{ $section === 'private' ? 'true' : 'false' }})" class="{{ $small }}" title="{{ __('New table') }}" aria-label="{{ __('New table') }}"><x-icon name="table-cells" class="h-4 w-4" /></button>
                            <a href="{{ route('pages.index', ['create' => 1] + ($section === 'private' ? ['private' => 1] : [])) }}" wire:navigate class="{{ $small }}" title="{{ __('New page') }}" aria-label="{{ __('New page') }}"><x-icon name="plus" class="h-4 w-4" stroke-width="2" /></a>
                        @elseif ($section === 'spaces')
                            <a href="{{ route('spaces.index', ['create' => 1]) }}" wire:navigate class="{{ $small }}" title="{{ __('New space') }}" aria-label="{{ __('New space') }}"><x-icon name="plus" class="h-4 w-4" stroke-width="2" /></a>
                        @endif
                    </div>
                    <div x-show="open">
                        @if ($section === 'spaces')
                            @foreach ($spaces as $treeSpace)<a href="{{ route('spaces.show', $treeSpace) }}" wire:navigate wire:key="tree-space-{{ $treeSpace->id }}" class="flex min-h-9 items-center gap-2 rounded-md px-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60"><span aria-hidden="true">{{ $treeSpace->icon }}</span><span class="truncate">{{ $treeSpace->name }}</span></a>@endforeach
                        @elseif ($section === 'favorites')
                            @foreach ($library->favorites() as $favorite)<a href="{{ $favorite['url'] }}" wire:navigate wire:key="favorite-{{ $favorite['key'] }}" @if ($favorite['key'] === $current) aria-current="page" @endif class="flex min-h-9 items-center gap-2 rounded-md px-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60"><span aria-hidden="true">{{ $favorite['icon'] }}</span><span class="truncate">{{ $favorite['title'] }}</span></a>@endforeach
                        @else
                            @php $place = $section === 'pages' ? 'shared' : 'private'; @endphp
                            @if ($library->children($place) === [])
                                <p class="px-2 text-xs text-gray-500 dark:text-gray-400">{{ $section === 'pages' ? __('No shared pages yet.') : __('Pages and tables only you can see.') }}</p>
                            @endif
                            <x-library-branch :library="$library" :place="$place" :current="$current" :open-keys="$openKeys" :moving="$moving ? $chosen : ''" :sort-group="'tree-'.$place" />
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    @endif

    @if ($node && $moving)
        @php($neighbours = array_column($library->children($library->placeOf($node)), 'key'))
        {{-- In place of the menu, which would cover the tree on a phone. --}}
        <div id="tree-moving" wire:key="tree-moving" role="toolbar" aria-label="{{ __('Move') }}" class="sticky bottom-0 z-20 mt-3 flex items-center gap-1 rounded-xl bg-white p-2 shadow-lg ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
            <span class="min-w-0 flex-1 truncate px-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ $node['type'] === 'divider' ? __('Divider') : $node['title'] }}</span>
            <button type="button" wire:click="shift(-1)" @disabled(($neighbours[0] ?? null) === $node['key']) class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-lg text-gray-800 disabled:opacity-30 dark:bg-gray-700 dark:text-gray-100" aria-label="{{ __('Move up') }}">↑</button>
            <button type="button" wire:click="shift(1)" @disabled(end($neighbours) === $node['key']) class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-lg text-gray-800 disabled:opacity-30 dark:bg-gray-700 dark:text-gray-100" aria-label="{{ __('Move down') }}">↓</button>
            <button type="button" wire:click="closeMenu" class="min-h-11 shrink-0 rounded-lg px-2 text-sm font-medium text-indigo-700 dark:text-indigo-300">{{ __('Finish') }}</button>
        </div>
    @elseif ($node)
        @php($isMark = LibraryTree::isMark($node))
        @php($nodeName = $node['type'] === 'divider' ? __('Divider') : $node['title'])
        @teleport('body')
        {{-- Above the drawer it was opened from. --}}
        <div class="relative z-[60]">
        <x-sheet close="closeMenu" :label="$nodeName" size="md" wire:key="tree-menu-{{ $node['key'] }}">
            <x-slot:header><span aria-hidden="true">{{ $node['icon'] }}</span><strong class="truncate text-gray-900 dark:text-gray-100">{{ $nodeName }}</strong></x-slot:header>
            @if ($node['type'] !== 'divider')
            <form wire:submit="rename" class="flex items-end gap-2">
                @unless ($isMark)<label class="w-16 shrink-0 text-xs text-gray-600 dark:text-gray-300">{{ __('Icon') }}<x-text-input wire:model="icon" class="mt-1 block w-full text-center text-lg" maxlength="16" /></label>@endunless
                <label class="min-w-0 flex-1 text-xs text-gray-600 dark:text-gray-300">{{ __('Name') }}<x-text-input wire:model="name" class="mt-1 block w-full" maxlength="255" /></label>
                <x-primary-button>{{ __('Save') }}</x-primary-button>
            </form>
            @endif
            <div class="mt-4 grid gap-1 sm:grid-cols-2">
                @unless ($isMark)
                <a href="{{ $node['url'] }}" wire:navigate class="{{ $action }}"><x-icon name="arrow-right" class="h-5 w-5" /> {{ __('Open it') }}</a>
                <button type="button" wire:click="toggleFavorite" class="{{ $action }}"><x-icon name="star" class="h-5 w-5" /> {{ in_array($node['key'], $favoriteKeys, true) ? __('Remove from favourites') : __('Add to favourites') }}</button>
                @if ($node['type'] === 'page')
                    <a href="{{ route('pages.index', ['create' => 1, 'parent' => $node['id']]) }}" wire:navigate class="{{ $action }}"><x-icon name="document-text" class="h-5 w-5" /> {{ __('New subpage') }}</a>
                    <button type="button" wire:click="addTable({{ $node['id'] }})" class="{{ $action }}"><x-icon name="table-cells" class="h-5 w-5" /> {{ __('New table in here') }}</button>
                @endif
                <button type="button" wire:click="duplicate" class="{{ $action }}"><x-icon name="document-duplicate" class="h-5 w-5" /> {{ $node['type'] === 'page' ? __('Duplicate') : __('Duplicate without entries') }}</button>
                <button type="button" wire:click="saveAsTemplate" class="{{ $action }}"><x-icon name="bookmark" class="h-5 w-5" /> {{ __('Save as template') }}</button>
                <button type="button" wire:click="addMark('heading')" class="{{ $action }}"><x-icon name="bars-3" class="h-5 w-5" /> {{ __('Heading above it') }}</button>
                <button type="button" wire:click="addMark('divider')" class="{{ $action }}"><span class="w-5 text-center" aria-hidden="true">—</span> {{ __('Line above it') }}</button>
                @endunless
                <button type="button" wire:click="startMoving" class="{{ $action }}"><span class="w-5 text-center" aria-hidden="true">↕</span> {{ __('Move up or down') }}</button>
            </div>
            <label class="mt-4 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Move into') }}
                <select wire:key="move-{{ $node['key'] }}-{{ $node['parent'] }}" wire:change="moveTo($event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                    <option value="">{{ __('— None (top level) —') }}</option>
                    @foreach ($library->targets($node['key']) as $target)<option value="{{ $target['id'] }}" @selected($node['parent'] === $target['id'])>{{ str_repeat("\u{00A0}", $target['depth'] * 4) }}{{ $target['icon'] }} {{ $target['title'] }}</option>@endforeach
                </select>
            </label>
            <x-slot:footer>
                <x-primary-button type="button" x-on:click="close()">{{ __('Close') }}</x-primary-button>
                @php($question = $isMark ? null : ($node['type'] === 'page' ? UndoDelete::question($record, __('Delete this page? Its subpages stay and move up.')) : __('Delete this table with all its entries? This cannot be undone.')))
                <button type="button" wire:click="delete" @if ($question !== null) wire:confirm="{{ $question }}" @endif class="ms-auto min-h-11 rounded-lg px-3 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30">{{ __('Delete') }}</button>
            </x-slot:footer>
        </x-sheet>
        </div>
        @endteleport
    @endif
@endif
</div>
