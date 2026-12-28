{{-- The toolbar over chosen text, inside x-data="pageEditor". --}}
<div x-ref="bubble" class="editor-bubble" style="visibility: hidden" role="toolbar" aria-label="{{ __('Formatting') }}">
    <button type="button" x-on:click="run('toggleBold')" :class="isActive('bold') && 'is-active'" title="{{ __('Bold') }}"><strong>B</strong></button>
    <button type="button" x-on:click="run('toggleItalic')" :class="isActive('italic') && 'is-active'" title="{{ __('Italic') }}"><em>I</em></button>
    <button type="button" x-on:click="run('toggleStrike')" :class="isActive('strike') && 'is-active'" title="{{ __('Strikethrough') }}"><s>S</s></button>
    <button type="button" x-on:click="run('toggleMark', 'highlight')" :class="isActive('highlight') && 'is-active'" title="{{ __('Highlight') }}"><mark class="rounded-sm bg-yellow-200 px-0.5 text-inherit dark:bg-yellow-500/40">A</mark></button>
    <button type="button" x-on:click="run('toggleCode')" :class="isActive('code') && 'is-active'" title="{{ __('Code') }}"><code>&lt;/&gt;</code></button>
    <button type="button" x-on:click="setLink()" :class="isActive('link') && 'is-active'" title="{{ __('Link') }}">🔗</button>
    <span class="editor-bubble-divider" aria-hidden="true"></span>
    <button type="button" x-on:click="run('toggleHeading', { level: 1 })" :class="isActive('heading', { level: 1 }) && 'is-active'" title="{{ __('Heading 1') }}">H1</button>
    <button type="button" x-on:click="run('toggleHeading', { level: 2 })" :class="isActive('heading', { level: 2 }) && 'is-active'" title="{{ __('Heading 2') }}">H2</button>
    <button type="button" x-on:click="run('toggleHeading', { level: 3 })" :class="isActive('heading', { level: 3 }) && 'is-active'" title="{{ __('Heading 3') }}">H3</button>
    <button type="button" x-on:click="run('toggleTaskList')" :class="isActive('taskList') && 'is-active'" title="{{ __('Checklist') }}">☐</button>
    <span class="editor-bubble-divider" aria-hidden="true"></span>
    @foreach (['gray','red','orange','yellow','green','blue','purple','pink'] as $tc)
        <button type="button" x-on:click="setTextColor('{{ $tc }}')" class="tc-swatch tc-{{ $tc }}" title="{{ __('Text colour') }}">A</button>
    @endforeach
    <button type="button" x-on:click="setTextColor('')" title="{{ __('Remove colour') }}">A̶</button>
    <span class="editor-bubble-divider" aria-hidden="true"></span>
    <button type="button" x-on:click="setTextSize('small')" class="text-xs" title="{{ __('Small text') }}">A</button>
    <button type="button" x-on:click="setTextSize('large')" class="text-lg" title="{{ __('Large text') }}">A</button>
    <button type="button" x-on:click="setTextSize('xl')" class="text-2xl leading-none" title="{{ __('Extra large text') }}">A</button>
    <button type="button" x-on:click="setTextSize('')" title="{{ __('Reset size') }}">A↺</button>
</div>
