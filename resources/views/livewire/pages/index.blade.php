<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\ProvidesLinkTargets;
use App\Livewire\Concerns\StoresAttachments;
use App\Livewire\Concerns\SuggestsTags;
use App\Models\Attachment;
use App\Models\Item;
use App\Models\PageRevision;
use App\Models\ShoppingList;
use App\Models\Space;
use App\Models\Tag;
use App\Support\Editing\OverwriteGuard;
use App\Support\BrainAi;
use App\Support\ConvertsToTask;
use App\Support\NoteMarkdown;
use App\Support\PageBookmarks;
use App\Support\PageLook;
use App\Support\PageMover;
use App\Support\PageRevisions;
use App\Support\Editing\EditingNow;
use App\Support\Editing\TextMerge;
use App\Support\Pages\NoteTables;
use App\Support\PageTemplates;
use App\Support\PageTree;
use App\Support\ShoppingLists;
use App\Support\TaskPages;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    /**
     * A task changed in the task window (tasks.quick-sheet): render again.
     */
    /** Title and text the browser started from, to join them with what others write meanwhile. */
    public string $knownBody = '';

    public string $knownTitle = '';

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}
    use ProvidesLinkTargets;
    use StoresAttachments;
    use SuggestsTags;
    use WithFileUploads;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $tag = '';

    /** Overview filter: only pages of this space. */
    #[Url(except: '')]
    public string $space = '';

    /**
     * The open page (/pages/{item}); null shows the overview of all pages.
     */
    #[Locked]
    public ?int $selectedId = null;

    public bool $showForm = false;

    public ?int $editingId = null;

    /** Writing right on the page: title and text save themselves, a new page with its first words. */
    public bool $writing = false;

    public string $title = '';

    public string $icon = '';

    public ?int $parentId = null;

    public string $body = '';

    public string $tagsInput = '';

    public bool $isPrivate = false;

    public ?int $spaceId = null;

    /** Quick add on the open page: a new task linked to it. */
    public string $newTask = '';

    /**
     * AI tag suggestions for the open form, added with one click.
     *
     * @var array<int, string>
     */
    public array $tagSuggestions = [];

    /**
     * File picked, dropped or pasted into the editor (see storeAttachment).
     */
    public $attachmentUpload = null;

    /**
     * Also reached via ?create=1&parent=ID&private=1 (sidebar "+") and
     * ?new=Title (wiki link to a page that does not exist yet).
     */
    /**
     * Packing lists, checklists and shopping lists for the editor's "Insert list".
     *
     * @return list<array{key: string, group: string, icon: string, name: string, count: int, live: bool}>
     */
    public function insertableLists(): array
    {
        return \App\Support\InsertableLists::options(Auth::user(), (int) $this->householdId, withNewDatabase: true, exceptPageId: $this->editingId);
    }

    /**
     * Creates a new collection (database) from a page and returns its live embed as Markdown, so
     * the editor can drop it in at the cursor. The collection follows the page's privacy; it is
     * configured and filled on its own page (the embed links there).
     */
    public function createDatabase(string $template): string
    {
        $templates = \App\Support\InsertableLists::databaseTemplates();
        abort_unless(isset($templates[$template]), 404);

        $collection = \App\Models\Collection::create([
            'household_id' => $this->householdId,
            'name' => $template === 'blank' ? __('New database') : $templates[$template]['label'],
            'icon' => $templates[$template]['icon'],
            'visibility' => $this->isPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'created_by' => Auth::id(),
        ]);

        \App\Support\CollectionTemplates::apply($collection, $template);

        return ':::embed {type="collection" collection="'.$collection->id.'"} :::';
    }

    /**
     * A list as Markdown for the editor; a shopping list optionally as a live block.
     */
    public function listMarkdown(string $key, bool $live = false): string
    {
        $markdown = \App\Support\InsertableLists::markdown(Auth::user(), (int) $this->householdId, mb_substr($key, 0, 60), $live);
        abort_if($markdown === null, 404);

        return $markdown;
    }

    public function mount(?int $item = null): void
    {
        $this->resolveHousehold();

        if ($item !== null) {
            $page = $this->findVisibleItem(Item::TYPE_NOTE, $item);
            $this->selectedId = $page->id;
            PageBookmarks::recordVisit($page, Auth::user());

            if (request()->query('edit') === '1') {
                $this->edit($this->selectedId);
            }
        }

        $newTitle = request()->query('new');
        $newTitle = is_string($newTitle) ? trim($newTitle) : '';

        if ($newTitle !== '' || request()->query('create') === '1') {
            $parent = request()->query('parent');

            if (is_string($parent) && ctype_digit($parent)) {
                $this->createChild((int) $parent);
            } else {
                $this->create();
                $this->isPrivate = request()->query('private') === '1';
                $space = request()->query('space');
                $this->spaceId = is_string($space) && ctype_digit($space) ? $this->findSpace((int) $space)?->id : null;
            }

            $this->title = mb_substr($newTitle, 0, 255);
            $this->showForm = false;
            $this->writing = true;
        }
    }

    /** A blank page to write on; nothing is saved before the first words. */
    public function compose(): void
    {
        $this->create();
        $this->selectedId = null;
        $this->showForm = false;
        $this->writing = true;
    }

    /** Tapped into the text of the open page. */
    public function write(): void
    {
        $this->edit((int) $this->selectedId);
        $this->showForm = false;
        $this->writing = true;
    }

    /**
     * Back to reading; what was typed last comes along.
     */
    public function finishWriting(string $title, string $body): void
    {
        abort_unless($this->writing, 422);
        $this->autosave($title, $body);
        $id = $this->editingId;

        if ($id !== null) {
            EditingNow::leave($this->findVisibleItem(Item::TYPE_NOTE, $id), Auth::user());
        }

        $this->resetForm();
        $this->dispatch('navigation-changed');

        if ($id === null) {
            $this->redirectRoute('pages.index', navigate: true);
        }
    }

    /** Back to reading, and the table the cursor was in becomes a collection (one call: the editor is gone afterwards). */
    public function finishWithCollection(string $title, string $body, int $index, int $count): void
    {
        $this->finishWriting($title, $body);

        if ($this->selectedId !== null) {
            $this->tableToCollection($index, '', $count);
        }
    }

    /** What the page belongs to and who sees it, in the form. */
    public function showDetails(string $title, string $body): void
    {
        abort_unless($this->writing, 422);
        $this->autosave($title, $body);

        if ($this->editingId !== null) {
            $this->edit($this->editingId);
        } else {
            $this->writing = false;
            $this->showForm = true;
        }
    }

    /**
     * A new page below this one while writing: from "[[Name", "/" or a block that grew too long.
     *
     * @return array{title: string}|null
     */
    public function addSubpage(string $title, string $body = ''): ?array
    {
        $title = mb_substr(trim($title), 0, 255);
        $parent = $this->editingId === null ? null : $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId);

        if ($title === '' || mb_strlen($body) > 100000 || ! $this->writing) {
            return null;
        }

        // Links find a page by its name, so the name must be its own.
        $taken = $this->visibleItems(Item::TYPE_NOTE)->where('title', 'like', addcslashes($title, '%_\\').'%')->pluck('title')->map(fn ($name): string => mb_strtolower((string) $name))->all();
        $name = $title;

        for ($number = 2; in_array(mb_strtolower($name), $taken, true); $number++) {
            $name = mb_substr($title, 0, 245).' '.$number;
        }

        $page = Item::create([
            'household_id' => $this->householdId, 'type' => Item::TYPE_NOTE, 'title' => $name, 'parent_id' => $parent?->id, 'space_id' => $parent?->space_id, 'created_by' => Auth::id(),
            'visibility' => $parent !== null ? $parent->visibility : ($this->isPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED),
            'position' => PageMover::positionForNewChild((int) $this->householdId, $parent?->id), 'content' => ['body' => $body],
        ]);
        Attachment::attachReferencedTo($page, Auth::user());
        $this->dispatch('navigation-changed');
        $this->skipRender();

        return ['title' => $name];
    }

    /**
     * How the page looks: a colour above it and the full width.
     */
    public function setLook(string $key, string $value): void
    {
        PageLook::set($this->findVisibleItem(Item::TYPE_NOTE, (int) ($this->editingId ?? $this->selectedId)), $key, $value);
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public bool $showTemplates = false;

    /**
     * New page from a template: a built-in one ("meeting") or a page tagged #vorlage ("page:12").
     */
    public function createFromTemplate(string $key): void
    {
        $start = PageTemplates::start($key, Auth::user(), (int) $this->householdId) ?? abort(404);
        $this->create();
        ['title' => $this->title, 'icon' => $this->icon, 'body' => $this->body] = $start;
        $this->tagsInput = implode(', ', $start['tags']);
        $this->showTemplates = false;
        $this->showForm = false;
        $this->writing = true;
        $this->startPage($this->title, $this->body);
    }

    public function saveAsTemplate(int $id): void
    {
        PageTemplates::saveFrom($this->findVisibleItem(Item::TYPE_NOTE, $id), Auth::user());
        $this->dispatch('navigation-changed');
        $this->dispatch('toast', message: __('Saved as a template. You find it under “Templates” in the overview of the pages.'));
    }

    /** The page stays, it is only no template any more. */
    public function removeTemplate(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        $page->syncTagNames($page->tags->pluck('name')->reject(fn ($name) => in_array($name, PageTemplates::TAGS, true))->all());
        $this->dispatch('toast', message: __('It is an ordinary page again.'));
    }

    /**
     * New subpage; it starts with the parent's visibility.
     */
    public function createChild(int $parentId): void
    {
        $parent = $this->findVisibleItem(Item::TYPE_NOTE, $parentId);

        $this->create();
        $this->parentId = $parent->id;
        $this->isPrivate = $parent->isPrivate();
        $this->spaceId = $parent->space_id;
    }

    private function findSpace(?int $id): ?Space
    {
        return $id ? Space::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($id) : null;
    }

    /**
     * Saves title and text of an existing page in the background while typing – the full save
     * (parent, space, tags, visibility) stays with the button.
     *
     * @return string time of the save (H:i), empty if nothing was saved
     */
    public function autosave(string $title, string $body): string
    {
        if (mb_strlen($body) > 100000 || (! $this->writing && (! $this->editingId || trim($title) === ''))) {
            return '';
        }

        if (! $this->editingId) {
            return $this->startPage(trim($title), $body);
        }

        $this->storeText($title, $body);

        return now()->format('H:i');
    }

    /**
     * Title and text of the open page, put together with what someone else wrote meanwhile.
     */
    private function storeText(string $title, string $body): Item
    {
        $title = trim($title) === '' ? __('Untitled') : mb_substr(trim($title), 0, 255);
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->editingId);
        $text = mb_substr(TextMerge::merge($this->knownBody, $body, $page->body()), 0, 100000);
        // Only a title changed here replaces the other one's.
        [$shown, $title] = [$title, $title === $this->knownTitle ? (string) $page->title : $title];
        PageRevisions::record($page, Auth::user(), $title, $text);
        $page->update(['title' => $title, 'content' => ['body' => $text] + ($page->content ?? [])]);
        Attachment::attachReferencedTo($page, Auth::user());
        // The browser still shows its own title and text: that is what the next change starts from.
        [$this->knownTitle, $this->knownBody] = [$shown, $body];

        return $page;
    }

    /**
     * While writing, every few seconds: saves what is new here, brings what others wrote, and says who they are.
     *
     * @return array{body: string, title: string, names: list<string>, at: string}|null
     */
    #[Renderless]
    public function together(string $title, string $body): ?array
    {
        if ($this->editingId === null || mb_strlen($body) > 100000) {
            return null;
        }

        $page = $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId);

        if ($body !== $this->knownBody || (trim($title) !== '' && trim($title) !== $this->knownTitle)) {
            $page = $this->storeText($title, $body);
        }

        return ['body' => $page->body(), 'title' => (string) $page->title, 'names' => EditingNow::with($page, Auth::user()), 'at' => now()->format('H:i')];
    }

    /** The browser shows the joined text now. */
    #[Renderless]
    public function shown(string $title, string $body): void
    {
        [$this->knownTitle, $this->knownBody] = [$title, $body];
    }

    /** The first words of a new page: from now on it exists. */
    private function startPage(string $title, string $body): string
    {
        if ($title === '' && trim($body) === '') {
            return '';
        }

        $parentId = $this->parentIsAllowed($this->parentId) ? $this->parentId : null;
        $page = Item::create([
            'household_id' => $this->householdId, 'type' => Item::TYPE_NOTE, 'title' => mb_substr($title === '' ? __('Untitled') : $title, 0, 255), 'icon' => mb_substr(trim($this->icon), 0, 16) ?: null,
            'parent_id' => $parentId, 'space_id' => $this->findSpace($this->spaceId)?->id, 'content' => ['body' => $body], 'created_by' => Auth::id(),
            'visibility' => $this->isPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED, 'position' => PageMover::positionForNewChild((int) $this->householdId, $parentId),
        ]);
        $page->syncTagNames(explode(',', $this->tagsInput));
        Attachment::attachReferencedTo($page, Auth::user());
        $this->editingId = $this->selectedId = $page->id;
        [$this->knownTitle, $this->knownBody] = [(string) $page->title, $page->body()];
        $this->dispatch('navigation-changed');
        $this->js("history.replaceState(history.state, '', ".json_encode(route('pages.index', ['item' => $page->id])).')');

        return now()->format('H:i');
    }

    public function setIcon(string $icon): void
    {
        $this->icon = mb_substr(trim($icon), 0, 16);

        if ($this->editingId !== null) {
            $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId)->update(['icon' => $this->icon ?: null]);
            $this->dispatch('navigation-changed');
        }
    }

    public function save(): void
    {
        $validated = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:16'],
            'parentId' => ['nullable', 'integer'],
            'body' => ['nullable', 'string', 'max:100000'],
            'tagsInput' => ['nullable', 'string', 'max:1000'],
            'spaceId' => ['nullable', 'integer'],
        ]);

        if (! $this->parentIsAllowed($validated['parentId'] ?? null)) {
            $this->addError('parentId', __('This page cannot be moved there.'));

            return;
        }

        $attributes = [
            'title' => $validated['title'],
            'icon' => trim((string) ($validated['icon'] ?? '')) ?: null,
            'parent_id' => $validated['parentId'] ?? null,
            'content' => ['body' => $validated['body'] ?? ''] + ($this->editingId ? $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId)->content ?? [] : []),
            'space_id' => $this->findSpace($validated['spaceId'] ?? null)?->id,
        ];
        $visibility = $this->isPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;

        if ($this->editingId) {
            $page = $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId);
            $attributes['content']['body'] = mb_substr(TextMerge::merge($this->knownBody, $attributes['content']['body'], $page->body()), 0, 100000);
            $attributes['title'] = $attributes['title'] === $this->knownTitle ? (string) $page->title : $attributes['title'];

            if ($page->visibilityCanBeChangedBy(Auth::user())) {
                $attributes['visibility'] = $visibility;
            }

            PageRevisions::record($page, Auth::user(), $attributes['title'], $attributes['content']['body']);

            if ($page->parent_id !== $attributes['parent_id']) {
                $attributes['position'] = PageMover::positionForNewChild((int) $this->householdId, $attributes['parent_id']);
            }

            $page->update($attributes);
        } else {
            $page = Item::create($attributes + [
                'position' => PageMover::positionForNewChild((int) $this->householdId, $attributes['parent_id']),
                'household_id' => $this->householdId,
                'type' => Item::TYPE_NOTE,
                'visibility' => $visibility,
                'created_by' => Auth::id(),
            ]);
        }

        $page->syncTagNames(explode(',', $this->tagsInput));
        Attachment::attachReferencedTo($page, Auth::user());

        // A full navigation also refreshes the page tree in the sidebar.
        $this->redirectRoute('pages.index', ['item' => $page->id], navigate: true);
    }

    /**
     * @return array{markdown: string, url: string, name: string, isImage: bool}
     */
    public function storeAttachment(): array
    {
        return $this->storeAttachmentFor($this->editingId ? $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId) : null);
    }

    private function parentIsAllowed(?int $parentId): bool
    {
        $page = $this->editingId ? $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId) : null;

        return PageMover::parentIsAllowed($page, $parentId, Auth::user(), (int) $this->householdId);
    }

    public function toggleFavorite(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        $isFavorite = PageBookmarks::toggleFavorite($page, Auth::user());
        $this->dispatch('toast', message: $isFavorite ? __('Added to favourites.') : __('Removed from favourites.'));
    }

    public function createPublicLink(): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);

        if (! $page->public_token) {
            $page->forceFill(['public_token' => \Illuminate\Support\Str::random(40)])->save();
        }
    }

    /**
     * Validity of the public link in days from now; empty = unlimited.
     */
    public function setPublicLinkExpiry(string $days = ''): void
    {
        abort_unless(in_array($days, ['', '7', '30', '90'], true), 422);
        $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId)
            ->forceFill(['public_expires_at' => $days === '' ? null : now()->addDays((int) $days)])->save();
    }

    public function revokePublicLink(): void
    {
        $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId)
            ->forceFill(['public_token' => null, 'public_expires_at' => null])->save();
        $this->dispatch('toast', message: __('The public link no longer works.'));
    }

    /** Page whose version history is shown. */
    public ?int $historyFor = null;

    public function showHistory(int $id): void
    {
        $this->historyFor = $this->historyFor === $id ? null : $this->findVisibleItem(Item::TYPE_NOTE, $id)->id;
    }

    public function restoreRevision(int $revisionId): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->historyFor);
        PageRevisions::restore($page, PageRevision::where('item_id', $page->id)->findOrFail($revisionId), Auth::user());
        $this->historyFor = null;
        $this->dispatch('toast', message: __('The earlier version is back.'));
    }

    public function edit(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);

        $this->resetForm();
        $this->editingId = $page->id;
        $this->title = $this->knownTitle = $page->title;
        $this->icon = (string) $page->icon;
        $this->parentId = $page->parent_id;
        $this->body = $this->knownBody = $page->body();
        $this->tagsInput = $page->tags->sortBy('name')->pluck('name')->implode(', ');
        $this->isPrivate = $page->isPrivate();
        OverwriteGuard::openedList($this->getId(), $page, 'tags', $page->tags->pluck('name')->all());
        $this->spaceId = $page->space_id;
        $this->showForm = true;
    }

    public function renamePage(int $id, string $title): void
    {
        $title = mb_substr(trim($title), 0, 255);

        if ($title === '') {
            return;
        }

        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        PageRevisions::record($page, Auth::user(), $title, $page->body());
        $page->update(['title' => $title]);
        // The page tree in the sidebar shows the title, too.
        $this->js('Livewire.navigate(window.location.href)');
    }

    public function movePageToSpace(int $id, string $space): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        $page->update(['space_id' => ctype_digit($space) ? ($this->findSpace((int) $space)->id ?? abort(404)) : null]);
        $this->dispatch('toast', message: __('Changes saved'));
    }

    public function delete(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        $parentId = $page->parent_id;

        $this->deleteWithUndo($page, __('Deleted: :title', ['title' => $page->title]), leaving: true);

        $parentStillVisible = $parentId && $this->visibleItems(Item::TYPE_NOTE)->whereKey($parentId)->exists();

        $this->redirectRoute('pages.index', $parentStillVisible ? ['item' => $parentId] : [], navigate: true);
    }

    /**
     * Turns the page into an open task: its text becomes the task's notes, see
     * App\Support\ConvertsToTask. Refused while it still has subpages — they would be left
     * pointing at an item that is no longer a page.
     */
    public function convertToTask(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);

        if ($this->visibleItems(Item::TYPE_NOTE)->where('parent_id', $page->id)->exists()) {
            $this->dispatch('toast', message: __('This page still has subpages – move or delete them first.'));

            return;
        }

        $parentId = $page->parent_id;
        $title = $page->title;
        ConvertsToTask::convert($page);

        $this->dispatch('toast', message: __(':name is now a task.', ['name' => $title]));
        $parentStillVisible = $parentId && $this->visibleItems(Item::TYPE_NOTE)->whereKey($parentId)->exists();
        $this->redirectRoute('pages.index', $parentStillVisible ? ['item' => $parentId] : [], navigate: true);
    }

    /**
     * Adds the page to the household's shopping list (its title only — the text stays on the
     * page) and keeps the page as-is, unlike convertToTask().
     */
    public function addPageToShoppingList(int $id): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $id);
        $entries = ShoppingLists::addFromText(\App\Support\Shopping\MyLists::standard(Auth::user(), (int) $this->householdId), $page->title, Auth::id());

        if ($entries === []) {
            return;
        }

        $this->dispatch('toast', message: trans_choice(':count entry added to the shopping list.|:count entries added to the shopping list.', count($entries)));
    }

    /**
     * Ticks or unticks the n-th checklist item of the open page (read view).
     */
    public function toggleTask(int $index): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);
        $body = NoteMarkdown::toggleTask($page->body(), $index);

        if ($body !== null) {
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);
        }
    }

    /**
     * "@tomorrow" in the editor: a task on that day that leads back to the page.
     *
     * @return array{title: string, url: string}
     */
    public function remindFromPage(string $date): array
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, $this->editingId ?? abort(422));
        $day = rescue(fn () => \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $date), null, false) ?? abort(422);
        $task = \App\Support\QuickCapture::task(Auth::user(), (int) $this->householdId, __('Page'), $day->toDateString()) ?? abort(422);
        // Set afterwards, so that words in the title of the page are not taken for a date or a person.
        $task->forceFill(['title' => __('Think of “:page”', ['page' => \Illuminate\Support\Str::limit((string) $page->title, 200)]), 'space_id' => $page->space_id, 'visibility' => $page->visibility])->save();
        \App\Support\Links::addManual(\App\Support\Links::ITEM, $page->id, \App\Support\Links::ITEM, $task->id, (int) $this->householdId, Auth::id());

        return ['title' => $day->translatedFormat('j. M Y'), 'url' => route('items.show', $task)];
    }

    /**
     * Makes the n-th plain table of the open page a collection in the same place. $key says which
     * table was seen; right after writing it is $count, how many tables there were.
     */
    public function tableToCollection(int $index, string $key = '', int $count = 0): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);
        $tables = NoteTables::find($page->body());
        $table = $tables[$index] ?? null;

        if ($table === null || ($key !== '' ? $table['key'] !== $key : count($tables) !== $count)) {
            $this->dispatch('toast', message: __('The page has changed meanwhile. Please try again.'));

            return;
        }

        NoteTables::convert($page, $table, Auth::user());
        $this->dispatch('navigation-changed');
        $this->dispatch('toast', message: __('You can now filter, sort and calculate. The earlier table is under “Versions”.'));
    }

    /**
     * A collection in the page is shown in another way: the page keeps it for everybody.
     */
    #[On('embed-view-chosen')]
    public function rememberEmbeddedView(int $index, int $collection, string $view, string $mode): void
    {
        if ($this->selectedId === null || $this->showForm || $this->writing) {
            return;
        }

        $page = $this->findVisibleItem(Item::TYPE_NOTE, $this->selectedId);
        $body = NoteMarkdown::changeCollectionEmbed($page->body(), $index, $collection, $view, $mode);

        if ($body !== null && $body !== $page->body()) {
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);
        }
    }

    /**
     * Makes a checklist item a real task: due date ("//15.10.") and person ("@Anna") are taken over,
     * the task is linked to the page and the item gets a link to it.
     */
    public function checklistToTask(int $index): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);
        $item = NoteMarkdown::taskLine($page->body(), $index) ?? abort(404);

        if (preg_match(NoteMarkdown::TASK_LINK_PATTERN, $item['text'])) {
            $this->dispatch('toast', message: __('This item is already a task.'));

            return;
        }

        $text = (string) preg_replace_callback(NoteMarkdown::DUE_PATTERN, fn (array $match) => NoteMarkdown::parseDue($match[1])?->format('d.m.Y') ?? $match[1], $item['text']);
        $task = TaskPages::createOnPage($page, Auth::user(), mb_substr(trim($text), 0, 500));

        if (! $task) {
            return;
        }

        if ($item['done']) {
            $task->update(['done' => true]);
        }

        $body = NoteMarkdown::appendToTask($page->body(), $index, '{task:'.$task->id.'}');

        if ($body !== null) {
            PageRevisions::record($page, Auth::user(), (string) $page->title, $body);
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);
        }

        $this->dispatch('toast', message: __('Task created and linked.'));
    }

    /**
     * Adds a checklist item to the household's shopping list and ticks it off on the page
     * (there is nothing to link back to, unlike checklistToTask() — a shopping entry is bought
     * and removed, not kept in sync with the page).
     */
    public function checklistToShopping(int $index): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);
        $item = NoteMarkdown::taskLine($page->body(), $index) ?? abort(404);

        if (preg_match(NoteMarkdown::TASK_LINK_PATTERN, $item['text'])) {
            $this->dispatch('toast', message: __('This item is already a task.'));

            return;
        }

        $text = (string) preg_replace(NoteMarkdown::DUE_PATTERN, '', $item['text']);
        $text = (string) preg_replace(NoteMarkdown::PERSON_PATTERN, '', $text);
        $entries = ShoppingLists::addFromText(\App\Support\Shopping\MyLists::standard(Auth::user(), (int) $this->householdId), trim($text), Auth::id());

        if ($entries === []) {
            return;
        }

        if (! $item['done'] && ($body = NoteMarkdown::toggleTask($page->body(), $index))) {
            PageRevisions::record($page, Auth::user(), (string) $page->title, $body);
            $page->update(['content' => ['body' => $body] + ($page->content ?? [])]);
        }

        $this->dispatch('toast', message: trans_choice(':count entry added to the shopping list.|:count entries added to the shopping list.', count($entries)));
    }

    /**
     * Creates a task right on the open page; it is linked to the page and lands in its space.
     */
    public function addPageTask(): void
    {
        $this->validate(['newTask' => ['required', 'string', 'max:500']]);
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);

        TaskPages::createOnPage($page, Auth::user(), $this->newTask);
        $this->reset('newTask');
    }

    /**
     * Ticks a task linked to the open page.
     */
    public function togglePageTask(int $taskId): void
    {
        $page = $this->findVisibleItem(Item::TYPE_NOTE, (int) $this->selectedId);
        $task = TaskPages::tasksOf($page, Auth::user())->firstWhere('id', $taskId);

        $task?->update(['done' => ! $task->done]);
    }

    public function filterBySpace(string $id): void
    {
        $this->space = $this->space === $id ? '' : $id;
    }

    public function cancelEdit(): void
    {
        $this->resetForm();
    }

    public function filterByTag(string $name): void
    {
        $this->tag = $this->tag === $name ? '' : $name;
    }

    public function suggestTags(): void
    {
        $this->tagSuggestions = $this->tagSuggestionsFor($this->title, $this->body, explode(',', $this->tagsInput));
    }

    public function addSuggestedTag(string $name): void
    {
        $tags = array_filter(array_map('trim', explode(',', $this->tagsInput)));
        $tags[] = $name;
        $this->tagsInput = implode(', ', array_unique($tags));
        $this->tagSuggestions = array_values(array_diff($this->tagSuggestions, [$name]));
    }

    private function resetForm(): void
    {
        $this->reset(['title', 'icon', 'parentId', 'body', 'tagsInput', 'isPrivate', 'spaceId', 'editingId', 'showForm', 'writing', 'tagSuggestions', 'knownBody', 'knownTitle']);
        $this->resetValidation();
    }

    public function with(): array
    {
        $tree = new PageTree(
            $this->visibleItems(Item::TYPE_NOTE)->get(['id', 'parent_id', 'title', 'icon', 'visibility', 'created_by', 'position'])
        );

        $data = [
            'selectedPage' => null,
            'parentOptions' => [],
            'pageTitles' => [],
            'canChangeVisibility' => true,
            'aiAvailable' => BrainAi::isConfigured(),
            'spaces' => Space::query()->visibleTo(Auth::user(), (int) $this->householdId)->get()->keyBy('id'),
            'favoritePages' => PageBookmarks::favorites(Auth::user(), (int) $this->householdId),
            'recentPages' => PageBookmarks::recent(Auth::user(), (int) $this->householdId, excludeId: $this->selectedId),
            'favoriteIds' => PageBookmarks::favoriteIds(Auth::user()),
        ];

        if ($this->showForm || $this->writing) {
            $excludedIds = $this->editingId ? [$this->editingId, ...$tree->descendantIds($this->editingId)] : [];

            $data['parentOptions'] = array_values(array_filter(
                $tree->flatten(),
                fn (array $row) => ! in_array($row['page']->id, $excludedIds, true),
            ));
            // For the [[ autocomplete in the editor.
            $data['pageTitles'] = collect($tree->flatten())
                ->map(fn (array $row) => $row['page']->title)
                ->reject(fn (string $title) => $this->editingId && $title === $tree->find($this->editingId)?->title)
                ->unique()
                ->values()
                ->all();
            $data['canChangeVisibility'] = ! $this->editingId
                || (bool) $this->visibleItems(Item::TYPE_NOTE)->find($this->editingId)?->visibilityCanBeChangedBy(Auth::user());
        }

        if ($this->selectedId) {
            $page = $this->visibleItems(Item::TYPE_NOTE)->with('tags', 'creator', 'shareGroups')->find($this->selectedId);

            return [
                'selectedPage' => $page,
                'breadcrumbs' => $page ? $tree->ancestors($page->id) : [],
                'subpages' => $page ? $tree->children($page->id) : [],
                'subtables' => $page ? \App\Models\Collection::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereNull('system_key')->where('parent_id', $page->id)->orderBy('position')->orderBy('name')->get() : collect(),
                'pageParts' => $page && ! $this->writing ? NoteMarkdown::parts($page, Auth::user()) : [],
                'pageTasks' => $page ? TaskPages::tasksOf($page, Auth::user()) : collect(),
            ] + $data;
        }

        return $data + [
            'pages' => $this->visibleItems(Item::TYPE_NOTE)
                ->with('tags')
                ->when($this->search !== '', fn ($query) => $query->matching($this->search))
                ->when($this->tag !== '', fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->where('name', $this->tag)))
                ->when($this->space !== '', fn ($query) => $query->where('space_id', (int) $this->space))
                ->latest('updated_at')
                ->get(),
            'tags' => Tag::usedOnItemsVisibleTo(Auth::user(), $this->householdId, Item::TYPE_NOTE)
                ->orderBy('name')
                ->pluck('name'),
            'breadcrumbsFor' => fn (Item $page) => $tree->ancestors($page->id),
        ];
    }
}; ?>

