@props(['pageTitles', 'label'])
{{-- The page editor for `body` of a component with insertableLists(), listMarkdown() and storeAttachment(). --}}
<div
    x-data="pageEditor(@js([
        'pageTitles' => $pageTitles,
        'translations' => \App\Support\EditorTranslations::all($label),
    ]))"
    {{ $attributes }}
>
    <div class="mb-1 flex justify-end">
        <button type="button" x-show="mode === 'rich'" x-on:click="openListPicker()" class="me-3 text-xs text-gray-500 dark:text-gray-400 underline">📋 {{ __('Insert list') }}</button>
        <button type="button" x-show="mode !== 'loading'" x-on:click="pickFile()" class="text-xs text-gray-500 dark:text-gray-400 underline">📎 {{ __('Image or file') }}</button>
        <input type="file" x-ref="file" class="hidden" x-on:change="uploadFiles($event.target.files); $event.target.value = ''" accept=".{{ implode(',.', \App\Models\Attachment::EXTENSIONS) }}" />
        <x-editor-list-picker />
    </div>
    <div wire:ignore x-show="mode !== 'markdown'">
        <div x-ref="bubble" class="editor-bubble" style="visibility: hidden" role="toolbar" aria-label="{{ __('Formatting') }}">
            <button type="button" x-on:click="run('toggleBold')" :class="isActive('bold') && 'is-active'" title="{{ __('Bold') }}"><strong>B</strong></button>
            <button type="button" x-on:click="run('toggleItalic')" :class="isActive('italic') && 'is-active'" title="{{ __('Italic') }}"><em>I</em></button>
            <button type="button" x-on:click="run('toggleStrike')" :class="isActive('strike') && 'is-active'" title="{{ __('Strikethrough') }}"><s>S</s></button>
            <button type="button" x-on:click="setLink()" :class="isActive('link') && 'is-active'" title="{{ __('Link') }}">🔗</button>
            <button type="button" x-on:click="run('toggleTaskList')" :class="isActive('taskList') && 'is-active'" title="{{ __('Checklist') }}">☐</button>
        </div>
        <div x-ref="editor" class="editor-frame">
            <p x-show="mode === 'loading'" class="p-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Loading editor …') }}</p>
        </div>
    </div>
    <p x-show="uploadStatus" x-cloak x-text="uploadStatus" class="mt-1 text-xs text-gray-500 dark:text-gray-400" role="status"></p>
    <textarea x-show="mode === 'markdown'" x-cloak wire:model="body" rows="10" class="block w-full font-mono text-sm border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 rounded-md shadow-xs" aria-label="{{ $label }}"></textarea>
</div>
