{{-- Writing right on the page, without a form: title, text and everything between save themselves (variables from pages/index). --}}
@use('App\Support\PageLook')
@php
    $tool = 'flex h-9 min-w-9 shrink-0 items-center justify-center rounded-lg px-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700';
    $look = $selectedPage ? PageLook::of($selectedPage) : [];
@endphp
<article
    class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6 sm:p-8"
    x-data="pageEditor(@js([
        'pageTitles' => [],
        'translations' => \App\Support\EditorTranslations::all(__('Content')),
        'autosave' => true,
        'writing' => true,
    ]))"
    x-on:keydown.escape.window="if (! document.querySelector('.editor-popup:not([hidden])')) finishWriting()"
    x-on:livewire:navigating.window="flush()"
    data-embeds="{{ url('pages') }}"
    wire:key="writing"
>
    {{-- Not in x-data: whatever changes there would start the editor anew. --}}
    <div hidden x-ref="titles" wire:key="writing-titles">{{ json_encode($pageTitles) }}</div>
    {{-- Always there, so that choosing a colour does not touch the editor below. --}}
    <div wire:key="writing-cover">@if ($selectedPage)@include('pages.partials.cover', ['page' => $selectedPage])@endif</div>

    <div class="sticky top-14 z-20 -mx-3 mb-5 flex items-center gap-0.5 overflow-x-auto rounded-xl bg-white/95 px-1 py-1 ring-1 ring-gray-200 backdrop-blur-sm [scrollbar-width:none] lg:top-2 dark:bg-gray-800/95 dark:ring-gray-700" role="toolbar" aria-label="{{ __('Formatting') }}">
        <button type="button" x-on:click="openBlocks()" x-show="mode === 'rich'" class="{{ $tool }} font-medium" title="{{ __('Insert a block') }}" aria-label="{{ __('Insert a block') }}">＋</button>
        <button type="button" x-on:mousedown.prevent x-on:click="openBlockMenu($el)" x-show="mode === 'rich'" class="{{ $tool }}" title="{{ __('Change this block') }}">¶ <span class="ms-1 hidden sm:inline">{{ __('Block of text') }}</span></button>
        @foreach ([['B', 'bold', "run('toggleBold')", __('Bold')], ['I', 'italic', "run('toggleItalic')", __('Italic')], ['☐', 'taskList', "run('toggleTaskList')", __('Checklist')], ['•', 'bulletList', "run('toggleBulletList')", __('Bulleted list')]] as [$sign, $kind, $call, $label])
            <button type="button" x-on:mousedown.prevent x-on:click="{{ $call }}" x-show="mode === 'rich'" :class="isActive('{{ $kind }}') && 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/60 dark:text-indigo-100'" class="{{ $tool }} {{ $kind === 'bold' ? 'font-bold' : ($kind === 'italic' ? 'italic' : '') }}" title="{{ $label }}" aria-label="{{ $label }}">{{ $sign }}</button>
        @endforeach
        <button type="button" x-on:mousedown.prevent x-on:click="setLink()" x-show="mode === 'rich'" class="{{ $tool }}" title="{{ __('Link') }}" aria-label="{{ __('Link') }}"><x-icon name="link" class="h-4 w-4" /></button>
        <button type="button" x-on:click="pickFile()" class="{{ $tool }}" title="{{ __('Image or file') }}" aria-label="{{ __('Image or file') }}"><x-icon name="camera" class="h-4 w-4" /></button>
        <button type="button" x-on:mousedown.prevent x-on:click="run('undo')" x-show="mode === 'rich'" class="{{ $tool }}" title="{{ __('Undo') }}" aria-label="{{ __('Undo') }}">↶</button>
        <button type="button" x-on:mousedown.prevent x-on:click="run('redo')" x-show="mode === 'rich'" class="{{ $tool }}" title="{{ __('Redo') }}" aria-label="{{ __('Redo') }}">↷</button>
        <span class="min-w-2 flex-1"></span>
        <span class="shrink-0 whitespace-nowrap px-1 text-xs text-gray-500 dark:text-gray-400" role="status" aria-live="polite" x-data="{ state: '', at: '' }" x-on:page-autosave.window="state = $event.detail.state; at = $event.detail.at ?? at"
            x-text="state === 'saving' ? @js(__('Saving …')) : (state === 'saved' ? '✓ ' + at : (state === 'error' ? @js(__('Not saved')) : ''))"></span>
        <x-primary-button type="button" x-on:click="finishWriting()" class="sticky end-0 shrink-0">{{ __('Finish') }}</x-primary-button>
    </div>

    <p x-show="others.length > 0" x-cloak class="mb-4 rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200" role="status">
        <span x-text="others.join(', ')" class="font-semibold"></span> {{ __('is writing here as well. Your changes are joined.') }}
    </p>

    <div class="flex items-start gap-3">
        <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false">
            <button type="button" x-on:click="open = ! open; $nextTick(() => open && $refs.icon.focus())" class="rounded-lg p-1 text-3xl leading-none hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Change the icon') }}" title="{{ __('Change the icon') }}">{{ $icon !== '' ? $icon : \App\Models\Item::DEFAULT_PAGE_ICON }}</button>
            <div x-show="open" x-cloak class="absolute start-0 top-full z-30 mt-1 w-64 rounded-xl bg-white p-3 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                <div class="grid grid-cols-8 gap-1">
                    @foreach (['📄', '📝', '📌', '⭐', '💡', '🎯', '📚', '🗂️', '🏠', '🌱', '🍽️', '🚗', '✈️', '💶', '❤️', '🎂', '🔧', '💻', '📅', '✅', '🎒', '🐶', '🎵', '📷'] as $sign)
                        <button type="button" x-on:click="open = false; $wire.setIcon('{{ $sign }}')" class="rounded-md p-1 text-lg hover:bg-gray-100 dark:hover:bg-gray-700">{{ $sign }}</button>
                    @endforeach
                </div>
                <input x-ref="icon" type="text" maxlength="16" placeholder="{{ __('or type an emoji') }}" aria-label="{{ __('Icon') }}" x-on:change="open = false; $wire.setIcon($event.target.value)" class="mt-2 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
            </div>
        </div>
        <textarea wire:model="title" x-ref="title" rows="1" maxlength="255" aria-label="{{ __('Title') }}" placeholder="{{ __('Untitled') }}"
            x-init="$nextTick(() => { grow($el); if (! $wire.title) $el.focus() })" x-on:input="grow($el); scheduleAutosave()" x-on:keydown.enter.prevent="focusStart()"
            class="block w-full resize-none overflow-hidden border-0 bg-transparent p-0 pt-0.5 text-3xl! font-bold text-gray-900 placeholder:text-gray-300 focus:ring-0 dark:text-gray-100 dark:placeholder:text-gray-600"></textarea>
    </div>

    <input type="file" x-ref="file" class="hidden" x-on:change="uploadFiles($event.target.files); $event.target.value = ''" accept=".{{ implode(',.', \App\Models\Attachment::EXTENSIONS) }}" />
    <x-editor-list-picker />

    <div x-show="mode === 'rich' && isActive('table')" x-cloak class="mt-3 flex flex-wrap items-center gap-1 text-xs" role="toolbar" aria-label="{{ __('Table') }}">
        @foreach ([["run('addRowAfter')", '+ '.__('Row')], ["run('deleteRow')", '− '.__('Row')], ["run('addColumnAfter')", '+ '.__('Column')], ["run('deleteColumn')", '− '.__('Column')], ["nudgeTableColumn(-24)", '↔ −'], ["nudgeTableColumn(24)", '↔ +'], ["run('deleteTable')", '🗑 '.__('Table')]] as [$call, $label])
            <button type="button" x-on:mousedown.prevent x-on:click="{{ $call }}" class="min-h-8 rounded-md bg-gray-100 px-2 text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200">{{ $label }}</button>
        @endforeach
        <button type="button" x-on:mousedown.prevent x-on:click="confirm(@js(__('The table becomes a collection in this place: with filters, sorting, sums and formulas. The table as it is now stays under “Versions”.'))) && tableToCollection()" class="min-h-8 rounded-md bg-indigo-50 px-2 font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">{{ __('Filter, sort and calculate') }}</button>
    </div>

    <div wire:ignore wire:key="writing-editor" x-show="mode !== 'markdown'" class="mt-4">
        @include('pages.partials.editor-bubble')
        <div x-ref="editor" class="editor-bare"><p x-show="mode === 'loading'" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Loading editor …') }}</p></div>
    </div>
    <p x-show="uploadStatus" x-cloak x-text="uploadStatus" class="mt-1 text-xs text-gray-500 dark:text-gray-400" role="status"></p>
    <p x-show="hasUnsupportedContent && mode === 'markdown'" x-cloak class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-300">{{ __('This page contains HTML that the editor cannot show, so it opens as Markdown to keep it intact.') }}</p>
    <textarea x-show="mode === 'markdown'" x-cloak wire:model="body" x-on:input="scheduleAutosave()" rows="18" aria-label="{{ __('Content') }}" class="mt-3 block w-full rounded-lg border-gray-300 font-mono text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300"></textarea>

    <div class="mt-6 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
        @if ($selectedPage)
            <span class="flex items-center gap-1.5" role="group" aria-label="{{ __('Colour above the page') }}">{{ __('Colour above the page') }}
                <button type="button" wire:click="setLook('cover', '')" class="h-6 w-6 rounded-full ring-1 ring-gray-300 dark:ring-gray-600" title="{{ __('None') }}" aria-label="{{ __('None') }}">–</button>
                @foreach (PageLook::COVERS as $key => $classes)
                    <button type="button" wire:click="setLook('cover', '{{ $key }}')" aria-label="{{ __('Colour') }} {{ $loop->iteration }}" aria-pressed="{{ ($look['cover'] ?? '') === $key ? 'true' : 'false' }}" class="h-6 w-6 rounded-full {{ $classes }} {{ ($look['cover'] ?? '') === $key ? 'ring-2 ring-gray-900 ring-offset-2 dark:ring-white dark:ring-offset-gray-800' : '' }}"></button>
                @endforeach
            </span>
            <button type="button" wire:click="setLook('wide', '{{ isset($look['wide']) ? '' : '1' }}')" class="min-h-8 underline">{{ isset($look['wide']) ? __('Normal width') : __('Full width') }}</button>
        @endif
        <button type="button" x-on:click="openDetails()" class="min-h-8 underline">{{ __('Parent page, tags and who sees it') }}</button>
        <button type="button" x-show="mode !== 'loading'" x-on:click="toggleMode()" class="min-h-8 underline"><span x-show="mode === 'rich'">{{ __('Edit as Markdown') }}</span><span x-show="mode === 'markdown'" x-cloak>{{ __('Back to editor') }}</span></button>
        <p class="w-full">{{ __('Type “/” for blocks, “[[” for pages, “@” for people, tasks and days. Hover over a block and pull ⠿ to move it, or tap it for more.') }}</p>
    </div>
</article>