<div x-on:page-primary.window="if (! $wire.showForm && ! $wire.writing) $wire.compose()" x-on:vault-opened.window="if (! $wire.showForm && ! $wire.writing) $wire.$refresh()">
    <x-slot name="header">
        <x-page-header :title="__('Pages')" :action="__('New page')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div @class(['mx-auto px-4 sm:px-6 lg:px-8 space-y-6', 'max-w-4xl' => ! ($selectedPage && ! $showForm && \App\Support\PageLook::isWide($selectedPage))])>

            @if ($showForm)
                {{-- Create / edit --}}
                <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6">
                    <h3 class="text-lg font-medium text-gray-900 dark:text-gray-100 mb-4">
                        {{ $editingId ? __('Edit page') : __('New page') }}
                    </h3>

                    <form wire:submit="save" class="space-y-4">
                        <div class="flex gap-3">
                            <div class="w-20 shrink-0">
                                <x-input-label for="icon" :value="__('Icon')" />
                                <x-text-input wire:model="icon" id="icon" class="block mt-1 w-full text-center text-xl" type="text" maxlength="16" placeholder="{{ \App\Models\Item::DEFAULT_PAGE_ICON }}" />
                            </div>
                            <div class="flex-1">
                                <x-input-label for="title" :value="__('Title')" />
                                <x-text-input wire:model="title" id="title" class="block mt-1 w-full" type="text" required autofocus x-on:input="$dispatch('page-title-typed')" />
                            </div>
                        </div>
                        <x-input-error :messages="$errors->get('icon')" />
                        <x-input-error :messages="$errors->get('title')" />

                        <div>
                            <x-input-label for="parentId" :value="__('Parent page')" />
                            <select wire:model="parentId" id="parentId" class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 rounded-md shadow-xs">
                                <option value="">{{ __('— None (top level) —') }}</option>
                                @foreach ($parentOptions as $option)
                                    <option value="{{ $option['page']->id }}" wire:key="parent-option-{{ $option['page']->id }}">
                                        {{ str_repeat("\u{00A0}", $option['depth'] * 4) }}{{ $option['page']->displayIcon() }} {{ $option['page']->title }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('parentId')" class="mt-2" />
                        </div>

                        @if ($spaces->isNotEmpty())
                            <div>
                                <x-input-label for="spaceId" :value="__('Space')" />
                                <select wire:model="spaceId" id="spaceId" class="block mt-1 w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 rounded-md shadow-xs">
                                    <option value="">{{ __('— No space —') }}</option>
                                    @foreach ($spaces as $spaceOption)
                                        <option value="{{ $spaceOption->id }}" wire:key="space-option-{{ $spaceOption->id }}">{{ $spaceOption->icon }} {{ $spaceOption->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <div
                            x-data="pageEditor(@js([
                                'pageTitles' => $pageTitles,
                                'translations' => \App\Support\EditorTranslations::all(__('Content')),
                                'autosave' => true,
                            ]))"
                            wire:key="editor-{{ $editingId ?? 'new' }}"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 [&>button]:whitespace-nowrap">
                                <x-input-label for="body" :value="__('Content')" />
                                <span class="flex-1"></span>
                                <button type="button" x-show="mode === 'rich'" x-on:click="openListPicker()" class="text-xs text-gray-500 dark:text-gray-400 underline">📋 {{ __('Insert list') }}</button>
                                <button type="button" x-show="mode !== 'loading'" x-on:click="pickFile()" class="text-xs text-gray-500 dark:text-gray-400 underline">📎 {{ __('Image or file') }}</button>
                                <input type="file" x-ref="file" class="hidden" x-on:change="uploadFiles($event.target.files); $event.target.value = ''" accept=".{{ implode(',.', \App\Models\Attachment::EXTENSIONS) }}" />
                                <x-editor-list-picker />
                                <button type="button" x-show="mode !== 'loading'" x-on:click="toggleMode()" class="text-xs text-gray-500 dark:text-gray-400 underline">
                                    <span x-show="mode === 'rich'">{{ __('Edit as Markdown') }}</span>
                                    <span x-show="mode === 'markdown'" x-cloak>{{ __('Back to editor') }}</span>
                                </button>
                            </div>

                            <div x-show="mode === 'rich' && isActive('table')" x-cloak class="mt-1 flex flex-wrap items-center gap-x-1 gap-y-1 rounded-md bg-gray-50 px-2 py-1 text-xs dark:bg-gray-900/50" role="toolbar" aria-label="{{ __('Table') }}">
                                <span class="me-1 text-gray-500 dark:text-gray-400">▦ {{ __('Table') }}:</span>
                                <button type="button" x-on:click="run('addRowAfter')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">+ {{ __('Row') }}</button>
                                <button type="button" x-on:click="run('deleteRow')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">− {{ __('Row') }}</button>
                                <button type="button" x-on:click="run('addColumnAfter')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">+ {{ __('Column') }}</button>
                                <button type="button" x-on:click="run('deleteColumn')" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">− {{ __('Column') }}</button>
                                <span class="mx-1 h-4 w-px bg-gray-300 dark:bg-gray-600" aria-hidden="true"></span>
                                <button type="button" x-on:click="nudgeTableColumn(-24)" title="{{ __('Narrower column') }}" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">↔ −</button>
                                <button type="button" x-on:click="nudgeTableColumn(24)" title="{{ __('Wider column') }}" class="rounded-sm px-1.5 py-0.5 text-gray-600 hover:bg-gray-200 dark:text-gray-300 dark:hover:bg-gray-700">↔ +</button>
                                <span class="mx-1 h-4 w-px bg-gray-300 dark:bg-gray-600" aria-hidden="true"></span>
                                <button type="button" x-on:click="confirm('{{ __('Delete this table?') }}') && run('deleteTable')" class="rounded-sm px-1.5 py-0.5 text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30">🗑 {{ __('Table') }}</button>
                            </div>

                            <div wire:ignore x-show="mode !== 'markdown'" class="mt-1">
                                @include('pages.partials.editor-bubble')
                                <div x-ref="editor" class="editor-frame">
                                    <p x-show="mode === 'loading'" class="p-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Loading editor …') }}</p>
                                </div>
                            </div>

                            <p x-show="uploadStatus" x-cloak x-text="uploadStatus" class="mt-1 text-xs text-gray-500 dark:text-gray-400" role="status"></p>
                            <p x-show="hasUnsupportedContent && mode === 'markdown'" x-cloak class="mt-1 rounded-md bg-amber-50 dark:bg-amber-900/30 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                                {{ __('This page contains HTML that the editor cannot show, so it opens as Markdown to keep it intact.') }}
                            </p>
                            <textarea x-show="mode === 'markdown'" x-cloak wire:model="body" x-on:input="scheduleAutosave()" x-on:page-title-typed.window="scheduleAutosave()" id="body" rows="14" class="block mt-1 w-full font-mono text-sm border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 rounded-md shadow-xs"></textarea>

                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ __('Type “/” for headings, lists, checklists and tables. Link other pages with [[ and mention people with @ – suggestions appear as you type. Drop or paste images and files right into the text.') }}
                                {{ __('In checklists, “//15.10.” adds a due date and “@Name” a person; ↗ makes an item a task.') }}
                                {{ __('Move a block with Alt + ↑ / ↓.') }}
                            </p>
                            <x-input-error :messages="$errors->get('body')" class="mt-2" />
                        </div>

                        <div>
                            <x-input-label for="tagsInput" :value="__('Tags (comma-separated)')" />
                            <div class="mt-1 flex gap-2">
                                <x-text-input wire:model="tagsInput" id="tagsInput" class="block w-full" type="text" placeholder="{{ __('idea, gift, travel') }}" />
                                @if ($aiAvailable)
                                    <button type="button" wire:click="suggestTags" wire:loading.attr="disabled" wire:target="suggestTags" class="shrink-0 rounded-md px-3 text-sm ring-1 ring-gray-300 dark:ring-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                                        <span wire:loading.remove wire:target="suggestTags">✨ {{ __('Suggest') }}</span>
                                        <span wire:loading wire:target="suggestTags">…</span>
                                    </button>
                                @endif
                            </div>
                            @if ($tagSuggestions !== [])
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach ($tagSuggestions as $suggestion)
                                        <button type="button" wire:key="tag-suggestion-{{ $suggestion }}" wire:click="addSuggestedTag(@js($suggestion))" class="rounded-full bg-indigo-50 dark:bg-indigo-900/40 px-2.5 py-0.5 text-xs text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100">+ #{{ $suggestion }}</button>
                                    @endforeach
                                </div>
                            @endif
                            <x-input-error :messages="$errors->get('tagsInput')" class="mt-2" />
                        </div>

                        @if ($canChangeVisibility)
                            <x-private-checkbox id="isPrivate" wire:model="isPrivate" />
                        @endif

                        <div class="flex items-center gap-3">
                            <x-primary-button type="submit">
                                {{ $editingId ? __('Save changes') : __('Create page') }}
                            </x-primary-button>

                            <button type="button" wire:click="cancelEdit" class="text-sm text-gray-500 dark:text-gray-400 underline">
                                {{ __('Cancel') }}
                            </button>

                            @if ($editingId)
                                {{-- Existing pages save themselves while you type (see pageEditor in app.js). --}}
                                <span class="ms-auto text-xs text-gray-500 dark:text-gray-400" role="status" aria-live="polite"
                                    x-data="{ state: '', at: '' }"
                                    x-on:page-autosave.window="state = $event.detail.state; at = $event.detail.at ?? at"
                                    x-text="state === 'saving' ? @js(__('Saving …')) : (state === 'saved' ? @js(__('Saved automatically')) + ' · ' + at : (state === 'error' ? @js(__('Could not save automatically')) : @js(__('Changes save automatically'))))"></span>
                            @endif
                        </div>
                    </form>
                </div>
            @elseif ($writing)
                @include('pages.partials.writing')
            @elseif ($selectedId)
                {{-- Single page --}}
                @if ($selectedPage)
                    <article class="relative overflow-hidden bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6 sm:p-8 space-y-6">
                        @include('pages.partials.cover', ['page' => $selectedPage])
                        <nav aria-label="{{ __('Breadcrumb') }}" class="flex flex-wrap items-center gap-1 text-sm text-gray-500 dark:text-gray-400">
                            <a href="{{ route('pages.index') }}" wire:navigate class="hover:underline">{{ __('Pages') }}</a>
                            @foreach ($breadcrumbs as $ancestor)
                                <span aria-hidden="true">/</span>
                                <a href="{{ route('pages.index', ['item' => $ancestor->id]) }}" wire:navigate wire:key="crumb-{{ $ancestor->id }}" class="hover:underline">
                                    {{ $ancestor->displayIcon() }} {{ $ancestor->title }}
                                </a>
                            @endforeach
                        </nav>

                        <div class="flex flex-wrap justify-between items-start gap-4">
                            <div>
                                <h1 class="text-3xl font-bold text-gray-900 dark:text-gray-100 flex flex-wrap items-center gap-3">
                                    <span aria-hidden="true">{{ $selectedPage->displayIcon() }}</span>
                                    <x-inline-title :value="$selectedPage->title" :save="'$wire.renamePage('.$selectedPage->id.', name)'" :label="__('Title')" />
                                    <x-audience-badge :model="$selectedPage" class="text-sm" />
                                </h1>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-2">
                                    @if ($spaces->isNotEmpty())
                                        <select wire:change="movePageToSpace({{ $selectedPage->id }}, $event.target.value)" aria-label="{{ __('Space of this page') }}" title="{{ __('Space of this page') }}" class="me-1 max-w-[14rem] rounded-full border-0 bg-gray-100 py-1 pe-8 ps-3 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                                            <option value="">{{ __('＋ Choose a space') }}</option>
                                            @foreach ($spaces as $spaceOption)
                                                <option value="{{ $spaceOption->id }}" @selected($selectedPage->space_id === $spaceOption->id)>{{ $spaceOption->icon }} {{ $spaceOption->name }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                    @if ($pageSpace = $spaces->get($selectedPage->space_id))
                                        <a href="{{ route('spaces.show', $pageSpace) }}" wire:navigate class="underline">{{ __('Open space') }}</a> ·
                                    @endif
                                    {{ __('Updated :time', ['time' => $selectedPage->updated_at->diffForHumans()]) }}
                                    @if ($selectedPage->creator)
                                        · {{ __('by :name', ['name' => $selectedPage->creator->name]) }}
                                    @endif
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-x-3 gap-y-2 text-sm sm:shrink-0">
                                @php($isFavorite = in_array($selectedPage->id, $favoriteIds, true))
                                <button type="button" wire:click="toggleFavorite({{ $selectedPage->id }})" class="{{ $isFavorite ? 'text-amber-500' : 'text-gray-500 dark:text-gray-400' }} underline" aria-pressed="{{ $isFavorite ? 'true' : 'false' }}" title="{{ $isFavorite ? __('Remove from favourites') : __('Add to favourites') }}">{{ $isFavorite ? '★' : '☆' }} {{ __('Favourite') }}</button>
                                <button type="button" wire:click="write" class="text-indigo-600 dark:text-indigo-400 underline">✏️ {{ __('Write') }}</button>
                                <button type="button" wire:click="edit({{ $selectedPage->id }})" class="text-gray-600 dark:text-gray-300 underline">{{ __('Details') }}</button>
                                @php($revisionCount = \App\Models\PageRevision::where('item_id', $selectedPage->id)->count())
                                <button type="button" wire:click="saveAsTemplate({{ $selectedPage->id }})" class="text-gray-600 dark:text-gray-300 underline">📄 {{ __('As template') }}</button>
                                @if ($revisionCount > 0)
                                    <button type="button" wire:click="showHistory({{ $selectedPage->id }})" class="text-gray-600 dark:text-gray-300 underline" aria-expanded="{{ $historyFor === $selectedPage->id ? 'true' : 'false' }}">🕓 {{ trans_choice(':count version|:count versions', $revisionCount) }}</button>
                                @endif
                                <button type="button" wire:click="addPageToShoppingList({{ $selectedPage->id }})" class="text-gray-600 dark:text-gray-300 underline" title="{{ __('Add to shopping list') }}">🛒 {{ __('Shopping list') }}</button>
                                @if (empty($subpages))
                                    <button type="button" wire:click="convertToTask({{ $selectedPage->id }})" wire:confirm="{{ __('Turn this page into a task?') }}" class="text-gray-600 dark:text-gray-300 underline" title="{{ __('Turn into a task') }}">✅ {{ __('Task') }}</button>
                                @endif
                                <button type="button" wire:click="delete({{ $selectedPage->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question($selectedPage, __('Delete this page? Its subpages move up one level.'))) wire:confirm="{{ $undoQuestion }}" @endif class="text-red-600 dark:text-red-400 underline">{{ __('Delete') }}</button>
                            </div>
                        </div>

                        @if ($historyFor === $selectedPage->id)
                            <section class="rounded-xl bg-gray-50 p-4 ring-1 ring-gray-200 dark:bg-gray-900/40 dark:ring-gray-700" aria-label="{{ __('Earlier versions') }}">
                                <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">🕓 {{ __('Earlier versions') }}</h2>
                                <ul class="mt-2 divide-y divide-gray-200 dark:divide-gray-700">
                                    @foreach (\App\Models\PageRevision::where('item_id', $selectedPage->id)->with('user')->latest('id')->get() as $revision)
                                        <li wire:key="revision-{{ $revision->id }}" class="py-2 text-sm" x-data="{ open: false }">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <button type="button" x-on:click="open = ! open" class="min-w-0 flex-1 text-left text-gray-800 hover:underline dark:text-gray-200">
                                                    {{ $revision->created_at->translatedFormat('j. M Y, H:i') }}@if ($revision->user) · {{ $revision->user->name }}@endif
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $revision->title }} – {{ \Illuminate\Support\Str::limit(strip_tags((string) $revision->body), 90) }}</span>
                                                </button>
                                                <button type="button" wire:click="restoreRevision({{ $revision->id }})" wire:confirm="{{ __('Restore this version? The current text is kept as a version.') }}" class="rounded-lg px-2 py-1 text-xs font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">{{ __('Restore') }}</button>
                                            </div>
                                            <pre x-show="open" x-cloak class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap rounded-lg bg-white p-3 text-xs text-gray-700 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">{{ $revision->body }}</pre>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endif

                        @if ($selectedPage->tags->isNotEmpty())
                            <div class="flex flex-wrap gap-1">
                                @foreach ($selectedPage->tags->sortBy('name') as $pageTag)
                                    <a href="{{ route('pages.index', ['tag' => $pageTag->name]) }}" wire:navigate class="text-xs bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 rounded-full px-2 py-0.5">#{{ $pageTag->name }}</a>
                                @endforeach
                            </div>
                        @endif

                        {{-- A tap into the text starts writing at that place; links, boxes and lists in the page keep working. --}}
                        <div x-data x-on:click="window.e11WriteAt($event) && $wire.write()" class="e11-writable cursor-text" title="{{ __('Tap into the text to write') }}">
                            @if ($selectedPage->body() !== '')
                                @include('pages.partials.live', ['parts' => $pageParts, 'pageId' => $selectedPage->id])
                            @else
                                <p class="py-2 text-gray-400 dark:text-gray-500">{{ __('Tap here and write …') }}</p>
                            @endif
                            <div class="h-10" aria-hidden="true"></div>
                        </div>

                        {{-- Not twice, when the page shows its tasks itself. --}}
                        @unless (collect($pageParts)->contains(fn ($part) => is_array($part) && $part['type'] === 'tasks' && $part['scope'] === 'page'))
                        <section class="border-t border-gray-100 dark:border-gray-700 pt-4" aria-labelledby="page-tasks-heading">
                            <div class="flex items-center justify-between gap-3">
                                <h2 id="page-tasks-heading" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Tasks') }}</h2>
                                @if ($pageTasks->isNotEmpty())
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __(':done of :total done', ['done' => $pageTasks->where('done', true)->count(), 'total' => $pageTasks->count()]) }}</span>
                                @endif
                            </div>
                            @if ($pageTasks->isNotEmpty())
                                <ul class="mt-2 space-y-1">
                                    @foreach ($pageTasks as $pageTask)
                                        <li wire:key="page-task-{{ $pageTask->id }}" class="flex items-center gap-2 rounded-md px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                            <input type="checkbox" wire:click="togglePageTask({{ $pageTask->id }})" @checked($pageTask->done) class="rounded-sm border-gray-300 text-indigo-600" aria-label="{{ __('Done') }}: {{ $pageTask->title }}">
                                            <a href="{{ route('tasks.index', ['task' => $pageTask->id]) }}" data-open-task="{{ $pageTask->id }}" @class(['min-w-0 flex-1 truncate text-sm hover:underline', 'text-gray-900 dark:text-gray-100' => ! $pageTask->done, 'text-gray-500 dark:text-gray-400 line-through' => $pageTask->done])>{{ $pageTask->title }}</a>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <form wire:submit="addPageTask" class="mt-2 flex gap-2">
                                <x-text-input wire:model="newTask" class="block w-full text-sm" type="text" placeholder="{{ __('New task for this page, e.g. Call the plumber tomorrow') }}" aria-label="{{ __('New task') }}" />
                                <x-secondary-button type="submit" class="shrink-0">+ {{ __('Task') }}</x-secondary-button>
                            </form>
                            <x-input-error :messages="$errors->get('newTask')" class="mt-1" />
                        </section>
                        @endunless

                        <section class="border-t border-gray-100 dark:border-gray-700 pt-4">
                            <div class="flex items-center justify-between gap-3">
                                <h2 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Subpages') }}</h2>
                                <button type="button" wire:click="createChild({{ $selectedPage->id }})" class="text-sm text-indigo-600 dark:text-indigo-400 underline">
                                    + {{ __('Add subpage') }}
                                </button>
                            </div>
                            @foreach ($subtables as $subtable)
                                <a href="{{ route('collections.show', $subtable) }}" wire:navigate wire:key="subtable-{{ $subtable->id }}" class="mt-1 flex items-center gap-2 rounded-md px-2 py-1.5 text-gray-900 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-gray-700/50"><span aria-hidden="true">{{ $subtable->displayIcon() }}</span><span class="underline decoration-gray-300 dark:decoration-gray-600">{{ $subtable->name }}</span><span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Table') }}</span></a>
                            @endforeach
                            @if ($subpages !== [])
                                <ul class="mt-2 space-y-1">
                                    @foreach ($subpages as $subpage)
                                        <li wire:key="subpage-{{ $subpage->id }}">
                                            <a href="{{ route('pages.index', ['item' => $subpage->id]) }}" wire:navigate class="flex items-center gap-2 rounded-md px-2 py-1.5 text-gray-900 dark:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                                <span aria-hidden="true">{{ $subpage->displayIcon() }}</span>
                                                <span class="underline decoration-gray-300 dark:decoration-gray-600">{{ $subpage->title }}</span>
                                                @if ($subpage->isPrivate())
                                                    <x-private-badge />
                                                @endif
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </section>

                        <livewire:notes.related :note-id="$selectedPage->id" lazy :wire:key="'related-page-'.$selectedPage->id" />

                        <div class="space-y-4 border-t border-gray-100 dark:border-gray-700 pt-4">
                            <livewire:sharing.panel type="page" :id="$selectedPage->id" :wire:key="'share-page-'.$selectedPage->id" />

                            <div data-level="all" class="rounded-md bg-emerald-50 p-3 text-sm dark:bg-emerald-900/30">
                                @if ($selectedPage->public_token)
                                    <p class="text-gray-700 dark:text-gray-300">🌐 {{ __('Anyone with this link can read this page and its shared subpages (read-only, no private subpages).') }}</p>
                                    <div class="mt-2 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
                                        <x-text-input readonly value="{{ route('pages.public', $selectedPage->public_token) }}" class="block min-w-0 flex-1 text-sm" aria-label="{{ __('Public link') }}" x-on:focus="$el.select()" />
                                        <x-secondary-button type="button" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from(route('pages.public', $selectedPage->public_token)) }}).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"><span x-text="copied ? @js(__('Copied!')) : @js(__('Copy'))"></span></x-secondary-button>
                                        <button type="button" wire:click="revokePublicLink" wire:confirm="{{ __('Turn off the public link?') }}" class="text-red-600 underline dark:text-red-400">{{ __('Turn off link') }}</button>
                                    </div>
                                    <x-share-expiry :expires="$selectedPage->public_expires_at" action="setPublicLinkExpiry" class="mt-2" />
                                @else
                                    <button type="button" wire:click="createPublicLink" class="text-emerald-700 underline dark:text-emerald-300">🌐 {{ __('Publish as public wiki link') }}</button>
                                @endif
                            </div>

                            <livewire:documents-panel type="item" :id="$selectedPage->id" :wire:key="'documents-page-'.$selectedPage->id" />
                            <livewire:links-panel type="item" :id="$selectedPage->id" :wire:key="'links-page-'.$selectedPage->id" />
                        </div>
                    </article>
                @else
                    <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6 text-gray-600 dark:text-gray-400">
                        {{ __('This page no longer exists.') }}
                        <a href="{{ route('pages.index') }}" wire:navigate class="underline">{{ __('All pages') }}</a>
                    </div>
                @endif
            @else
                {{-- Overview --}}
                <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-4 space-y-3">
                    <div class="flex flex-wrap gap-3">
                        <x-text-input wire:model.live.debounce.300ms="search" class="block min-w-40 flex-1" type="search" placeholder="{{ __('Search pages...') }}" />
                        <x-secondary-button type="button" wire:click="$toggle('showTemplates')" class="shrink-0" aria-expanded="{{ $showTemplates ? 'true' : 'false' }}"><x-icon name="document-duplicate" class="h-5 w-5" /> {{ __('Templates') }}</x-secondary-button>
                    </div>

                    @if ($showTemplates)
                        <section class="rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40" aria-label="{{ __('Templates') }}">
                            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach (\App\Support\PageTemplates::builtIn() as $key => $template)
                                    <button type="button" wire:click="createFromTemplate('{{ $key }}')" wire:key="template-{{ $key }}" class="flex items-start gap-3 rounded-xl bg-white p-3 text-left shadow-xs ring-1 ring-gray-200 hover:ring-indigo-300 dark:bg-gray-800 dark:ring-gray-700">
                                        <span class="text-2xl" aria-hidden="true">{{ $template['icon'] }}</span>
                                        <span><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $template['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $template['description'] }}</span></span>
                                    </button>
                                @endforeach
                                @foreach (\App\Support\PageTemplates::own(Auth::user(), (int) $this->householdId) as $ownTemplate)
                                    <div wire:key="template-page-{{ $ownTemplate->id }}" class="flex items-start gap-1 rounded-xl bg-white p-3 shadow-xs ring-1 ring-indigo-200 hover:ring-indigo-400 dark:bg-gray-800 dark:ring-indigo-800">
                                        <button type="button" wire:click="createFromTemplate('page:{{ $ownTemplate->id }}')" class="flex min-w-0 flex-1 items-start gap-3 text-left">
                                            <span class="text-2xl" aria-hidden="true">{{ $ownTemplate->displayIcon() }}</span>
                                            <span class="min-w-0"><span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100">{{ $ownTemplate->title }}</span><span class="block text-xs text-indigo-600 dark:text-indigo-400">{{ __('Your template') }}</span></span>
                                        </button>
                                        <a href="{{ route('pages.index', ['item' => $ownTemplate->id, 'edit' => 1]) }}" wire:navigate class="p-2 text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-100" aria-label="{{ __('Edit template') }}" title="{{ __('Edit template') }}"><x-icon name="pencil" class="h-4 w-4" /></a>
                                        <button type="button" wire:click="removeTemplate({{ $ownTemplate->id }})" class="p-2 text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-100" aria-label="{{ __('No longer a template') }}" title="{{ __('No longer a template') }}"><x-icon name="x-mark" class="h-4 w-4" /></button>
                                    </div>
                                @endforeach
                                @foreach (\App\Models\ChecklistTemplate::query()->visibleTo(Auth::user(), (int) $this->householdId)->orderBy('name')->limit(30)->get() as $checklistTemplate)
                                    <button type="button" wire:click="createFromTemplate('checklist:{{ $checklistTemplate->id }}')" wire:key="template-checklist-{{ $checklistTemplate->id }}" class="flex items-start gap-3 rounded-xl bg-white p-3 text-left shadow-xs ring-1 ring-indigo-200 hover:ring-indigo-400 dark:bg-gray-800 dark:ring-indigo-800">
                                        <span class="text-2xl" aria-hidden="true">{{ $checklistTemplate->icon ?: '📋' }}</span>
                                        <span><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $checklistTemplate->name }}@if ($checklistTemplate->isPrivate()) 🔒@endif</span><span class="block text-xs text-indigo-600 dark:text-indigo-400">{{ __('Your checklist') }}</span></span>
                                    </button>
                                @endforeach
                            </div>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Open a page and tap “As template”, or tag it with #vorlage. Words in double braces are filled in when a page is made from it:') }} <code>@{{datum}}</code> <code>@{{morgen}}</code> <code>@{{wochentag}}</code> <code>@{{woche}}</code> <code>@{{monat}}</code> <code>@{{jahr}}</code> <code>@{{uhrzeit}}</code> <code>@{{ich}}</code></p>
                        </section>
                    @endif

                    @if ($spaces->isNotEmpty())
                        <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('Spaces') }}">
                            @foreach ($spaces as $spaceOption)
                                <button type="button" wire:click="filterBySpace('{{ $spaceOption->id }}')" wire:key="space-filter-{{ $spaceOption->id }}" aria-pressed="{{ $space === (string) $spaceOption->id ? 'true' : 'false' }}"
                                    @class(['text-xs rounded-full px-2 py-0.5', 'bg-indigo-600 text-white' => $space === (string) $spaceOption->id, 'bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-200 dark:hover:bg-gray-600' => $space !== (string) $spaceOption->id])>{{ $spaceOption->icon }} {{ $spaceOption->name }}</button>
                            @endforeach
                        </div>
                    @endif

                    @if ($tags->isNotEmpty())
                        <div class="flex flex-wrap gap-1">
                            @foreach ($tags as $tagName)
                                <button
                                    type="button"
                                    wire:click="filterByTag(@js($tagName))"
                                    wire:key="tag-filter-{{ $tagName }}"
                                    @class([
                                        'text-xs rounded-full px-2 py-0.5',
                                        'bg-indigo-600 text-white' => $tag === $tagName,
                                        'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 hover:bg-gray-200 dark:hover:bg-gray-600' => $tag !== $tagName,
                                    ])
                                >#{{ $tagName }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>

                @if ($search === '' && $tag === '' && $space === '' && ($favoritePages->isNotEmpty() || $recentPages->isNotEmpty()))
                    <div class="grid gap-3 sm:grid-cols-2">
                        @if ($favoritePages->isNotEmpty())
                            <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-4" aria-label="{{ __('Favourites') }}">
                                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">★ {{ __('Favourites') }}</h3>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($favoritePages as $favorite)
                                        <li wire:key="fav-{{ $favorite->id }}" class="flex items-center gap-2">
                                            <a href="{{ route('pages.index', ['item' => $favorite->id]) }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-2 text-sm text-gray-800 dark:text-gray-200 hover:underline">
                                                <span aria-hidden="true">{{ $favorite->displayIcon() }}</span>
                                                <span class="truncate">{{ $favorite->title }}</span>
                                            </a>
                                            <button type="button" wire:click="toggleFavorite({{ $favorite->id }})" class="shrink-0 text-amber-500" title="{{ __('Remove from favourites') }}">★</button>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endif

                        @if ($recentPages->isNotEmpty())
                            <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-4" aria-label="{{ __('Recently visited') }}">
                                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">🕓 {{ __('Recently visited') }}</h3>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($recentPages as $recent)
                                        <li wire:key="recent-{{ $recent->id }}">
                                            <a href="{{ route('pages.index', ['item' => $recent->id]) }}" wire:navigate class="flex items-center gap-2 text-sm text-gray-800 dark:text-gray-200 hover:underline">
                                                <span aria-hidden="true">{{ $recent->displayIcon() }}</span>
                                                <span class="truncate">{{ $recent->title }}</span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endif
                    </div>
                @endif

                <ul class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl divide-y divide-gray-100 dark:divide-gray-700" wire:loading.class="opacity-50">
                    @forelse ($pages as $page)
                        <li wire:key="page-{{ $page->id }}">
                            <a href="{{ route('pages.index', ['item' => $page->id]) }}" wire:navigate class="block p-4 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                @php($ancestors = $breadcrumbsFor($page))
                                @if ($ancestors !== [])
                                    <p class="text-xs text-gray-500 dark:text-gray-400 truncate">
                                        {{ collect($ancestors)->pluck('title')->implode(' / ') }}
                                    </p>
                                @endif
                                <div class="flex items-center gap-2">
                                    <span aria-hidden="true">{{ $page->displayIcon() }}</span>
                                    <h4 class="font-medium text-gray-900 dark:text-gray-100 truncate">{{ $page->title }}</h4>
                                    @if ($pageSpace = $spaces->get($page->space_id))
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $pageSpace->icon }} {{ $pageSpace->name }}</span>
                                    @endif
                                    @if ($page->isPrivate())
                                        <x-private-badge />
                                    @endif
                                </div>
                                @if ($page->body() !== '')
                                    <p class="text-sm text-gray-600 dark:text-gray-400 mt-1 line-clamp-2">{{ \App\Support\NoteMarkdown::excerpt($page->body()) }}</p>
                                @endif
                                @if ($page->tags->isNotEmpty())
                                    <div class="mt-2 flex flex-wrap gap-1">
                                        @foreach ($page->tags->sortBy('name') as $pageTag)
                                            <span class="text-xs bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300 rounded-full px-2 py-0.5">#{{ $pageTag->name }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </a>
                        </li>
                    @empty
                        <li>
                            @if ($search !== '' || $tag !== '' || $space !== '')
                                <x-empty-state icon="magnifying-glass" :title="__('No pages match your filter.')" class="shadow-none!" />
                            @else
                                <x-empty-state icon="document-duplicate" :title="__('No pages yet.')" :text="__('Pages hold everything that belongs together: notes, lists, tables, pictures. Start blank or with a template.')" class="shadow-none!">
                                    <x-primary-button type="button" wire:click="create">{{ __('New page') }}</x-primary-button>
                                    <x-secondary-button type="button" wire:click="$set('showTemplates', true)">{{ __('Templates') }}</x-secondary-button>
                                </x-empty-state>
                            @endif
                        </li>
                    @endforelse
                </ul>

                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Tip: write [[Page title]] to link pages. Links to pages that do not exist yet let you create them with one click.') }}
                </p>
            @endif

        </div>
    </div>
</div>
