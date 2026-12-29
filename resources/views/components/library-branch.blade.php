@props(['library', 'place', 'current' => '', 'openKeys' => [], 'depth' => 0, 'sortGroup' => 'tree', 'parentId' => null, 'moving' => ''])

{{--
    One level of the tree in the side menu (App\Support\LibraryTree). What was opened stays open in
    this browser. Rows are dragged by their handle, on a phone by holding the row (E11TreeSort), also onto a page without subpages: its empty list
    gets a little room while something is being dragged.
--}}
<ul
    @class(['e11-tree space-y-0.5', 'ms-3 border-s border-gray-200 ps-1 dark:border-gray-700' => $depth > 0])
    x-sort="$wire.moveNode($item, {{ $parentId ?? 'null' }}, $position)"
    x-sort:group="{{ $sortGroup }}"
    x-sort:config="E11TreeSort"
>@if ($library->children($place) !== [])
    @foreach ($library->children($place) as $node)
        @php($hasChildren = $library->children($node['key']) !== [])
        <li wire:key="tree-{{ $node['key'] }}" x-data="e11Remember('tree:{{ $node['key'] }}', false, @js(in_array($node['key'], $openKeys, true)))" x-sort:item="'{{ $node['key'] }}'" data-tree="{{ $node['key'] }}" x-on:tree-show.window="$event.detail.path.includes('{{ $node['key'] }}') && ! open && toggle()">
            @if ($library::isMark($node))
                {{-- Divides the list; its menu renames, moves and deletes it. --}}
                <div @class(['group flex min-h-8 items-center rounded-md max-lg:min-h-11', 'ring-2 ring-indigo-500' => $node['key'] === $moving])>
                    <span x-sort:handle class="hidden cursor-grab px-0.5 text-sm text-gray-400 opacity-0 group-hover:opacity-100 lg:block" title="{{ __('Drag to move') }}" aria-hidden="true">⠿</span>
                    @if ($node['type'] === 'heading')
                        <span class="min-w-0 flex-1 truncate ps-2 pt-1.5 text-xs font-semibold tracking-wide text-gray-600 dark:text-gray-300" role="heading" aria-level="3">{{ $node['title'] }}</span>
                    @else
                        <hr class="mx-2 min-w-0 flex-1 border-gray-300 dark:border-gray-600">
                    @endif
                    <button type="button" wire:click="openMenu('{{ $node['key'] }}')" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-gray-200 max-lg:h-11 max-lg:w-10 lg:opacity-0 lg:group-focus-within:opacity-100 lg:group-hover:opacity-100 dark:text-gray-400 dark:hover:bg-gray-600" aria-label="{{ __('More for :title', ['title' => $node['title'] ?: __('Divider')]) }}"><x-icon name="ellipsis-horizontal" class="h-5 w-5" /></button>
                </div>
                </li>
                @continue
            @endif
            <div @class([
                'group flex min-h-9 items-center rounded-md text-sm max-lg:min-h-11',
                'ring-2 ring-indigo-500' => $node['key'] === $moving,
                'bg-indigo-50 font-medium text-indigo-700 dark:bg-gray-700 dark:text-white' => $node['key'] === $current,
                'text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/60' => $node['key'] !== $current,
            ])>
                <span x-sort:handle class="hidden cursor-grab px-0.5 text-gray-400 opacity-0 group-hover:opacity-100 lg:block" title="{{ __('Drag to move') }}" aria-hidden="true">⠿</span>
                @if ($hasChildren)
                    <button type="button" x-on:click="toggle()" class="flex h-9 w-6 shrink-0 items-center justify-center text-gray-500 max-lg:h-11 max-lg:w-9 dark:text-gray-400" :aria-expanded="open" aria-label="{{ __('Show what is below :title', ['title' => $node['title']]) }}">
                        <x-icon name="chevron-right" class="h-3.5 w-3.5 transition-transform" stroke-width="2.5" ::class="open && 'rotate-90'" />
                    </button>
                @else
                    <span class="w-6 shrink-0 max-lg:w-9"></span>
                @endif
                <a href="{{ $node['url'] }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-1.5 py-1.5" @if ($node['key'] === $current) aria-current="page" @endif>
                    <span aria-hidden="true">{{ $node['icon'] }}</span>
                    <span class="truncate">{{ $node['title'] }}</span>
                    @if ($node['protected'])<span class="text-xs" title="{{ __('Protected') }}">🔒</span>@endif
                </a>
                <button type="button" wire:click="openMenu('{{ $node['key'] }}')" class="flex h-9 w-8 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-gray-200 max-lg:h-11 max-lg:w-10 lg:opacity-0 lg:group-focus-within:opacity-100 lg:group-hover:opacity-100 dark:text-gray-400 dark:hover:bg-gray-600" aria-label="{{ __('More for :title', ['title' => $node['title']]) }}"><x-icon name="ellipsis-horizontal" class="h-5 w-5" /></button>
            </div>
            @if ($node['type'] === 'page')
                <div @if ($hasChildren) x-show="open" x-cloak @endif>
                    <x-library-branch :library="$library" :place="$node['key']" :current="$current" :open-keys="$openKeys" :depth="$depth + 1" :sort-group="$sortGroup" :moving="$moving" :parent-id="$node['id']" />
                </div>
            @endif
        </li>
    @endforeach
@endif</ul>
