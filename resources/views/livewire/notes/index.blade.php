<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Models\Space;
use App\Support\NoteMarkdown;
use App\Support\PageMover;
use App\Support\PageRevisions;
use App\Support\UndoDelete;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Quick notes: page-like jottings kept in the household's hidden "Notes" inbox space. Each note is
 * a real page (Item of type note), so it can be filed into the page tree with one tap.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $spaceId;

    /** New note text; the first line becomes the title, the rest the body. */
    public string $draft = '';

    public ?int $editingId = null;

    /** Title of the note being edited. */
    public string $editTitle = '';

    /** Body (Markdown) of the note being edited – bound to the rich editor (pageEditor in app.js). */
    public string $body = '';

    public function mount(): void
    {
        $this->resolveHousehold();

        // Legacy deep links (/notes?note=ID) point at a page.
        $legacy = request()->query('note');
        if (is_string($legacy) && ctype_digit($legacy)) {
            $this->redirectRoute('pages.index', ['item' => (int) $legacy], navigate: true);

            return;
        }

        $this->spaceId = Space::notesInboxFor((int) $this->householdId)->id;
    }

    public function addNote(): void
    {
        [$title, $body] = $this->split($this->draft);

        if ($title === '') {
            return;
        }

        Item::create([
            'household_id' => $this->householdId,
            'space_id' => $this->spaceId,
            'type' => Item::TYPE_NOTE,
            'visibility' => Item::VISIBILITY_SHARED,
            'title' => $title,
            'content' => ['body' => $body],
            'created_by' => Auth::id(),
            'position' => PageMover::positionForNewChild((int) $this->householdId, null),
        ]);

        $this->draft = '';
    }

    public function edit(int $id): void
    {
        $note = $this->findNote($id);
        $this->editingId = $note->id;
        $this->editTitle = $note->title;
        $this->body = (string) ($note->content['body'] ?? '');
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'editTitle', 'body');
    }

    public function saveEdit(): void
    {
        if (! $this->editingId) {
            return;
        }

        $title = Str::limit(trim($this->editTitle), 252, '');

        if ($title === '') {
            return;
        }

        $note = $this->findNote($this->editingId);
        PageRevisions::record($note, Auth::user(), $title, trim($this->body));
        $note->update(['title' => $title, 'content' => ['body' => trim($this->body)] + ($note->content ?? [])]);
        $this->cancelEdit();
    }

    /**
     * Files the note into the page tree: it leaves the inbox and becomes a top-level page.
     */
    public function fileIntoPages(int $id): void
    {
        $note = $this->findNote($id);
        $note->update(['space_id' => null, 'position' => PageMover::positionForNewChild((int) $this->householdId, null)]);

        $this->redirectRoute('pages.index', ['item' => $note->id], navigate: true);
    }

    /**
     * Takes back a filing done from a suggestion.
     */
    #[On('note-unfile')]
    public function unfile(int $id, ?int $space = null): void
    {
        $note = Item::query()->ofType(Item::TYPE_NOTE)->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->find($id) ?? abort(404);
        abort_unless($space === null || $space === $this->spaceId, 422);
        $note->update(['space_id' => $this->spaceId, 'parent_id' => null]);
    }

    #[On('note-filed')]
    public function noteFiled(): void {}

    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->findNote($id));
        $this->cancelEdit();
    }

    private function findNote(int $id): Item
    {
        return Item::query()->ofType(Item::TYPE_NOTE)->forHousehold((int) $this->householdId)->visibleTo(Auth::user())
            ->where('space_id', $this->spaceId)->findOrFail($id);
    }

    /**
     * Splits a note into a title (first non-empty line, max 255) and the remaining body.
     *
     * @return array{0: string, 1: string}
     */
    private function split(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return ['', ''];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [$text];
        $title = Str::limit(trim((string) array_shift($lines)), 252);

        return [$title, trim(implode("\n", $lines))];
    }

    public function with(): array
    {
        $notes = Item::query()->ofType(Item::TYPE_NOTE)->forHousehold((int) $this->householdId)->visibleTo(Auth::user())
            ->where('space_id', $this->spaceId)->with('tags')->latest()->get();

        $withFiles = UndoDelete::withFiles($notes);

        return [
            'notes' => $notes->map(fn (Item $note) => [
                'id' => $note->id,
                'files' => in_array($note->id, $withFiles, true),
                'title' => $note->title,
                'tags' => $note->tags->pluck('name')->sort()->values()->all(),
                'html' => trim((string) ($note->content['body'] ?? '')) !== '' ? NoteMarkdown::toHtml($note, Auth::user()) : '',
                'updated' => $note->updated_at,
            ]),
            // For the editor's [[ link autocomplete.
            'pageTitles' => $notes->pluck('title')->reject(fn (string $title) => $title === '')->unique()->values()->all(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Notes')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-6 lg:px-8">
            <nav class="flex justify-between gap-4 text-sm sm:justify-end sm:gap-6" aria-label="{{ __('More') }}">
                <a href="{{ route('pages.index') }}" wire:navigate class="py-1 text-indigo-600 hover:underline dark:text-indigo-400">{{ __('To the pages') }}</a>
                <a href="{{ route('notes.cleanup') }}" wire:navigate class="py-1 text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Tidy up') }}</a>
            </nav>

            {{-- Quick capture --}}
            <form wire:submit="addNote" class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                <label class="sr-only" for="note-draft">{{ __('New note') }}</label>
                <textarea id="note-draft" wire:model="draft" rows="3" class="block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" placeholder="{{ __('Jot something down … the first line becomes the title.') }}"></textarea>
                <div class="mt-2 flex items-center justify-between">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Notes are built like pages and can be filed into the page tree.') }}</p>
                    <x-primary-button>+ {{ __('Add note') }}</x-primary-button>
                </div>
            </form>

            {{-- Notes list --}}
            @forelse ($notes as $note)
                <x-swipe-delete tag="section" :call="$editingId === $note['id'] || $note['files'] ? null : 'delete('.$note['id'].')'" class="rounded-2xl shadow-xs" inner="bg-white p-4 dark:bg-gray-800" wire:key="note-{{ $note['id'] }}">
                    @if ($editingId === $note['id'])
                        <div x-data="pageEditor(@js([
                            'pageTitles' => $pageTitles,
                            'translations' => \App\Support\EditorTranslations::all(__('Note')),
                            'autosave' => false,
                        ]))" wire:key="note-editor-{{ $note['id'] }}">
                            <form wire:submit="saveEdit" class="space-y-2">
                                <x-text-input wire:model="editTitle" class="block w-full font-semibold" placeholder="{{ __('Title') }}" aria-label="{{ __('Title') }}" />

                                <div x-show="mode === 'rich' && isActive('table')" x-cloak class="flex flex-wrap items-center gap-x-1 gap-y-1 rounded-md bg-gray-50 px-2 py-1 text-xs dark:bg-gray-900/50" role="toolbar" aria-label="{{ __('Table') }}">
                                    <span class="me-1 text-gray-500 dark:text-gray-400">▦ {{ __('Table') }}:</span>
                                    <button type="button" x-on:click="run('addRowAfter')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">+ {{ __('Row') }}</button>
                                    <button type="button" x-on:click="run('deleteRow')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">− {{ __('Row') }}</button>
                                    <button type="button" x-on:click="run('addColumnAfter')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">+ {{ __('Column') }}</button>
                                    <button type="button" x-on:click="run('deleteColumn')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">− {{ __('Column') }}</button>
                                </div>

                                <div wire:ignore x-show="mode !== 'markdown'">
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
                                    <div x-ref="editor" class="editor-frame">
                                        <p x-show="mode === 'loading'" class="p-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Loading editor …') }}</p>
                                    </div>
                                </div>
                                <textarea x-show="mode === 'markdown'" x-cloak wire:model="body" rows="8" class="block w-full rounded-lg border-gray-300 font-mono text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"></textarea>

                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Type “/” for headings, lists, checklists and tables. Link other pages with [[ – suggestions appear as you type.') }}</p>

                                <div class="flex flex-wrap gap-2">
                                    <x-primary-button>{{ __('Save') }}</x-primary-button>
                                    <x-secondary-button type="button" wire:click="cancelEdit">{{ __('Cancel') }}</x-secondary-button>
                                    <button type="button" wire:click="delete({{ $note['id'] }})" @if ($undoQuestion = \App\Support\UndoDelete::question(\App\Models\Item::find($note['id']), __('Delete this note?'))) wire:confirm="{{ $undoQuestion }}" @endif class="ms-auto text-sm text-red-600 underline dark:text-red-400">{{ __('Delete') }}</button>
                                </div>
                            </form>
                        </div>
                    @else
                        <div class="flex items-start justify-between gap-3">
                            <h3 class="min-w-0 font-semibold text-gray-900 dark:text-gray-100">{{ $note['title'] }}</h3>
                            <div class="flex shrink-0 gap-1">
                                <button type="button" wire:click="edit({{ $note['id'] }})" class="text-gray-500 dark:text-gray-400 hover:text-indigo-600" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="h-5 w-5" /></button>
                                <button type="button" wire:click="fileIntoPages({{ $note['id'] }})" wire:confirm="{{ __('File this note into the pages?') }}" class="text-gray-500 dark:text-gray-400 hover:text-indigo-600" title="{{ __('File into pages') }}" aria-label="{{ __('File into pages') }}">📄→</button>
                            </div>
                        </div>
                        @if ($note['html'] !== '')
                            <div class="prose prose-sm mt-2 max-w-none dark:prose-invert">{!! $note['html'] !!}</div>
                        @endif
                        @if ($note['tags'] !== [])<p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ collect($note['tags'])->map(fn ($tag) => '#'.$tag)->implode(' ') }}</p>@endif
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $note['updated']?->diffForHumans() }}</p>
                        <livewire:notes.suggestions :note-id="$note['id']" lazy :key="'suggest-'.$note['id'].'-'.$note['updated']?->timestamp" />
                    @endif
                </x-swipe-delete>
            @empty
                <p class="rounded-2xl bg-white p-8 text-center text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('No notes yet – jot your first one above.') }}</p>
            @endforelse
        </div>
    </div>
</div>
