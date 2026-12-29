<?php

use App\Livewire\Concerns\AddsUploads;
use App\Livewire\Attributes\PageUrl as Url;
use App\Livewire\Concerns\DeletesWithUndo;
use App\Events\HouseholdItemsChanged;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\ProvidesLinkTargets;
use App\Livewire\Concerns\StoresAttachments;
use App\Livewire\Concerns\SuggestsTags;
use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\CollectionTemplate;
use App\Models\Item;
use App\Models\ShoppingListEntry;
use App\Support\Editing\OverwriteGuard;
use App\Support\NoteMarkdown;
use App\Models\CollectionView;
use App\Support\BrainAi;
use App\Support\CollectionReport;
use App\Support\ContractAssistant;
use App\Support\AiException;
use App\Support\ConvertsToTask;
use App\Support\Collections\CollectionHistory;
use App\Support\Collections\AutoNumbers;
use App\Support\Collections\ColorRules;
use App\Support\Collections\ColumnSummary;
use App\Support\Collections\EntryButton;
use App\Support\Collections\EntryChart;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\EntryCovers;
use App\Support\Collections\EntryDependencies;
use App\Support\Collections\EntryExport;
use App\Support\Collections\EntryList;
use App\Support\Collections\EntryMap;
use App\Support\Collections\EntryRepeats;
use App\Support\Collections\LookupResolver;
use App\Support\Collections\PropertyConversion;
use App\Support\Collections\PropertyFormat;
use App\Support\Collections\PropertyTypes;
use App\Support\Collections\TitleColumn;
use App\Support\EntryAi;
use App\Support\EntryFilters;
use App\Support\Links;
use App\Support\LinkTargets;
use App\Support\Paperless\PaperlessDocuments;
use App\Support\Recurrence;
use App\Support\UndoDelete;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;
    use ProvidesLinkTargets;
    use StoresAttachments;
    use SuggestsTags;
    use AddsUploads;

    #[Locked]
    public int $collectionId;

    /**
     * Set when the collection stands inside a page: which embed of the page it is, and the view
     * kept there (see App\Support\PageEmbeds). Then only the entries and their tools are shown.
     *
     * @var array{index: int, view: string, mode: string}|null
     */
    #[Locked]
    public ?array $embed = null;

    public bool $showTools = false;

    /**
     * "table" or "board"; empty = the collection's default (board for tasks).
     */
    #[Url(as: 'view', except: '')]
    public string $viewMode = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /**
     * Sort column: "" (manual order), "title" or a property id.
     */
    #[Url(except: '')]
    public string $sort = '';

    #[Url(except: 'asc')]
    public string $direction = 'asc';

    /**
     * Select property the board is grouped by (id as string; empty = first select).
     */
    #[Url(as: 'group', except: '')]
    public string $groupBy = '';

    /**
     * Entry shown in the side panel (id as string, so a malformed URL can't break the page).
     */
    #[Url(as: 'entry', except: '')]
    public string $openEntryId = '';

    /**
     * Cancellation letter being edited in the detail popup of a contract.
     */
    public ?string $letterText = null;

    /**
     * AI tag suggestions for the open entry.
     *
     * @var array<int, string>
     */
    public array $entryTagSuggestions = [];

    /**
     * Calendar month as "YYYY-MM" (empty = current month).
     */
    #[Url(except: '')]
    public string $month = '';

    /**
     * Calendar range: "month" or "week".
     */
    #[Url(as: 'range', except: 'month')]
    public string $calendarRange = 'month';

    /**
     * Any day of the calendar week as "YYYY-MM-DD" (empty = this week).
     */
    #[Url(except: '')]
    public string $week = '';

    /**
     * Date property the calendar uses (id as string; empty = first date property).
     */
    #[Url(as: 'date', except: '')]
    public string $dateBy = '';

    /** Optional end-date property for the timeline/Gantt bars (empty = single-day marker). */
    #[Url(as: 'date2', except: '')]
    public string $endDateBy = '';

    /** Relation column that says what an entry waits for, in the timeline (EntryDependencies). */
    public string $dependsBy = '';

    /**
     * How the chart is drawn (EntryChart); empty = as last chosen in this collection.
     *
     * @var array<string, string>
     */
    public array $chart = [];

    /** The bar of the chart whose entries are listed below it. */
    public string $chartKey = '';

    public bool $hideDone = false;

    /**
     * Only entries with this tag (empty = all).
     */
    #[Url(except: '')]
    public string $tag = '';

    /**
     * Property filters, see App\Support\EntryFilters.
     *
     * @var array<int, array{property: string, operator: string, value: string}>
     */
    #[Url(as: 'f', except: [])]
    public array $filters = [];

    /**
     * How filters combine: "all" (AND, default) or "any" (OR).
     */
    #[Url(as: 'fm', except: 'all')]
    public string $filterMatch = 'all';

    /**
     * How groups of filters are read ("any"/"all") by their id, see EntryFilters::apply().
     *
     * @var array<string, string>
     */
    public array $filterGroups = [];

    /**
     * Saved view currently applied (id as string, empty = none).
     */
    #[Url(as: 'v', except: '')]
    public string $activeView = '';

    public bool $showFilters = false;

    public string $newTitle = '';

    public bool $editingBody = false;

    /**
     * Markdown of the open entry while editing (name shared with the pageEditor Alpine component).
     */
    public string $body = '';

    /**
     * File picked, dropped or pasted into the notes editor (see storeAttachment).
     */
    public $attachmentUpload = null;

    public bool $showSettings = false;

    public bool $showImport = false;

    /**
     * Further columns to sort by, for entries that are equal in the first one.
     *
     * @var array<int, array{column: string, direction: string}>
     */
    public array $moreSorts = [];

    public bool $showColors = false;

    public bool $showSorts = false;

    /** Ticking several entries to change them together. */
    public bool $selecting = false;

    /** @var array<int, int|string> */
    public array $selected = [];

    public string $bulkProperty = '';

    public string $bulkValue = '';

    /** The entry a new one will belong to. */
    #[Locked]
    public ?int $formParentId = null;

    public string $newPropertyName = '';

    public string $newPropertyType = CollectionProperty::TYPE_TEXT;

    /**
     * The column being edited: "title", "new" or a property id; empty = none.
     */
    public string $column = '';

    /**
     * A new kind for the open column that some values do not fit, waiting for a yes.
     *
     * @var array{type: string, lost: int, examples: array<int, string>}|null
     */
    #[Locked]
    public ?array $typeChange = null;

    public string $collectionName = '';

    public string $collectionIcon = '';

    public string $collectionDefaultView = '';

    /**
     * Properties not shown in table, cards and list (ids).
     *
     * @var array<int, int>
     */
    #[Url(as: 'hide', except: [])]
    public array $hiddenProperties = [];

    /**
     * Entry form (popup) for a new entry or editing one ($formEntryId).
     */
    public bool $showEntryForm = false;

    public ?int $formEntryId = null;

    /**
     * @var array{title: string, values: array<int|string, mixed>, tags: string, body: string}
     */
    public array $form = ['title' => '', 'values' => [], 'tags' => '', 'body' => ''];

    /**
     * Documents picked in the entry form (stored with the entry on save).
     *
     * @var array<int, mixed>
     */
    public array $formDocuments = [];

    /**
     * Documents added in the detail popup (stored right away).
     *
     * @var array<int, mixed>
     */
    public array $documentUploads = [];

    /**
     * Files picked for the currently targeted file/image column in the detail popup (stored right away).
     *
     * @var array<int, mixed>
     */
    public array $columnUpload = [];

    /**
     * Which file/image column the next upload goes to (set when the user opens that column's picker).
     */
    public ?int $columnTargetId = null;

    public ?string $aiFillMessage = null;

    /**
     * Packing lists, checklists and shopping lists for the editor's "Insert list".
     *
     * @return list<array{key: string, group: string, icon: string, name: string, count: int, live: bool}>
     */
    public function insertableLists(): array
    {
        return \App\Support\InsertableLists::options(Auth::user(), (int) $this->householdId);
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

    public function mount(int $collection): void
    {
        $this->resolveHousehold();

        $model = $this->findCollection($collection);
        $this->collectionId = $model->id;
        $this->collectionName = $model->name;
        $this->collectionIcon = (string) $model->icon;
        OverwriteGuard::opened($this->getId(), $model);
        $this->collectionDefaultView = (string) $model->default_view;

        // Livewire fills $embed before this runs (a second parameter would break the route).
        if ($this->embed !== null) {
            if ($model->views->contains('id', (int) $this->embed['view'])) {
                $this->applyView((int) $this->embed['view']);
            }

            $this->viewMode = in_array($this->embed['mode'], Collection::VIEWS, true) ? $this->embed['mode'] : $this->viewMode;
        }
    }

    /**
     * Stands in the page until the collection scrolls into sight.
     */
    public function placeholder(): \Illuminate\Contracts\View\View
    {
        return view('pages.partials.live-placeholder');
    }

    /**
     * What is chosen inside a page stays that way: the page remembers it (pages.index).
     */
    private function rememberEmbed(): void
    {
        if ($this->embed !== null) {
            $this->dispatch('embed-view-chosen', index: $this->embed['index'], collection: $this->collectionId, view: $this->activeView, mode: $this->viewMode);
        }
    }

    public function updatedViewMode(): void
    {
        $this->rememberEmbed();
    }

    public function chooseEmbedView(string $viewId): void
    {
        $viewId === '' ? $this->clearView() : $this->applyView((int) $viewId);
        $this->rememberEmbed();
    }

    private function findCollection(?int $id = null): Collection
    {
        return Collection::query()
            ->visibleTo(Auth::user(), (int) $this->householdId)
            ->with('properties')
            ->findOrFail($id ?? $this->collectionId);
    }

    private function entries()
    {
        return Item::query()
            ->forHousehold((int) $this->householdId)
            ->visibleTo(Auth::user())
            ->where('collection_id', $this->collectionId);
    }

    private function findEntry(int $id): Item
    {
        return $this->entries()->findOrFail($id);
    }

    private function findProperty(int $id): CollectionProperty
    {
        return $this->findCollection()->properties->firstWhere('id', $id) ?? abort(404);
    }

    /**
     * @return array<int, int>
     */
    private function memberIds(): array
    {
        return \App\Models\HouseholdMember::where('household_id', $this->householdId)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function schemaChanged(): void
    {
        HouseholdItemsChanged::dispatch((int) $this->householdId, 'collection');
    }

    // ── Entries ──────────────────────────────────────────────────────────

    public function addEntry(?string $optionId = null, ?string $title = null): void
    {
        [$title, $tags] = Item::splitHashtags(trim($title ?? $this->newTitle));

        if ($title === '') {
            $this->addError('newTitle', __('Please enter a title.'));

            return;
        }

        $collection = $this->findCollection();

        if (($problem = TitleColumn::problem(TitleColumn::type($collection), $title)) !== null) {
            $this->addError('newTitle', $problem);
            $this->dispatch('toast', message: $problem);

            return;
        }

        $entry = new Item([
            'household_id' => $this->householdId,
            'collection_id' => $collection->id,
            'type' => $collection->isTasks() ? Item::TYPE_TODO : Item::TYPE_ENTRY,
            'visibility' => $collection->entryVisibility(),
            'title' => mb_substr($title, 0, 255),
            'created_by' => Auth::id(),
            'position' => (int) $this->entries()->max('position') + 1,
        ]);

        foreach ($collection->properties as $property) {
            $entry->setPropertyValue($property, $property->normalizeValue($property->resolvedDefault(Auth::id()), $this->memberIds()));
        }

        $groupProperty = $this->groupProperty($collection);

        if ($optionId !== null && $groupProperty) {
            $entry->setPropertyValue($groupProperty, $groupProperty->normalizeValue($optionId));
        }

        $entry->save();
        $entry->syncTagNames($this->tag !== '' ? [...$tags, $this->tag] : $tags);

        $this->reset('newTitle');
        $this->resetErrorBag('newTitle');
    }

    /**
     * Tags of an entry from the side panel (comma-separated, "#" optional).
     */
    /** Takes back the last own change in this table, or does it again. */
    public function step(bool $back): void
    {
        $done = CollectionHistory::go(Auth::user(), $this->findCollection(), $back);

        if ($done !== null) {
            $this->schemaChanged();
        }

        $this->dispatch('toast', message: match (true) {
            $done === null => $back ? __('There is nothing to undo.') : __('There is nothing to redo.'),
            $done === 0 => __('Somebody has changed that in the meantime, so it stays.'),
            $back => __('Undone.'),
            default => __('Done again.'),
        });
    }

    public function updateTags(int $entryId, string $tags, ?string $known = null): void
    {
        $this->findEntry($entryId)->syncTagNames(explode(',', $tags), $known === null ? null : explode(',', $known));
    }

    public function suggestEntryTags(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        $this->entryTagSuggestions = $this->tagSuggestionsFor($entry->title, $entry->body(), $entry->tags->pluck('name')->all());
    }

    public function addEntryTag(int $entryId, string $name): void
    {
        $entry = $this->findEntry($entryId);
        $entry->syncTagNames([...$entry->tags->pluck('name')->all(), $name]);
        $this->entryTagSuggestions = array_values(array_diff($this->entryTagSuggestions, [$name]));
    }

    /**
     * Calendar: new entry on a given day.
     */
    public function addEntryOnDate(string $date, string $title): void
    {
        $collection = $this->findCollection();
        $dateProperty = $this->dateProperty($collection) ?? abort(422);
        $date = $dateProperty->normalizeValue($date);
        $title = trim($title);

        if ($date === null || $title === '') {
            return;
        }

        $this->addEntry(null, $title);

        $entry = $this->entries()->latest('id')->firstOrFail();
        $entry->setPropertyValue($dateProperty, $date);
        $entry->save();
    }

    /**
     * Calendar drag & drop: the entry moves to $date ("" = remove the date).
     */
    public function moveToDate(int $entryId, string $date): void
    {
        $dateProperty = $this->dateProperty($this->findCollection()) ?? abort(422);
        $entry = $this->findEntry($entryId);

        $entry->setPropertyValue($dateProperty, $dateProperty->normalizeValue($date));
        $entry->save();
    }

    public function changeMonth(int $offset): void
    {
        if ($this->calendarRange === 'week') {
            $this->week = $this->calendarWeek()->addWeeks($offset)->format('Y-m-d');

            return;
        }

        $this->month = $this->calendarMonth()->addMonthsNoOverflow($offset)->format('Y-m');
    }

    public function currentMonth(): void
    {
        $this->reset('month', 'week');
    }

    /**
     * Switches between month and week, keeping the shown period roughly in place.
     */
    public function setCalendarRange(string $range): void
    {
        if ($range === 'week' && $this->calendarRange !== 'week') {
            $month = $this->calendarMonth();
            $this->week = $month->isSameMonth(now()) ? '' : $month->format('Y-m-d');
        } elseif ($range === 'month' && $this->calendarRange === 'week') {
            $this->month = $this->week !== '' ? $this->calendarWeek()->format('Y-m') : '';
        }

        $this->calendarRange = $range === 'week' ? 'week' : 'month';
    }

    /**
     * Monday of the shown calendar week.
     */
    private function calendarWeek(): Carbon
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->week) ? Carbon::createFromFormat('!Y-m-d', $this->week) : null;

        return ($date ?: now())->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
    }

    private function calendarMonth(): Carbon
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month)
            ? Carbon::createFromFormat('!Y-m', $this->month)
            : now()->startOfMonth();
    }

    public function updateTitle(int $entryId, string $title): void
    {
        $title = trim($title);

        if ($title === '') {
            return;
        }

        if (($problem = TitleColumn::problem(TitleColumn::type($this->findCollection()), $title)) !== null) {
            $this->dispatch('toast', message: $problem);

            return;
        }

        $this->findEntry($entryId)->update(['title' => mb_substr($title, 0, 255)]);
    }

    public function updateProperty(int $entryId, int $propertyId, mixed $value): void
    {
        $entry = $this->findEntry($entryId);
        $property = $this->findProperty($propertyId);

        $entry->setPropertyValue($property, $property->normalizeValue($value, $this->memberIds()));
        $entry->save();
        $this->announceReschedule($entry);
    }

    public function addOptionAndSet(int $entryId, int $propertyId, string $name): void
    {
        $entry = $this->findEntry($entryId);
        $property = $this->findProperty($propertyId);
        abort_unless($property->hasOptions(), 422);

        $option = $property->addOption(mb_substr(trim($name), 0, 100));
        $entry->setPropertyValue($property, $property->type === CollectionProperty::TYPE_MULTI_SELECT
            ? [...(array) $entry->propertyValue($property), $option['id']]
            : $option['id']);
        $entry->save();
        $this->schemaChanged();
    }

    public function toggleDone(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        $entry->update(['done' => ! $entry->done]);
        $this->announceReschedule($entry);
    }

    /**
     * Board drag & drop: the card lands in the column of $optionId ("" = no value) at $position.
     */
    public function moveCard(int $entryId, string $optionId, int $position): void
    {
        $collection = $this->findCollection();
        $groupProperty = $this->groupProperty($collection) ?? abort(422);
        $entry = $this->findEntry($entryId);

        $entry->setPropertyValue($groupProperty, $groupProperty->normalizeValue($optionId));
        $entry->save();
        $this->announceReschedule($entry);

        $column = $this->entries()->orderBy('position')->get()
            ->filter(fn (Item $item) => (string) $item->propertyValue($groupProperty) === (string) $entry->propertyValue($groupProperty))
            ->reject(fn (Item $item) => $item->id === $entry->id)
            ->values();
        $column->splice(max(0, min($position, $column->count())), 0, [$entry]);

        foreach ($column as $index => $item) {
            if ($item->position !== $index) {
                Item::whereKey($item->id)->update(['position' => $index]);
            }
        }
    }

    /**
     * Puts the entry's title on the household shopping list (e.g. a pantry item that runs low).
     */
    public function addToShoppingList(int $entryId): void
    {
        $entry = $this->findEntry($entryId);

        ShoppingListEntry::create([
            'household_id' => $this->householdId,
            'label' => mb_substr($entry->title, 0, 255),
            'created_by' => Auth::id(),
        ]);

        $this->dispatch('toast', message: __(':name is on the shopping list.', ['name' => $entry->title]));
    }

    /**
     * Turns the entry into an open task: it leaves this collection (its properties do not
     * belong to a task's schema), see App\Support\ConvertsToTask.
     */
    public function convertEntryToTask(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        ConvertsToTask::convert($entry);

        if ((int) $this->openEntryId === $entryId) {
            $this->closeEntry();
        }

        $this->dispatch('toast', message: __(':name is now a task.', ['name' => $entry->title]));
    }

    public function deleteEntry(int $entryId): void
    {
        $this->deleteWithUndo($this->findEntry($entryId));

        if ((int) $this->openEntryId === $entryId) {
            $this->closeEntry();
        }
    }

    // ── Copies, templates, entries below others ──────────────────────────

    public function duplicateEntry(int $entryId): void
    {
        $copy = EntryCopies::duplicate($this->findEntry($entryId), Auth::user());
        $this->openEntry($copy->id);
        $this->dispatch('toast', message: __('Copied. This is the copy.'));
    }

    public function saveEntryTemplate(int $entryId, string $name): void
    {
        if (trim($name) !== '') {
            EntryCopies::saveTemplate($this->findCollection(), $this->findEntry($entryId), $name);
            $this->dispatch('toast', message: __('Saved. You find it next to “New entry”.'));
        }
    }

    public function newFromTemplate(string $templateId): void
    {
        $collection = $this->findCollection();
        $template = collect(EntryCopies::templates($collection))->firstWhere('id', $templateId) ?? abort(404);
        $this->newEntry(blank: true);

        $values = [];

        foreach ($collection->properties as $property) {
            $moment = (new Item)->forceFill(['properties' => $template['values']])->propertySpan($property);
            $value = $property->normalizeValue($property->type === CollectionProperty::TYPE_DATE ? $moment : $template['values'][$property->id] ?? null, $this->memberIds());

            if ($value !== null) {
                $values[$property->id] = $value;
            }
        }

        $filled = array_filter($this->formValues($collection, $values), fn ($value, $id) => isset($values[$id]), ARRAY_FILTER_USE_BOTH);
        $this->form = ['title' => TitleColumn::input(TitleColumn::type($collection), $template['title']), 'values' => array_replace($this->form['values'], $filled), 'tags' => implode(', ', $template['tags']), 'body' => $template['body']];
    }

    public function toggleStandardTemplate(string $templateId): void
    {
        EntryCopies::toggleStandard($this->findCollection(), $templateId);
    }

    /**
     * Lets a template add its entry by itself, beginning with a day.
     */
    public function repeatTemplate(string $templateId, string $rule, string $from = ''): void
    {
        abort_unless(EntryRepeats::set($this->findCollection(), $templateId, $rule, $from ?: null, Auth::user()), 422);
        $this->dispatch('toast', message: $rule === '' ? __('It no longer repeats.') : __('The entry now comes by itself.'));
    }

    public function deleteEntryTemplate(string $templateId): void
    {
        EntryCopies::deleteTemplate($this->findCollection(), $templateId);
    }

    /**
     * Moves an entry below another one, or back to the top ("").
     */
    public function setEntryParent(int $entryId, string $parentId): void
    {
        $entry = $this->findEntry($entryId);
        $parent = $parentId === '' ? null : $this->findEntry((int) $parentId);
        abort_if($parent !== null && ! EntryList::mayBelongTo($entry, $parent), 422);
        $entry->update(['parent_id' => $parent?->id]);
    }

    public function addChild(int $parentId, string $title): void
    {
        $parent = $this->findEntry($parentId);
        $title = mb_substr(trim($title), 0, 255);

        if ($title === '') {
            return;
        }

        $this->newEntry();
        $this->form['title'] = $title;
        $this->formParentId = $parent->id;

        // Without required fields it is done with the title alone.
        $this->saveEntryForm();
    }

    // ── Several entries at once ──────────────────────────────────────────

    public function toggleSelecting(): void
    {
        $this->selecting = ! $this->selecting;
        $this->reset('selected', 'bulkProperty', 'bulkValue');
    }

    public function selectAll(): void
    {
        $all = $this->shownEntries($this->findCollection())->pluck('id')->all();
        $this->selected = count($this->selected) >= count($all) ? [] : $all;
    }

    public function updatedBulkProperty(): void
    {
        $this->bulkValue = '';
    }

    /**
     * @return \Illuminate\Support\Collection<int, Item>
     */
    private function selectedEntries(): \Illuminate\Support\Collection
    {
        $entries = $this->entries()->whereIn('id', array_map('intval', array_slice($this->selected, 0, 500)))->orderBy('position')->orderBy('id')->get();
        abort_if($entries->isEmpty(), 422);

        return $entries;
    }

    public function applyBulk(): void
    {
        $property = $this->findProperty((int) $this->bulkProperty);
        abort_if($property->isComputed() || $property->isFiles() || $property->type === CollectionProperty::TYPE_RELATION, 422);
        $value = $property->normalizeValue($property->type === CollectionProperty::TYPE_MULTI_SELECT ? [$this->bulkValue] : $this->bulkValue, $this->memberIds());

        if ($value === null && $this->bulkValue !== '' && $property->type !== CollectionProperty::TYPE_CHECKBOX) {
            $this->addError('bulkValue', __('This value does not fit “:name”.', ['name' => $property->name]));

            return;
        }

        $entries = $this->selectedEntries();

        foreach ($entries as $entry) {
            $entry->setPropertyValue($property, $value);
            $entry->save();
        }

        $this->reset('bulkProperty', 'bulkValue');
        $this->dispatch('toast', message: trans_choice(':count entry changed.|:count entries changed.', $entries->count()));
    }

    public function duplicateSelected(): void
    {
        $entries = $this->selectedEntries();
        $chosen = $entries->pluck('id')->all();

        // What belongs to a chosen entry is copied along with it.
        $entries->reject(fn (Item $entry) => in_array($entry->parent_id, $chosen, true))->each(fn (Item $entry) => EntryCopies::duplicate($entry, Auth::user()));
        $this->toggleSelecting();
        $this->dispatch('toast', message: __('Copied.'));
    }

    public function deleteSelected(): void
    {
        $tree = collect(EntryList::tree($this->selectedEntries()))->sortByDesc('depth');
        $tokens = $tree->map(fn (array $row) => UndoDelete::delete(Auth::user(), $row['entry']))->filter()->values();

        $this->closeEntry();
        $this->toggleSelecting();
        $this->dispatch('toast', message: trans_choice(':count entry deleted.|:count entries deleted.', $tree->count()), action: $tokens->isEmpty() ? null : ['label' => __('Undo'), 'event' => 'undo-delete', 'params' => ['token' => $tokens->implode(',')]]);
    }

    // ── Sorting by several columns ───────────────────────────────────────

    /**
     * @return list<array{column: string, direction: string}>
     */
    private function sorts(\Illuminate\Support\Collection $properties): array
    {
        return $this->sort === '' ? [] : EntryList::sanitizeSorts([['column' => $this->sort, 'direction' => $this->direction], ...$this->moreSorts], $properties);
    }

    /**
     * @param  array<int, array{column: string, direction: string}>  $sorts
     */
    private function keepSorts(array $sorts): void
    {
        $sorts = EntryList::sanitizeSorts($sorts, $this->findCollection()->properties);
        $this->sort = $sorts[0]['column'] ?? '';
        $this->direction = $sorts[0]['direction'] ?? 'asc';
        $this->moreSorts = array_slice($sorts, 1);
    }

    public function setSortStep(int $step, string $column, string $direction): void
    {
        $sorts = $this->sorts($this->findCollection()->properties);
        $sorts[$step] = ['column' => $column, 'direction' => $direction];
        $this->keepSorts(array_values($sorts));
    }

    public function addSortStep(): void
    {
        $properties = $this->findCollection()->properties;
        $sorts = $this->sorts($properties);
        $used = array_column($sorts, 'column');
        $next = collect(['title', ...$properties->pluck('id')->map(fn ($id) => (string) $id)->all()])->first(fn (string $column) => ! in_array($column, $used, true));

        if ($next !== null) {
            $this->keepSorts([...$sorts, ['column' => $next, 'direction' => 'asc']]);
        }
    }

    public function removeSortStep(int $step): void
    {
        $sorts = $this->sorts($this->findCollection()->properties);
        unset($sorts[$step]);
        $this->keepSorts(array_values($sorts));
    }

    /**
     * The entries as they are on screen: tag, filters, search, order.
     *
     * @return \Illuminate\Support\Collection<int, Item>
     */
    private function shownEntries(Collection $collection): \Illuminate\Support\Collection
    {
        $properties = $collection->properties;
        $entries = $this->entries()->with('creator', 'tags')->withCount('attachments')->orderBy('position')->orderBy('id')->get();
        // Formula columns compute from the entry's collection; share the already-loaded one.
        $entries->each(fn (Item $entry) => $entry->setRelation('collection', $collection));

        $entries = $entries->toBase()
            ->when($this->tag !== '', fn ($entries) => $entries->filter(fn (Item $entry) => $entry->tags->contains('name', $this->tag)))
            ->pipe(fn ($entries) => EntryFilters::apply($entries, EntryFilters::sanitize($this->filters, $properties), $properties, (int) Auth::id(), $this->filterMatch === 'any' ? 'or' : 'and', EntryFilters::sanitizeGroups($this->filterGroups)))
            ->when($this->hideDone && $collection->isTasks(), fn ($entries) => $entries->reject(fn (Item $entry) => $entry->done));

        if (trim($this->search) !== '') {
            $entries = EntryList::search($entries, $properties, $this->search, \App\Models\User::whereIn('id', $this->memberIds())->pluck('name', 'id')->all());
        }

        return EntryList::sort($entries, $properties, $this->sorts($properties));
    }

    public function downloadCsv(): mixed
    {
        $collection = $this->findCollection();
        $entries = $this->shownEntries($collection);
        $csv = EntryExport::csv($collection, $entries, $collection->properties, \App\Models\User::whereIn('id', $this->memberIds())->pluck('name', 'id')->all(), $this->relationNodes($collection->properties, $entries));

        return response()->streamDownload(fn () => print ($csv), \Illuminate\Support\Str::slug($collection->name, '-', 'de').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function openEntry(int $entryId): void
    {
        $this->openEntryId = (string) $this->findEntry($entryId)->id;
        $this->editingBody = false;
        $this->entryTagSuggestions = [];
        $this->letterText = null;
    }

    public function closeEntry(): void
    {
        $this->reset('openEntryId', 'editingBody', 'body', 'entryTagSuggestions', 'letterText');
    }

    /**
     * Read-only link for people outside the household.
     */
    public function createCollectionLink(): void
    {
        $collection = $this->findCollection();
        abort_if($collection->isTasks(), 404);

        if (! $collection->public_token) {
            $collection->forceFill(['public_token' => \Illuminate\Support\Str::random(40)])->save();
        }
    }

    /**
     * Validity of the share link in days from now; empty = unlimited.
     */
    public function setCollectionLinkExpiry(string $days = ''): void
    {
        abort_unless(in_array($days, ['', '7', '30', '90'], true), 422);
        $this->findCollection()->forceFill(['public_expires_at' => $days === '' ? null : now()->addDays((int) $days)])->save();
    }

    public function revokeCollectionLink(): void
    {
        $this->findCollection()->forceFill(['public_token' => null, 'public_expires_at' => null])->save();
        $this->dispatch('toast', message: __('The public link no longer works.'));
    }

    public function openCancellationLetter(): void
    {
        $collection = $this->findCollection();
        abort_unless(ContractAssistant::isContractCollection($collection), 404);

        $this->letterText = ContractAssistant::letter($collection, $this->findEntry((int) $this->openEntryId), Auth::user());
    }

    public function downloadCancellationLetter(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(ContractAssistant::isContractCollection($this->findCollection()), 404);
        $this->validate(['letterText' => ['required', 'string', 'max:20000']]);

        $entry = $this->findEntry((int) $this->openEntryId);
        $pdf = ContractAssistant::pdf((string) $this->letterText);

        return response()->streamDownload(fn () => print ($pdf), \Illuminate\Support\Str::slug(__('Cancellation').' '.$entry->title).'.pdf', ['Content-Type' => 'application/pdf']);
    }

    // ── Entry form (popup) ───────────────────────────────────────────────

    /**
     * Opens the form for a new entry, optionally pre-filled (board column, calendar day).
     */
    public function newEntry(?string $optionId = null, ?string $date = null, bool $blank = false): void
    {
        $collection = $this->findCollection();
        $usual = $blank || $optionId !== null || $date !== null ? null : collect(EntryCopies::templates($collection))->firstWhere('standard', true);

        if ($usual !== null) {
            $this->newFromTemplate($usual['id']);

            return;
        }

        $values = $collection->properties
            ->mapWithKeys(fn (CollectionProperty $property) => [$property->id => $property->normalizeValue($property->resolvedDefault(Auth::id()), $this->memberIds())])
            ->filter(fn ($value) => $value !== null)->all();

        if ($optionId !== null && $optionId !== '' && ($groupProperty = $this->groupProperty($collection))) {
            $values[$groupProperty->id] = $groupProperty->normalizeValue($optionId);
        }

        if ($date !== null && ($dateProperty = $this->dateProperty($collection))) {
            $values[$dateProperty->id] = $dateProperty->normalizeValue($date);
        }

        $this->resetValidation();
        $this->form = ['title' => '', 'values' => $this->formValues($collection, $values), 'tags' => $this->tag, 'body' => ''];
        $this->formEntryId = null;
        $this->formParentId = null;
        $this->showEntryForm = true;
    }

    public function editEntry(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        $collection = $this->findCollection();

        $this->resetValidation();
        $this->form = [
            'title' => TitleColumn::input(TitleColumn::type($collection), $entry->title),
            'values' => $this->formValues($collection, $entry->properties ?? []),
            'tags' => $entry->tags->sortBy('name')->pluck('name')->implode(', '),
            'body' => $entry->body(),
        ];
        $this->formEntryId = $entry->id;
        $this->showEntryForm = true;
        OverwriteGuard::openedList($this->getId(), $entry, 'tags', $entry->tags->pluck('name')->all());
    }

    public function closeEntryForm(): void
    {
        $this->reset('showEntryForm', 'formEntryId', 'formParentId', 'form', 'formDocuments', 'aiFillMessage');
        $this->resetValidation();
    }

    public function removeFormDocument(int $index): void
    {
        unset($this->formDocuments[$index]);
        $this->formDocuments = array_values($this->formDocuments);
    }

    /**
     * "✨ Fill in from document": the AI reads the (last) picked PDF or photo and fills empty fields.
     */
    public function fillFormFromDocument(EntryAi $ai): void
    {
        $this->aiFillMessage = null;
        $this->validate(['formDocuments' => ['array', 'max:10'], 'formDocuments.*' => Attachment::rules()]);

        $document = collect($this->formDocuments)->reverse()->first(fn ($file) => in_array($file->getMimeType(), EntryAi::MEDIA_TYPES, true));

        if (! $document) {
            $this->aiFillMessage = __('Add a PDF or a photo of the document first.');

            return;
        }

        $collection = $this->findCollection();

        try {
            $result = $ai->extract($collection, (string) file_get_contents($document->getRealPath()), $document->getMimeType());
        } catch (AiException $exception) {
            $this->aiFillMessage = $exception->getMessage();

            return;
        }

        $filled = 0;
        $formatted = $this->formValues($collection, $result['values']);

        foreach (array_keys($result['values']) as $propertyId) {
            $current = $this->form['values'][$propertyId] ?? null;

            if ($current === null || $current === '' || $current === [] || $current === false) {
                $this->form['values'][$propertyId] = $formatted[$propertyId];
                $filled++;
            }
        }

        if (trim($this->form['title']) === '' && $result['title'] !== '') {
            $this->form['title'] = TitleColumn::input(TitleColumn::type($this->findCollection()), $result['title']);
            $filled++;
        }

        if (trim($this->form['body']) === '' && $result['notes'] !== '') {
            $this->form['body'] = $result['notes'];
        }

        $this->aiFillMessage = trans_choice('Filled in :count field from the document – please check.|Filled in :count fields from the document – please check.', $filled);
    }

    /**
     * Detail popup: files are stored as soon as they are picked.
     */
    public function updatedDocumentUploads(): void
    {
        $this->validate(['documentUploads' => ['array', 'max:10'], 'documentUploads.*' => Attachment::rules()]);
        $entry = $this->findEntry((int) $this->openEntryId);

        foreach ($this->documentUploads as $upload) {
            $this->storeDocument($upload, $entry);
        }

        $this->dispatch('documents-changed');

        $this->dispatch('toast', message: trans_choice(':count document added|:count documents added', count($this->documentUploads)));
        $this->reset('documentUploads');
    }

    /**
     * Documents go to paperless when it is connected and are only linked here; pictures stay with the entry.
     */
    private function storeDocument(UploadedFile $upload, Item $entry): void
    {
        $instance = PaperlessDocuments::isDocument($upload->getClientOriginalName()) ? PaperlessDocuments::connected(Auth::user()) : null;

        if ($instance) {
            app(PaperlessDocuments::class)->attach($instance, Auth::user(), (int) $this->householdId, 'item', $entry->id, $upload);

            return;
        }

        Attachment::storeUpload($upload, (int) $this->householdId, $entry->id, (int) Auth::id());
    }

    public function deleteDocument(int $attachmentId): void
    {
        Attachment::query()
            ->where('household_id', $this->householdId)
            ->whereIn('item_id', $this->entries()->select('items.id'))
            ->find($attachmentId)
            ?->delete() ?? abort(404);
    }

    /**
     * Opens the file picker for one file/image column (the next upload is stored there).
     */
    public function pickColumn(int $propertyId): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->isFiles(), 422);
        $this->columnTargetId = $property->id;
    }

    /**
     * Files picked for the targeted file/image column of the open entry: stored and added to its value.
     */
    public function updatedColumnUpload(): void
    {
        if ($this->columnTargetId === null || $this->columnUpload === []) {
            return;
        }

        $this->validate(['columnUpload' => ['array', 'max:20'], 'columnUpload.*' => Attachment::rules()]);

        $entry = $this->findEntry((int) $this->openEntryId);
        $property = $this->findCollection()->properties->firstWhere('id', $this->columnTargetId);

        if ($property && $property->isFiles()) {
            $ids = array_values(array_filter((array) $entry->propertyValue($property), fn ($id) => is_numeric($id)));

            foreach ($this->columnUpload as $upload) {
                $ids[] = Attachment::storeUpload($upload, (int) $this->householdId, $entry->id, (int) Auth::id())->id;
            }

            $entry->setPropertyValue($property, $property->normalizeValue($ids));
            $entry->save();
            $this->dispatch('toast', message: trans_choice(':count file added|:count files added', count($this->columnUpload)));
        }

        $this->reset('columnUpload', 'columnTargetId');
    }

    /**
     * Removes one file from a file/image column of the open entry (and deletes the stored file).
     */
    public function removePropertyFile(int $propertyId, int $attachmentId): void
    {
        $entry = $this->findEntry((int) $this->openEntryId);
        $property = $this->findProperty($propertyId);
        abort_unless($property->isFiles(), 422);

        $ids = array_values(array_filter(
            (array) $entry->propertyValue($property),
            fn ($id) => (int) $id !== $attachmentId,
        ));

        $entry->setPropertyValue($property, $property->normalizeValue($ids));
        $entry->save();

        $entry->attachments()->whereKey($attachmentId)->first()?->delete();
    }

    /**
     * Downloads the current (filtered) entries of this collection as a PDF report.
     */
    public function downloadReport(): mixed
    {
        $collection = $this->findCollection();
        $properties = $collection->properties;
        $entries = $this->shownEntries($collection);
        (new \Illuminate\Database\Eloquent\Collection($entries->all()))->load('attachments');

        $pdf = CollectionReport::pdf(
            $collection,
            $entries,
            $properties,
            \App\Models\User::whereIn('id', $this->memberIds())->pluck('name', 'id')->all(),
            $this->relationNodes($properties, $entries),
        );

        return response()->streamDownload(fn () => print ($pdf), \Illuminate\Support\Str::slug($collection->name ?: __('Report')).'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /**
     * Saves the form; with $another the form stays open for the next new entry.
     */
    public function saveEntryForm(bool $another = false): void
    {
        $this->validate([
            'form.title' => ['required', 'string', 'max:255'],
            'form.tags' => ['nullable', 'string', 'max:1000'],
            'form.body' => ['nullable', 'string', 'max:100000'],
            'formDocuments' => ['array', 'max:10'],
            'formDocuments.*' => Attachment::rules(),
        ], attributes: ['form.title' => __('Title')]);

        $collection = $this->findCollection();

        if (($problem = TitleColumn::problem(TitleColumn::type($collection), $this->form['title'])) !== null) {
            $this->addError('form.title', $problem);

            return;
        }

        $missing = $collection->properties->filter(fn (CollectionProperty $property) => $property->required && ! $property->isFiles() && ! $property->isComputed()
            && $property->normalizeValue($this->form['values'][$property->id] ?? null, $this->memberIds()) === null);

        if ($missing->isNotEmpty()) {
            foreach ($missing as $property) {
                $this->addError('form.values.'.$property->id, __('Please fill in “:field”.', ['field' => $property->name]));
            }

            return;
        }

        $entry = $this->formEntryId ? $this->findEntry($this->formEntryId) : new Item([
            'household_id' => $this->householdId,
            'collection_id' => $collection->id,
            'parent_id' => $this->formParentId === null ? null : $this->findEntry($this->formParentId)->id,
            'type' => $collection->isTasks() ? Item::TYPE_TODO : Item::TYPE_ENTRY,
            'visibility' => $collection->entryVisibility(),
            'created_by' => Auth::id(),
            'position' => (int) $this->entries()->max('position') + 1,
        ]);

        $entry->title = mb_substr(trim($this->form['title']), 0, 255);

        foreach ($collection->properties as $property) {
            // File/image columns are managed in the detail view, formula columns are calculated —
            // the form never writes either.
            if ($property->isFiles() || $property->isComputed()) {
                continue;
            }

            $entry->setPropertyValue($property, $property->normalizeValue($this->form['values'][$property->id] ?? null, $this->memberIds()));
        }

        $entry->content = ['body' => (string) $this->form['body']] + ($entry->content ?? []);
        $isNew = ! $entry->exists;
        $entry->save();
        $entry->syncTagNames(explode(',', (string) $this->form['tags']));
        Attachment::attachReferencedTo($entry, Auth::user());

        foreach ($this->formDocuments as $document) {
            $this->storeDocument($document, $entry);
        }

        $this->reset('formDocuments', 'aiFillMessage');
        $this->announceReschedule($entry);

        $this->dispatch('toast', message: $isNew ? __('Entry added') : __('Changes saved'));

        if ($another && $isNew) {
            $this->newEntry();

            return;
        }

        $this->closeEntryForm();
    }

    /**
     * "+" next to a select field in the form: new option, selected right away.
     */
    public function addFormOption(int $propertyId, string $name): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->hasOptions(), 422);

        $option = $property->addOption(mb_substr(trim($name), 0, 100));
        $this->form['values'][$property->id] = $property->type === CollectionProperty::TYPE_MULTI_SELECT
            ? [...(array) ($this->form['values'][$property->id] ?? []), $option['id']]
            : $option['id'];
        $this->schemaChanged();
    }

    /**
     * Form state for every property (multi-select and relation as lists, the rest as strings).
     *
     * @param  array<int|string, mixed>  $values
     * @return array<int, mixed>
     */
    private function formValues(Collection $collection, array $values): array
    {
        return $collection->properties->mapWithKeys(function (CollectionProperty $property) use ($values) {
            $value = $values[$property->id] ?? null;

            return [$property->id => match (true) {
                in_array($property->type, [CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_RELATION], true) => array_values((array) $value),
                $property->type === CollectionProperty::TYPE_CHECKBOX => (bool) $value,
                // File/image columns are managed in the detail view, never bound in the form.
                $property->isFiles() => '',
                $property->type === CollectionProperty::TYPE_DATE => (new Item)->forceFill(['properties' => $values])->propertySpan($property) ?? '',
                default => $value === null ? '' : (string) $value,
            }];
        })->all();
    }

    public function toggleHiddenProperty(int $propertyId): void
    {
        $this->hiddenProperties = in_array($propertyId, $this->hiddenProperties, true)
            ? array_values(array_diff($this->hiddenProperties, [$propertyId]))
            : [...$this->hiddenProperties, $propertyId];
    }

    public function editBody(): void
    {
        $this->body = $this->findEntry((int) $this->openEntryId)->body();
        $this->editingBody = true;
    }

    public function saveBody(): void
    {
        $this->validate(['body' => ['nullable', 'string', 'max:100000']]);

        $entry = $this->findEntry((int) $this->openEntryId);
        $entry->update(['content' => ['body' => $this->body] + ($entry->content ?? [])]);
        Attachment::attachReferencedTo($entry, Auth::user());

        $this->editingBody = false;
    }

    /**
     * @return array{markdown: string, url: string, name: string, isImage: bool}
     */
    public function storeAttachment(): array
    {
        return $this->storeAttachmentFor($this->findEntry((int) $this->openEntryId));
    }

    public function cancelBody(): void
    {
        $this->reset('editingBody', 'body');
    }

    /**
     * Checklist items in the open entry's text (same as on pages).
     */
    public function toggleTask(int $index): void
    {
        $entry = $this->findEntry((int) $this->openEntryId);
        $body = NoteMarkdown::toggleTask($entry->body(), $index);

        if ($body !== null) {
            $entry->update(['content' => ['body' => $body] + ($entry->content ?? [])]);
        }
    }

    public function toggleEntryVisibility(int $entryId): void
    {
        $entry = $this->findEntry($entryId);
        abort_unless($entry->visibilityCanBeChangedBy(Auth::user()) && ! $this->findCollection()->isPrivate(), 403);

        $entry->update(['visibility' => $entry->isPrivate() ? Item::VISIBILITY_SHARED : Item::VISIBILITY_PRIVATE]);
    }

    // ── Filters & saved views ────────────────────────────────────────────

    /** The map service did not answer the last time. */
    public bool $mapFailed = false;

    public function setMap(bool $on): void
    {
        $this->findCollection()->update(['map_enabled' => $on]);
        $this->mapFailed = false;
    }

    /**
     * Moves entries of the timeline that begin before what they wait for is over.
     */
    public function settleTimeline(): void
    {
        $collection = $this->findCollection();
        $properties = $collection->properties->toBase();
        $relation = EntryDependencies::columns($properties)->firstWhere('id', (int) $this->dependsBy) ?? abort(422);
        $start = $this->dateProperty($collection) ?? abort(422);
        $moved = EntryDependencies::settle($this->entries()->get()->toBase(), $relation, $start, $this->endDateBy !== '' ? $properties->firstWhere('id', (int) $this->endDateBy) : null);

        $this->dispatch('toast', message: $moved === 0 ? __('Nothing could be moved. Do two entries wait for each other?') : trans_choice(':count entry moved.|:count entries moved.', $moved));
    }

    public function setChart(string $key, string $value): void
    {
        abort_unless(in_array($key, ['type', 'by', 'measure', 'calc', 'step'], true), 422);

        $collection = $this->findCollection();
        $this->chart = EntryChart::sanitize([$key => $value] + ($this->chart ?: ($collection->chart ?? [])), $collection->properties->toBase());
        $this->chartKey = '';

        // A saved view keeps its own; otherwise the collection remembers it, also inside pages.
        if ($this->activeView === '') {
            $collection->update(['chart' => $this->chart]);
        }
    }

    public function openChart(string $key): void
    {
        $this->chartKey = $this->chartKey === $key ? '' : $key;
    }

    /**
     * Looks up one more address while the map is open.
     */
    public function locateNext(): void
    {
        $collection = $this->findCollection();
        $property = $collection->properties->firstWhere('type', CollectionProperty::TYPE_ADDRESS);

        if ($collection->map_enabled && $property) {
            $this->mapFailed = ! EntryMap::locateNext($this->entries()->orderBy('id')->get()->toBase(), $property);
        }
    }

    public function addFilterGroup(): void
    {
        $group = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6));
        $this->filterGroups[$group] = 'any';
        $this->addFilter($group);
        $this->addFilter($group);
    }

    public function addFilter(string $group = ''): void
    {
        $property = $this->findCollection()->properties->first();
        $this->filters[] = ['property' => $property ? (string) $property->id : 'title', 'operator' => array_key_first(EntryFilters::operators($property)), 'value' => '', ...($group === '' ? [] : ['group' => $group])];
        $this->showFilters = true;
    }

    /**
     * Picking another property resets the operator to the first one that fits.
     */
    public function setFilterProperty(int $index, string $propertyId): void
    {
        $property = $propertyId === 'title' ? null : $this->findCollection()->properties->firstWhere('id', (int) $propertyId);
        $group = $this->filters[$index]['group'] ?? '';
        $this->filters[$index] = [...($group === '' ? [] : ['group' => $group]), 'property' => $property ? (string) $property->id : 'title', 'operator' => array_key_first(EntryFilters::operators($property ?? TitleColumn::property($this->findCollection()))), 'value' => ''];
    }

    public function removeFilter(int $index): void
    {
        unset($this->filters[$index]);
        $this->filters = array_values($this->filters);
        $this->filterGroups = array_intersect_key($this->filterGroups, array_flip(array_filter(array_column($this->filters, 'group'))));
    }

    public function saveView(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '') {
            return;
        }

        $collection = $this->findCollection();
        $view = $collection->views()->create([
            'created_by' => Auth::id(),
            'name' => $name,
            'settings' => $this->currentViewSettings(),
            'position' => (int) $collection->views()->max('position') + 1,
        ]);

        $this->activeView = (string) $view->id;
    }

    /**
     * Overwrites the active view with the current layout and filters.
     */
    public function updateView(): void
    {
        $this->findView((int) $this->activeView)->update(['settings' => $this->currentViewSettings()]);
        $this->dispatch('toast', message: __('View saved.'));
    }

    public function applyView(int $viewId): void
    {
        $view = $this->findView($viewId);

        foreach (CollectionView::SETTINGS as $key) {
            $default = (new ReflectionProperty($this, $key))->getDefaultValue();
            $this->{$key} = $view->settings[$key] ?? $default;
        }

        $this->activeView = (string) $view->id;
        $this->showFilters = false;
    }

    /**
     * Back to the plain collection (no view, no filters).
     */
    public function clearView(): void
    {
        $this->reset(...CollectionView::SETTINGS);
        $this->reset('activeView');
    }

    public function deleteView(int $viewId): void
    {
        $this->deleteWithUndo($this->findView($viewId));

        if ($this->activeView === (string) $viewId) {
            $this->reset('activeView');
        }
    }

    private function findView(int $viewId): CollectionView
    {
        return $this->findCollection()->views()->findOrFail($viewId);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentViewSettings(): array
    {
        $settings = [];

        foreach (CollectionView::SETTINGS as $key) {
            $settings[$key] = $this->{$key};
        }

        $settings['filters'] = EntryFilters::sanitize($this->filters, $this->findCollection()->properties);
        $settings['filterGroups'] = EntryFilters::sanitizeGroups($this->filterGroups);

        return $settings;
    }

    // ── Schema & settings ────────────────────────────────────────────────

    public function addProperty(): void
    {
        $this->validate([
            'newPropertyName' => ['nullable', 'string', 'max:100'],
            'newPropertyType' => ['required', Rule::in(CollectionProperty::TYPES)],
        ]);

        $collection = $this->findCollection();
        $property = $collection->properties()->create([
            'name' => trim(str_replace(['{', '}'], '', $this->newPropertyName)) ?: PropertyTypes::labels()[$this->newPropertyType],
            'type' => $this->newPropertyType,
            'options' => in_array($this->newPropertyType, [CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT], true) ? [] : null,
            'position' => (int) $collection->properties->max('position') + 1,
        ]);

        $this->reset('newPropertyName', 'newPropertyType');
        AutoNumbers::fill($property);
        $this->column = (string) $property->id;
        $this->schemaChanged();
    }

    public function openColumn(string $column): void
    {
        $this->reset('typeChange', 'newPropertyName', 'newPropertyType');
        $this->resetValidation();
        $this->column = $column;
    }

    public function closeColumn(): void
    {
        $this->reset('column', 'typeChange');
    }

    public function renameTitleColumn(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);
        $this->findCollection()->update(['title_name' => $name === '' || $name === __('Title') ? null : $name]);
        $this->schemaChanged();
    }

    public function setTitleType(string $type): void
    {
        $collection = $this->findCollection();
        $misfits = TitleColumn::misfits($collection, $type);
        abort_unless(TitleColumn::change($collection, $type), 422);
        $this->schemaChanged();

        if ($misfits > 0) {
            $this->dispatch('toast', message: trans_choice('{1} :count entry does not fit and keeps its text.|[2,*] :count entries do not fit and keep their text.', $misfits));
        }
    }

    public function setTitleSummary(string $function): void
    {
        abort_unless(TitleColumn::setSummary($this->findCollection(), $function), 422);
        $this->schemaChanged();
    }

    public function renameCollection(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name !== '') {
            $this->findCollection()->update(['name' => $name]);
            $this->collectionName = $name;
            $this->schemaChanged();
            // The sidebar shows the name, too.
            $this->js('Livewire.navigate(window.location.href)');
        }
    }

    /**
     * How the column shows its values: format, unit, decimals (numbers) or date_format, time (dates).
     */
    public function setPropertyFormat(int $propertyId, string $key, mixed $value): void
    {
        $property = $this->findProperty($propertyId);
        $property->update(['options' => (PropertyFormat::change($property, $key, $value) ?? abort(422)) ?: null]);
        $this->schemaChanged();
    }

    public function setColumnWidth(int $propertyId, string $width): void
    {
        $this->changeLayout($propertyId, 'width', $width === '' ? null : max(80, min(800, (int) $width)));
    }

    public function setColumnWrap(int $propertyId, bool $wrap): void
    {
        $this->changeLayout($propertyId, 'wrap', $wrap ?: null);
    }

    private function changeLayout(int $propertyId, string $key, int|bool|null $value): void
    {
        $property = $this->findProperty($propertyId);
        $property->update(['layout' => array_filter([...($property->layout ?? []), $key => $value]) ?: null]);
    }

    // ── Colours by rule ──────────────────────────────────────────────────

    /**
     * @param  callable(list<array<string, string>>): array<int, array<string, string>>  $change
     */
    private function changeColors(callable $change): void
    {
        $collection = $this->findCollection();
        $rules = $change(ColorRules::sanitize($collection->color_rules ?? [], $collection->properties));
        $collection->update(['color_rules' => ColorRules::sanitize($rules, $collection->properties) ?: null]);
        $this->schemaChanged();
    }

    public function closeColors(): void
    {
        $this->showColors = false;
    }

    public function addColorRule(): void
    {
        $properties = $this->findCollection()->properties;
        $first = $properties->first(fn (CollectionProperty $property) => in_array($property->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_SELECT], true)) ?? $properties->first(fn (CollectionProperty $property) => EntryFilters::operators($property) !== []);
        $this->changeColors(fn (array $rules) => [...$rules, ['property' => $first ? (string) $first->id : 'title', 'operator' => (string) array_key_first(EntryFilters::operators($first)), 'value' => '', 'color' => CollectionProperty::COLORS[(5 + count($rules)) % count(CollectionProperty::COLORS)]]]);
    }

    public function setColorRule(int $index, string $key, string $value): void
    {
        $properties = $this->findCollection()->properties;
        abort_unless(in_array($key, ['property', 'operator', 'value', 'color', 'cell'], true), 422);

        $this->changeColors(function (array $rules) use ($index, $key, $value, $properties): array {
            if (isset($rules[$index])) {
                $rules[$index][$key] = $value;

                if ($key === 'property') {
                    $rules[$index]['operator'] = (string) array_key_first(EntryFilters::operators($value === 'title' ? TitleColumn::property($this->findCollection()) : $properties->firstWhere('id', (int) $value)));
                }

                if (! in_array($key, ['color', 'value', 'cell'], true)) {
                    $rules[$index]['value'] = '';
                }
            }

            return $rules;
        });
    }

    public function removeColorRule(int $index): void
    {
        $this->changeColors(fn (array $rules) => array_values(array_diff_key($rules, [$index => true])));
    }

    /**
     * Turns the column into another kind. When values would get lost, it asks first.
     */
    public function changePropertyType(int $propertyId, string $type, bool $confirmed = false): void
    {
        $property = $this->findProperty($propertyId);
        $this->typeChange = null;

        if ($type === $property->type) {
            return;
        }

        abort_unless(in_array($type, PropertyConversion::targets($property), true), 422);
        $plan = PropertyConversion::plan($property, $type);

        if ($plan['lost'] > 0 && ! $confirmed) {
            $this->typeChange = ['type' => $type, ...$plan];

            return;
        }

        PropertyConversion::apply($property, $type);
        $this->schemaChanged();
    }

    public function keepPropertyType(): void
    {
        $this->typeChange = null;
    }

    public function sortColumn(string $column, string $direction): void
    {
        $this->sort = $column;
        $this->direction = $direction === 'desc' ? 'desc' : 'asc';
        $this->closeColumn();
    }

    /**
     * Reminder e-mail for a date property: days before the date ("" = no reminder).
     */
    public function setPropertyReminder(int $propertyId, string $days): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_DATE, 422);

        $options = $property->options ?? [];

        if ($days === '') {
            unset($options['remind_days'], $options['create_task']);
        } else {
            $options['remind_days'] = max(0, min(365, (int) $days));
        }

        $property->update(['options' => $options ?: null]);
        $this->schemaChanged();
    }

    /**
     * A date property with a reminder can also create a task before the date.
     */
    public function togglePropertyTask(int $propertyId): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->remindDays() !== null, 422);

        $options = $property->options;
        $options['create_task'] = ! $property->createsTask();
        $property->update(['options' => $options]);
        $this->schemaChanged();
    }

    /**
     * What stands below a column of the table, see ColumnSummary.
     */
    public function setPropertySummary(int $propertyId, string $function): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless(ColumnSummary::choose($property, $function), 422);
        $this->schemaChanged();
    }

    public function renameProperty(int $propertyId, string $name): void
    {
        $this->findProperty($propertyId)->rename($name);
        $this->schemaChanged();
    }

    /**
     * Stores the expression of a formula column, e.g. "{Preis} * {Menge}".
     */
    public function setPropertyFormula(int $propertyId, string $expression): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_FORMULA, 422);

        $options = $property->options ?? [];
        $options['formula'] = mb_substr(trim($expression), 0, 1000);
        $property->update(['options' => $options]);
        $this->schemaChanged();
    }

    /**
     * One setting of a button column: "label", "task", "confirm", or all its "steps".
     */
    public function setButton(int $propertyId, string $key, mixed $value): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_BUTTON && in_array($key, ['label', 'task', 'confirm', 'steps'], true), 422);

        $options = EntryButton::options($property, [$key => $value], $this->memberIds());

        if ($options === null) {
            $this->dispatch('toast', message: __('This value does not fit the column.'));

            return;
        }

        $property->update(['options' => $options ?: null]);
        $this->schemaChanged();
    }

    public function pressButton(int $entryId, int $propertyId): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_BUTTON, 422);
        $entry = $this->findEntry($entryId);
        $message = EntryButton::press($property, $entry, Auth::user(), $this->memberIds());

        $this->announceReschedule($entry);
        $this->dispatch('toast', message: $message);
    }

    /**
     * Limits a relation column to one kind, e.g. people or the entries of a collection.
     */
    public function setRelationTarget(int $propertyId, string $target): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_RELATION && array_key_exists($target, LinkTargets::relationTargets(Auth::user(), (int) $this->householdId)), 422);
        $property->update(['options' => array_filter([...($property->options ?? []), 'target' => $target]) ?: null]);
        $this->schemaChanged();
    }

    /**
     * What a lookup column shows: the relation it follows ("relation") and the value there ("field").
     */
    public function setLookup(int $propertyId, string $key, string $value): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_LOOKUP && ($options = LookupResolver::change($property, $key, $value, Auth::user(), (int) $this->householdId)) !== null, 422);
        $property->update(['options' => $options]);
        $this->schemaChanged();
    }

    /**
     * Stores one setting of a rollup column: 'relation' (a relation column id), 'target' (the name
     * of the aggregated property on the linked entries) or 'aggregate' (sum/avg/min/max/count).
     */
    public function setRollupOption(int $propertyId, string $key, string $value): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->type === CollectionProperty::TYPE_ROLLUP, 422);

        $options = $property->options ?? [];

        if ($key === 'relation') {
            $relationIds = $this->findCollection()->properties
                ->where('type', CollectionProperty::TYPE_RELATION)
                ->map(fn (CollectionProperty $relation) => (string) $relation->id)->all();
            $options['relation'] = $value === CollectionProperty::ROLLUP_CHILDREN ? $value : ($value !== '' && in_array($value, $relationIds, true) ? (int) $value : null);
        } elseif ($key === 'target') {
            $options['target'] = mb_substr(trim($value), 0, 100);
        } elseif ($key === 'aggregate') {
            $options['aggregate'] = in_array($value, CollectionProperty::ROLLUP_AGGREGATES, true) ? $value : 'sum';
        } else {
            abort(422);
        }

        $property->update(['options' => $options]);
        $this->schemaChanged();
    }

    /**
     * Moves a property one place up (-1) or down (1) in forms and views.
     */
    public function moveProperty(int $propertyId, int $direction): void
    {
        $properties = $this->findCollection()->properties->values();
        $index = $properties->search(fn (CollectionProperty $property) => $property->id === $propertyId);
        $step = $direction < 0 ? -1 : 1;
        $target = $index === false ? null : $index + $step;

        // Next to a hidden column nothing would seem to happen: go past it.
        while ($target !== null && isset($properties[$target]) && in_array($properties[$target]->id, array_map('intval', $this->hiddenProperties), true)) {
            $target += $step;
        }

        if ($target === null || ! isset($properties[$target])) {
            return;
        }

        $ordered = $properties->all();
        [$ordered[$index], $ordered[$target]] = [$ordered[$target], $ordered[$index]];

        foreach ($ordered as $position => $property) {
            if ($property->position !== $position + 1) {
                $property->update(['position' => $position + 1]);
            }
        }

        $this->schemaChanged();
    }

    public function setPropertyRequired(int $propertyId, bool $required): void
    {
        $this->findProperty($propertyId)->update(['required' => $required]);
        $this->schemaChanged();
    }

    public function setPropertyHelp(int $propertyId, string $help): void
    {
        $this->findProperty($propertyId)->update(['help' => mb_substr(trim($help), 0, 255) ?: null]);
        $this->schemaChanged();
    }

    /**
     * Prefilled value for new entries. Dates accept "today" / "today+N", persons "me".
     */
    public function setPropertyDefault(int $propertyId, mixed $value): void
    {
        $property = $this->findProperty($propertyId);
        abort_if($property->type === CollectionProperty::TYPE_RELATION, 422);

        $default = match (true) {
            $value === null || $value === '' || $value === [] => null,
            $property->type === CollectionProperty::TYPE_DATE && is_string($value) && preg_match('/^today(\+\d{1,3})?$/', $value) === 1 => $value,
            $property->type === CollectionProperty::TYPE_PERSON && $value === 'me' => 'me',
            default => $property->normalizeValue($value, $this->memberIds()),
        };

        $property->update(['default_value' => $default]);
        $this->schemaChanged();
    }

    /**
     * Removes a property and its values. Built-in task properties stay.
     */
    public function deleteProperty(int $propertyId): void
    {
        $property = $this->findProperty($propertyId);
        abort_if($property->isSystem(), 403);

        $token = CollectionHistory::deleteColumn($property, Auth::user());
        $this->dispatch('toast', message: __('Deleted: :title', ['title' => $property->name]), action: ['label' => __('Undo'), 'event' => 'undo-delete', 'params' => ['token' => $token]]);
        $this->closeColumn();

        if ($this->sort === (string) $propertyId) {
            $this->reset('sort', 'direction');
        }

        if ($this->groupBy === (string) $propertyId) {
            $this->reset('groupBy');
        }

        $this->schemaChanged();
    }

    public function addOption(int $propertyId, string $name): void
    {
        $property = $this->findProperty($propertyId);
        abort_unless($property->hasOptions() && ! $property->isSystem(), 403);

        if (trim($name) !== '') {
            $property->addOption(mb_substr(trim($name), 0, 100));
            $this->schemaChanged();
        }
    }

    public function renameOption(int $propertyId, string $optionId, string $name): void
    {
        $property = $this->findProperty($propertyId);
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '' || ! $property->option($optionId)) {
            return;
        }

        $property->update(['options' => collect($property->selectOptions())
            ->map(fn (array $option) => $option['id'] === $optionId ? ['name' => $name] + $option : $option)
            ->all()]);
        $this->schemaChanged();
    }

    /**
     * Deletes an option; entries that used it lose the value. Not for the task status.
     */
    public function deleteOption(int $propertyId, string $optionId): void
    {
        $property = $this->findProperty($propertyId);
        abort_if($property->isSystem(), 403);

        $property->update(['options' => collect($property->selectOptions())->reject(fn (array $option) => $option['id'] === $optionId)->values()->all()]);

        Item::where('collection_id', $this->collectionId)->get()->each(function (Item $item) use ($property, $optionId) {
            $value = $item->propertyValue($property);

            if ($value === $optionId || (is_array($value) && in_array($optionId, $value, true))) {
                $item->setPropertyValue($property, is_array($value) ? (array_values(array_diff($value, [$optionId])) ?: null) : null);
                $item->saveQuietly();
            }
        });

        $this->schemaChanged();
    }

    public function saveCollectionDetails(): void
    {
        $validated = $this->validate([
            'collectionName' => ['required', 'string', 'max:100'],
            'collectionIcon' => ['nullable', 'string', 'max:16'],
            'collectionDefaultView' => ['nullable', Rule::in(Collection::VIEWS)],
        ]);

        $this->findCollection()->update([
            'name' => trim($validated['collectionName']),
            'icon' => trim((string) $validated['collectionIcon']) ?: null,
            'default_view' => $validated['collectionDefaultView'] ?: null,
        ]);

        // Full navigation so the sidebar shows the new name.
        $this->redirectRoute('collections.show', ['collection' => $this->collectionId], navigate: true);
    }

    /**
     * Makes the collection one of the protected areas, or an ordinary one again. Switching it off asks
     * first (RequireVault, as the collection is still protected then).
     */
    public function toggleProtection(): void
    {
        $collection = $this->findCollection();
        abort_if($collection->system_key !== null, 422);
        $collection->update(['protected' => ! $collection->protected]);
        $this->redirectRoute('collections.show', ['collection' => $this->collectionId]);
    }

    /**
     * Saves the fields and form settings (not the entries) as a template for new collections.
     */
    #[On('collection-imported')]
    public function closeImport(): void
    {
        $this->showImport = false;
    }

    public function saveAsTemplate(string $name): void
    {
        $collection = $this->findCollection();
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '') {
            return;
        }

        CollectionTemplate::updateOrCreate(
            ['household_id' => $this->householdId, 'name' => $name],
            ['created_by' => Auth::id(), 'icon' => $collection->icon, 'definition' => CollectionTemplate::definitionOf($collection)],
        );

        $this->dispatch('toast', message: __('Saved as template “:name” – choose it under “New collection”.', ['name' => $name]));
    }

    public function deleteCollection(): void
    {
        $collection = $this->findCollection();
        abort_if($collection->system_key !== null, 403);

        $collection->delete();

        $this->redirectRoute('collections.index', navigate: true);
    }

    public function sortBy(string $column): void
    {
        if ($this->sort === $column) {
            $this->direction = $this->direction === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $column;
            $this->direction = 'asc';
        }
    }

    // ── Rendering ────────────────────────────────────────────────────────

    private function dateProperty(Collection $collection): ?CollectionProperty
    {
        $dates = $collection->properties->where('type', CollectionProperty::TYPE_DATE);

        return $dates->firstWhere('id', (int) $this->dateBy) ?? $dates->firstWhere('system_key', 'due') ?? $dates->first();
    }

    private function groupProperty(Collection $collection): ?CollectionProperty
    {
        $selects = $collection->properties->where('type', CollectionProperty::TYPE_SELECT);

        return $selects->firstWhere('id', (int) $this->groupBy) ?? $selects->first();
    }

    /**
     * Timeline/Gantt layout: each dated entry becomes a bar positioned within the full date range
     * (month columns). The optional end-date property makes a bar span start→end; otherwise it is a
     * single-day marker.
     *
     * @param  \Illuminate\Support\Collection<int, Item>  $entries
     * @return ?array{rows: array<int, array{entry: Item, left: float, width: float, startLabel: string, endLabel: ?string}>, months: array<int, array{label: string, width: float}>}
     */
    private function timelineData(\Illuminate\Support\Collection $entries, ?CollectionProperty $startProperty, ?CollectionProperty $endProperty): ?array
    {
        if (! $startProperty) {
            return null;
        }

        $dateAt = function (Item $entry, ?CollectionProperty $property): ?Carbon {
            $value = $property ? $entry->propertyValue($property) : null;

            if (! is_string($value) || trim($value) === '') {
                return null;
            }

            try {
                return Carbon::parse($value)->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        };

        $dated = $entries->filter(fn (Item $entry) => $dateAt($entry, $startProperty) !== null)->values();

        if ($dated->isEmpty()) {
            return ['rows' => [], 'months' => [], 'lines' => [], 'early' => []];
        }

        $spans = $dated->map(function (Item $entry) use ($dateAt, $startProperty, $endProperty) {
            $start = $dateAt($entry, $startProperty);
            $end = $endProperty ? $dateAt($entry, $endProperty) : (($until = $entry->propertyEnd($startProperty)) !== null ? Carbon::parse(substr($until, 0, 10)) : null);
            $end = ($end !== null && $end->gte($start)) ? $end : $start;

            return ['entry' => $entry, 'start' => $start, 'end' => $end];
        });

        $rangeStart = $spans->map(fn ($span) => $span['start'])->sort()->first()->copy()->startOfMonth();
        $rangeEnd = $spans->map(fn ($span) => $span['end'])->sort()->last()->copy()->endOfMonth();
        $totalDays = max(1, $rangeStart->diffInDays($rangeEnd) + 1);

        $rows = $spans->map(function (array $span) use ($rangeStart, $totalDays) {
            $offset = $rangeStart->diffInDays($span['start']);
            $length = $span['start']->diffInDays($span['end']) + 1;

            return [
                'entry' => $span['entry'],
                'left' => round($offset / $totalDays * 100, 3),
                'width' => round(max($length / $totalDays * 100, 1.5), 3),
                'startLabel' => $span['start']->translatedFormat('j. M Y'),
                'endLabel' => $span['end']->ne($span['start']) ? $span['end']->translatedFormat('j. M Y') : null,
            ];
        })->all();

        $months = [];
        $cursor = $rangeStart->copy();

        while ($cursor->lte($rangeEnd)) {
            $months[] = ['label' => $cursor->translatedFormat('M Y'), 'width' => round($cursor->daysInMonth / $totalDays * 100, 3)];
            $cursor->addMonthNoOverflow()->startOfMonth();
        }

        $relation = $this->dependsBy === '' ? null : EntryDependencies::columns($this->findCollection()->properties->toBase())->firstWhere('id', (int) $this->dependsBy);
        $waits = $relation ? EntryDependencies::of($dated->toBase(), $relation) : [];
        $early = EntryDependencies::tooEarly($dated->toBase(), $waits, $startProperty, $endProperty);
        $places = $dated->pluck('id')->flip();
        $lines = [];

        foreach ($waits as $id => $before) {
            foreach ($before as $first) {
                [$from, $to] = [$rows[$places[$first]], $rows[$places[$id]]];
                $lines[] = ['x1' => $from['left'] + $from['width'], 'y1' => $places[$first] * 36 + 18, 'x2' => $to['left'], 'y2' => $places[$id] * 36 + 18, 'early' => in_array($id, $early, true)];
            }
        }

        return ['rows' => $rows, 'months' => $months, 'lines' => $lines, 'early' => $early];
    }

    /**
     * Weeks (Monday first) covering the calendar month (or the one week), each day with its
     * entries and, for repeating tasks, a preview of their upcoming dates.
     *
     * @return array{month: Carbon, isWeek: bool, weekStart: Carbon, weeks: array<int, array<int, array{date: string, day: int, inMonth: bool, isToday: bool, entries: array<int, Item>, previews: array<int, Item>}>>, undated: array<int, Item>}
     */
    private function calendarData($entries, CollectionProperty $dateProperty, ?CollectionProperty $repeatProperty = null): array
    {
        $isWeek = $this->calendarRange === 'week';
        $month = $isWeek ? $this->calendarWeek()->copy()->startOfMonth() : $this->calendarMonth();
        $day = $isWeek ? $this->calendarWeek() : $month->copy()->startOfWeek(Carbon::MONDAY);
        $end = $isWeek ? $day->copy()->addDays(6) : $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $weekStart = $day->copy();
        $weeks = [];
        $byDate = [];

        // A period is on every day it covers, as far as the days are shown.
        foreach ($entries as $entry) {
            $from = (string) $entry->propertyValue($dateProperty);
            $byDate[$from][] = $entry;
            $until = min(substr((string) $entry->propertyEnd($dateProperty), 0, 10), $end->toDateString());

            for ($next = $until > $from ? Carbon::parse(max($from, $day->copy()->subDay()->toDateString()))->addDay() : null; $next !== null && $next->toDateString() <= $until; $next->addDay()) {
                $byDate[$next->toDateString()][] = $entry;
            }
        }

        $previews = [];

        if ($repeatProperty) {
            foreach ($entries as $entry) {
                $rule = $entry->propertyValue($repeatProperty);
                $date = (string) $entry->propertyValue($dateProperty);

                if ($rule && $date !== '' && ! $entry->done) {
                    foreach (Recurrence::occurrencesBetween($date, $rule, $day, $end, anchorDay: $entry->repeatAnchorDay()) as $upcoming) {
                        $previews[$upcoming][] = $entry;
                    }
                }
            }
        }


        while ($day->lte($end)) {
            $week = [];

            for ($i = 0; $i < 7; $i++) {
                $date = $day->format('Y-m-d');
                $week[] = [
                    'date' => $date,
                    'day' => $day->day,
                    'inMonth' => $isWeek || $day->month === $month->month,
                    'isToday' => $day->isToday(),
                    'entries' => $byDate[$date] ?? [],
                    'previews' => $previews[$date] ?? [],
                ];
                $day->addDay();
            }

            $weeks[] = $week;
        }

        return ['month' => $month, 'isWeek' => $isWeek, 'weekStart' => $weekStart, 'weeks' => $weeks, 'undated' => $byDate[''] ?? []];
    }

    /**
     * Titles/icons of everything the relation properties of these entries point to (visible ones only).
     *
     * @param  \Illuminate\Support\Collection<int, CollectionProperty>  $properties
     * @param  \Illuminate\Support\Collection<int, Item>  $entries
     * @return array<string, array<string, mixed>>
     */
    private function relationNodes($properties, $entries): array
    {
        LookupResolver::prepare($properties, $entries);
        $relations = $properties->where('type', CollectionProperty::TYPE_RELATION);

        if ($relations->isEmpty()) {
            return [];
        }

        $refs = $entries->flatMap(fn (Item $entry) => $relations->flatMap(fn ($property) => (array) $entry->propertyValue($property)))
            ->map(fn ($key) => Links::parseKey($key))
            ->filter()
            ->values();

        return Links::nodes($refs, Auth::user(), (int) $this->householdId);
    }

    /**
     * What each relation column points to, for filters and colour rules by one of them.
     *
     * @param  \Illuminate\Support\Collection<int, CollectionProperty>  $properties
     * @param  list<int>  $wanted  ids of the columns
     * @return array<int, array<string, string>>
     */
    private function relationChoices($properties, array $wanted): array
    {
        $relations = $properties->where('type', CollectionProperty::TYPE_RELATION)->whereIn('id', $wanted);

        if ($relations->isEmpty()) {
            return [];
        }

        $entries = $this->entries()->get(['items.id', 'items.properties', 'items.household_id', 'items.collection_id']);
        $nodes = $this->relationNodes($relations, $entries);

        return $relations->mapWithKeys(fn (CollectionProperty $relation): array => [$relation->id => $entries
            ->flatMap(fn (Item $entry): array => (array) $entry->propertyValue($relation))->unique()->filter(fn (mixed $key): bool => is_string($key) && isset($nodes[$key]))
            ->mapWithKeys(fn (string $key): array => [$key => $nodes[$key]['icon'].' '.$nodes[$key]['title']])->sortBy(fn (string $name): string => mb_strtolower($name))->all()])->all();
    }

    /** How many entries the feed shows. */
    public int $feedLimit = 20;

    public function with(): array
    {
        $collection = $this->findCollection();
        $properties = $collection->properties;
        $groupProperty = $this->groupProperty($collection);
        $dateProperty = $this->dateProperty($collection);
        $view = in_array($this->viewMode, Collection::VIEWS, true)
            ? $this->viewMode
            : $collection->startView();

        $addressProperty = $properties->firstWhere('type', CollectionProperty::TYPE_ADDRESS);

        if (($view === 'chart' && EntryChart::dividers($properties->toBase())->isEmpty()) || ($view === 'map' && ! $addressProperty) || ($view === 'board' && ! $groupProperty) || (in_array($view, ['calendar', 'timeline'], true) && ! $dateProperty)) {
            $view = 'table';
        }

        $endDateProperty = $this->endDateBy !== '' ? $properties->firstWhere('id', (int) $this->endDateBy) : null;

        $hidden = array_map('intval', $this->hiddenProperties);
        $visibleProperties = $properties->reject(fn (CollectionProperty $property) => in_array($property->id, $hidden, true))->values();

        $entries = $this->shownEntries($collection);

        // The feed is read like news: the newest on top, unless sorted by hand.
        if ($view === 'feed' && $this->sort === '') {
            $entries = $entries->sortByDesc(fn (Item $entry): string => $entry->created_at.'-'.str_pad((string) $entry->id, 12, '0', STR_PAD_LEFT))->values();
        }

        $feed = $view === 'feed' ? $entries->take($this->feedLimit) : collect();

        $colorRules = ColorRules::sanitize($collection->color_rules ?? [], $properties);

        $openEntry = $this->openEntryId !== '' && ctype_digit($this->openEntryId)
            ? $this->entries()->with('creator', 'tags', 'attachments')->find((int) $this->openEntryId)
            : null;

        $openEntry?->setRelation('collection', $collection);
        $relationNodes = $this->relationNodes($properties, $entries->concat($openEntry ? [$openEntry] : []));

        return [
            'collection' => $collection,
            'isContracts' => ContractAssistant::isContractCollection($collection),
            'properties' => $properties,
            'visibleProperties' => $visibleProperties,
            'memberNames' => \App\Models\User::whereIn('id', $this->memberIds())->pluck('name', 'id')->all(),
            'formEntry' => $this->showEntryForm && $this->formEntryId ? $this->entries()->find($this->formEntryId) : null,
            'entries' => $entries->values(),
            'currentView' => $view,
            'dateProperty' => $dateProperty,
            'dateProperties' => $properties->where('type', CollectionProperty::TYPE_DATE)->values(),
            'calendar' => $view === 'calendar' ? $this->calendarData($entries->values(), $dateProperty, $collection->isTasks() ? $collection->systemProperty('repeat') : null) : null,
            'addressProperty' => $addressProperty,
            'canChart' => EntryChart::dividers($properties->toBase())->isNotEmpty(),
            'hasPictures' => $view === 'gallery' || $properties->contains(fn (CollectionProperty $property): bool => $property->type === CollectionProperty::TYPE_IMAGE),
            'drawn' => $view === 'chart' ? EntryChart::of($entries->values()->toBase(), $properties->toBase(), $this->chart ?: $collection->chart, \App\Models\User::whereIn('id', $this->memberIds())->pluck('name', 'id')->all()) : null,
            'covers' => match ($view) {
                'gallery' => EntryCovers::of($entries->values()->toBase(), $properties->toBase()),
                'feed' => EntryCovers::of($feed->toBase(), $properties->toBase()),
                default => [],
            },
            'feed' => $feed,
            'map' => $view === 'map' && $collection->map_enabled ? EntryMap::of($entries->values()->toBase(), $addressProperty, $colorRules === [] ? [] : ColorRules::colors($entries, $properties, $colorRules, (int) Auth::id())) : null,
            'dependsColumns' => $view === 'timeline' ? EntryDependencies::columns($properties->toBase()) : collect(),
            'timeline' => $view === 'timeline' ? $this->timelineData($entries->values(), $dateProperty, $endDateProperty) : null,
            'groupProperty' => $groupProperty,
            'tableGroupProperty' => $this->groupBy === '' ? null : $properties->first(fn (CollectionProperty $property) => $property->id === (int) $this->groupBy && in_array($property->type, EntryList::GROUPABLE, true)),
            'groupProperties' => $properties->filter(fn (CollectionProperty $property) => in_array($property->type, EntryList::GROUPABLE, true))->values(),
            'sortSteps' => $this->sorts($properties),
            'colorRules' => $colorRules,
            'cellColors' => $colorRules === [] || $view !== 'table' ? [] : ColorRules::cells($entries, $properties, $colorRules, (int) Auth::id()),
            'entryColors' => $colorRules === [] ? [] : ColorRules::colors($entries, $properties, $colorRules, (int) Auth::id()),
            'entryTemplates' => EntryCopies::templates($collection),
            'openChildren' => $openEntry ? $this->entries()->where('parent_id', $openEntry->id)->orderBy('position')->orderBy('id')->get() : collect(),
            'parentChoices' => $openEntry ? $this->entries()->whereKeyNot($openEntry->id)->orderBy('title')->limit(500)->get(['id', 'title', 'parent_id', 'collection_id']) : collect(),
            'selectProperties' => $properties->where('type', CollectionProperty::TYPE_SELECT)->values(),
            'members' => \App\Models\User::whereIn('id', $this->memberIds())->orderBy('name')->get(['id', 'name']),
            'openEntry' => $openEntry,
            'savedViews' => $collection->views,
            'aiAvailable' => BrainAi::isConfigured(),
            'documentAiAvailable' => EntryAi::isConfigured(),
            'activeViewModel' => $this->activeView !== '' ? $collection->views->firstWhere('id', (int) $this->activeView) : null,
            'parentPage' => $collection->parent_id === null || $this->embed !== null ? null : Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->ofType(Item::TYPE_NOTE)->find($collection->parent_id, ['id', 'title', 'icon']),
            'titleColumn' => $titleColumn = TitleColumn::property($collection),
            'filterRows' => collect($this->filters)->map(function ($filter) use ($properties, $titleColumn) {
                $property = ($filter['property'] ?? 'title') === 'title' ? null : $properties->firstWhere('id', (int) $filter['property']);

                return ['filter' => $filter, 'property' => $property, 'operators' => EntryFilters::operators($property ?? $titleColumn)];
            })->all(),
            'relationNodes' => $relationNodes,
            'relationChoices' => $this->relationChoices($properties, array_map(fn (array $rule): int => (int) ($rule['property'] ?? 0), [...$this->filters, ...$colorRules])),
            'showsProtected' => $collection->protected || Links::anyProtected($relationNodes),
            'collectionTags' => \App\Models\Tag::query()
                ->whereHas('items', fn ($items) => $items->whereIn('items.id', $this->entries()->select('items.id')))
                ->orderBy('name')
                ->pluck('name'),
            'openEntryHtml' => $openEntry ? NoteMarkdown::toHtml($openEntry, Auth::user(), interactiveTasks: true) : null,
            'propertyTypes' => PropertyTypes::labels(),
            'typeIcons' => PropertyTypes::ICONS,
            'pageTitles' => $this->editingBody
                ? Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->ofType(Item::TYPE_NOTE)->orderBy('title')->pluck('title')->unique()->values()->all()
                : [],
        ];
    }
}; ?>

<div @class(['page-live' => $embed !== null]) @if ($showsProtected) data-vault-content @endif>
    @if ($embed === null)
        <x-slot name="header">
            <x-page-header :title="__('Collections')" />
        </x-slot>
    @endif

    <div @class(['py-6 sm:py-8' => $embed === null])>
        <div @class(['space-y-4', 'max-w-7xl mx-auto px-4 sm:px-6 lg:px-8' => $embed === null, 'p-3' => $embed !== null])>

            @if ($embed !== null)
                @include('collections.partials.embed-bar')
            @else
            @if ($parentPage)
                <a href="{{ route('pages.index', ['item' => $parentPage->id]) }}" wire:navigate class="inline-flex min-h-9 items-center gap-1 text-sm text-gray-500 hover:underline dark:text-gray-400">{{ $parentPage->displayIcon() }} {{ $parentPage->title }} ›</a>
            @endif
            {{-- Title bar --}}
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="flex min-w-0 max-w-full items-center gap-2 text-2xl font-bold text-gray-900 dark:text-gray-100">
                    <span aria-hidden="true">{{ $collection->displayIcon() }}</span>
                    <x-inline-title :value="$collection->name" save="$wire.renameCollection(name)" :max="100" :label="__('Name of the collection')" />
                    @if ($collection->system_key === null)
                        <x-audience-badge :model="$collection->loadMissing('shareGroups')" class="text-sm" />
                    @elseif ($collection->isPrivate())
                        <x-private-badge />
                    @endif
                </h1>

                <div class="flex flex-wrap items-center gap-2">
                    @php
                        $views = array_filter([
                            'cards' => '▦ '.__('Cards'),
                            'list' => '☰ '.__('List'),
                            'table' => '▤ '.__('Table'),
                            'board' => $selectProperties->isNotEmpty() ? '▥ '.__('Board') : null,
                            'calendar' => $dateProperty ? '📅 '.__('Calendar') : null,
                            'timeline' => $dateProperty ? '📊 '.__('Timeline') : null,
                            'map' => $addressProperty ? '🗺️ '.__('Map') : null,
                            'chart' => $canChart ? '📈 '.__('Diagram') : null,
                            'gallery' => $hasPictures ? '🖼️ '.__('Gallery') : null,
                            'feed' => '📰 '.__('Feed'),
                        ]);
                    @endphp
                    @if (count($views) > 1)
                        {{-- On phones one field instead of a row of buttons that does not fit. --}}
                        <select wire:change="$set('viewMode', $event.target.value)" aria-label="{{ __('View') }}" class="min-w-0 rounded-full border-gray-300 py-2 text-sm font-medium dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 sm:hidden">
                            @foreach ($views as $viewKey => $viewLabel)
                                <option value="{{ $viewKey }}" @selected($currentView === $viewKey)>{{ $viewLabel }}</option>
                            @endforeach
                        </select>
                        <div class="hidden rounded-md border border-gray-300 dark:border-gray-600 overflow-hidden text-sm sm:inline-flex" role="group" aria-label="{{ __('View') }}">
                            @if ($collection->isTasks())
                                <a href="{{ route('tasks.index') }}" wire:navigate class="bg-white px-3 py-1.5 text-gray-700 dark:bg-gray-800 dark:text-gray-300">✅ {{ __('Task list') }}</a>
                            @endif
                            @foreach ($views as $viewKey => $viewLabel)
                                <button type="button" wire:click="$set('viewMode', '{{ $viewKey }}')" @class(['px-3 py-1.5', 'bg-indigo-600 text-white' => $currentView === $viewKey, 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300' => $currentView !== $viewKey]) aria-pressed="{{ $currentView === $viewKey ? 'true' : 'false' }}">{{ $viewLabel }}</button>
                            @endforeach
                        </div>
                    @endif
                    @if (in_array($currentView, ['table', 'cards', 'list', 'gallery', 'feed'], true) && $properties->isNotEmpty())
                        <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
                            <x-secondary-button type="button" x-on:click="open = ! open" ::aria-expanded="open">👁 {{ __('Fields') }}{{ $hiddenProperties !== [] ? ' ('.$visibleProperties->count().'/'.$properties->count().')' : '' }}</x-secondary-button>
                            <div x-show="open" x-cloak class="absolute end-0 z-30 mt-1 w-60 rounded-lg bg-white dark:bg-gray-800 p-2 shadow-lg ring-1 ring-gray-200 dark:ring-gray-700">
                                <p class="px-2 pb-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Shown in this view') }}</p>
                                @foreach ($properties as $property)
                                    <div wire:key="field-toggle-{{ $property->id }}" class="flex items-center">
                                    <label class="flex min-w-0 flex-1 items-center gap-2 rounded-sm px-2 py-1.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                                        <input type="checkbox" @checked(! in_array($property->id, array_map('intval', $hiddenProperties), true)) wire:click="toggleHiddenProperty({{ $property->id }})" class="rounded-sm border-gray-300 dark:border-gray-600 text-indigo-600" />
                                        <span class="truncate text-gray-700 dark:text-gray-200">{{ $property->name }}</span>
                                    </label>
                                    <button type="button" x-on:click="open = false" wire:click="openColumn('{{ $property->id }}')" class="p-2 text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200" aria-label="{{ __('Edit column') }}: {{ $property->name }}"><x-icon name="pencil" class="h-4 w-4" /></button>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    <x-dropdown width="w-60">
                        <x-slot name="trigger">
                            <x-secondary-button type="button" title="{{ __('More') }}" aria-label="{{ __('More') }}"><x-icon name="ellipsis-horizontal" class="h-5 w-5" /></x-secondary-button>
                        </x-slot>
                        <x-slot name="content">
                            <button type="button" wire:click="$toggle('showSettings')" class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">⚙ {{ __('Settings') }}</button>
                            <button type="button" wire:click="$set('showColors', true)" class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">🎨 {{ __('Colour by rule') }}@if ($colorRules !== []) ({{ count($colorRules) }})@endif</button>
                            <a href="{{ route('collections.compare', $collection) }}" wire:navigate class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">⇄ {{ __('Compare') }}</a>
                            <button type="button" wire:click="$set('showImport', true)" class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">⬆ {{ __('Import CSV or Excel') }}</button>
                            @if (\App\Support\SourceAi::isConfigured() && $collection->system_key === null)
                                <a href="{{ route('brain.convert', ['wish' => 'table', 'into' => $collection->id]) }}" wire:navigate class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">📷 {{ __('Add from a photo or text') }}</a>
                            @endif
                            <button type="button" wire:click="downloadCsv" class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">⬇ {{ __('Export for Excel (CSV)') }}</button>
                            <button type="button" wire:click="downloadReport" wire:loading.attr="disabled" wire:target="downloadReport" class="flex w-full items-center gap-2 px-4 py-2.5 text-start text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600">📄 {{ __('Download report as PDF') }}</button>
                        </x-slot>
                    </x-dropdown>
                </div>
            </div>

            @include('collections.partials.settings')
            @endif

            @if ($embed === null || $showTools)
            {{-- Saved views and filters --}}
            <div class="flex items-center gap-1 overflow-x-auto border-b border-gray-200 pb-2 pt-1 [scrollbar-width:none] dark:border-gray-700 sm:flex-wrap [&>*]:shrink-0" role="tablist" aria-label="{{ __('Views') }}">
                <button type="button" role="tab" aria-selected="{{ $activeView === '' ? 'true' : 'false' }}" wire:click="clearView" @class(['rounded-md px-3 py-1 text-sm', 'bg-indigo-600 text-white dark:bg-indigo-500' => $activeView === '', 'text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700' => $activeView !== ''])>{{ __('All') }}</button>
                @foreach ($savedViews as $savedView)
                    <span wire:key="view-{{ $savedView->id }}" class="group inline-flex items-center">
                        <button type="button" role="tab" aria-selected="{{ $activeView === (string) $savedView->id ? 'true' : 'false' }}" wire:click="applyView({{ $savedView->id }})" @class(['rounded-md px-3 py-1 text-sm', 'bg-indigo-600 text-white dark:bg-indigo-500' => $activeView === (string) $savedView->id, 'text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700' => $activeView !== (string) $savedView->id])>{{ $savedView->name }}</button>
                        <button type="button" wire:click="deleteView({{ $savedView->id }})" class="px-1 text-xs text-gray-500 dark:text-gray-400 opacity-0 group-hover:opacity-100 focus:opacity-100 hover:text-red-600" aria-label="{{ __('Delete view :name', ['name' => $savedView->name]) }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                    </span>
                @endforeach
                <span class="flex-1"></span>
                <button type="button" wire:click="$toggle('showFilters')" @class(['rounded-md px-3 py-1 text-sm ring-1', 'bg-indigo-50 text-indigo-700 ring-indigo-300 dark:bg-indigo-900/40 dark:text-indigo-200' => $filterRows !== [], 'text-gray-600 dark:text-gray-300 ring-gray-300 dark:ring-gray-600' => $filterRows === []]) aria-expanded="{{ $showFilters ? 'true' : 'false' }}">
                    ⚲ {{ __('Filter') }}@if ($filterRows !== []) ({{ count($filterRows) }})@endif
                </button>
                <button type="button" wire:click="$toggle('showSorts')" @class(['rounded-md px-3 py-1 text-sm ring-1', 'bg-indigo-50 text-indigo-700 ring-indigo-300 dark:bg-indigo-900/40 dark:text-indigo-200' => $sortSteps !== [], 'text-gray-600 dark:text-gray-300 ring-gray-300 dark:ring-gray-600' => $sortSteps === []]) aria-expanded="{{ $showSorts ? 'true' : 'false' }}">
                    ↕ {{ __('Sort entries') }}@if ($sortSteps !== []) ({{ count($sortSteps) }})@endif
                </button>
                @if ($currentView === 'table')
                    <button type="button" wire:click="toggleSelecting" @class(['rounded-md px-3 py-1 text-sm ring-1', 'bg-indigo-600 text-white ring-indigo-600' => $selecting, 'text-gray-600 dark:text-gray-300 ring-gray-300 dark:ring-gray-600' => ! $selecting]) aria-pressed="{{ $selecting ? 'true' : 'false' }}">☑ {{ __('Choose entries') }}</button>
                @endif
                @if ($activeViewModel)
                    <button type="button" wire:click="updateView" class="rounded-md px-3 py-1 text-sm text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700">💾 {{ __('Update view') }}</button>
                @endif
                <button type="button" x-data x-on:click="const name = window.prompt(@js(__('Name of the view, e.g. “My tasks this week”:'))); if (name && name.trim()) { $wire.saveView(name.trim()) }" class="rounded-md px-3 py-1 text-sm text-indigo-600 dark:text-indigo-400 hover:bg-gray-100 dark:hover:bg-gray-700">+ {{ __('Save as view') }}</button>
            </div>

            @if ($showSorts)
                @include('collections.partials.sorts')
            @endif

            @if ($showFilters || $filterRows !== [])
                @include('collections.partials.filters')
            @endif

            @if ($collectionTags->isNotEmpty())
                <div class="flex flex-wrap items-center gap-1" aria-label="{{ __('Filter by tag') }}">
                    @foreach ($collectionTags as $tagName)
                        <button type="button" wire:key="tag-filter-{{ $tagName }}" wire:click="$set('tag', @js($tag === $tagName ? '' : $tagName))" aria-pressed="{{ $tag === $tagName ? 'true' : 'false' }}" @class(['rounded-full px-2 py-0.5 text-xs', 'bg-indigo-600 text-white' => $tag === $tagName, 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300' => $tag !== $tagName])>#{{ $tagName }}</button>
                    @endforeach
                </div>
            @endif

            {{-- Toolbar --}}
            <div class="flex flex-wrap items-center gap-3">
                @if ($embed === null)
                <div class="flex shrink-0 items-center gap-1">
                    <x-primary-button type="button" wire:click="newEntry">＋ {{ $collection->isTasks() ? __('New task') : __('New entry') }}</x-primary-button>
                    @if ($entryTemplates !== [])
                        @include('collections.partials.entry-templates')
                    @endif
                </div>
                <form wire:submit="addEntry()" class="hidden flex-1 min-w-[14rem] gap-2 sm:flex">
                    <x-text-input id="new-entry-title" wire:model="newTitle" class="block w-full" placeholder="{{ __('Quick add: just type a title … (#tags optional)') }}" aria-label="{{ __('Quick add') }}" />
                    <x-voice-button for="new-entry-title" :submit="true" />
                    <x-secondary-button type="submit" class="shrink-0">{{ __('Add') }}</x-secondary-button>
                </form>
                @endif
                @include('collections.partials.steps')
                <x-text-input wire:model.live.debounce.300ms="search" type="search" class="block w-40 min-w-0 flex-1 sm:w-48 sm:flex-none" placeholder="{{ __('Filter...') }}" aria-label="{{ __('Filter') }}" />
                @if ($collection->isTasks())
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        <input type="checkbox" wire:model.live="hideDone" class="rounded-sm border-gray-300 dark:border-gray-600 text-indigo-600" />
                        {{ __('Hide done') }}
                    </label>
                @endif
                @if ($currentView === 'board' && $selectProperties->count() > 1)
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Group by') }}
                        <select wire:model.live="groupBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                            @foreach ($selectProperties as $selectProperty)
                                <option value="{{ $selectProperty->id }}">{{ $selectProperty->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @elseif ($currentView === 'table' && $groupProperties->isNotEmpty())
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Group by') }}
                        <select wire:model.live="groupBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                            <option value="">{{ __('No grouping') }}</option>
                            @foreach ($groupProperties as $selectProperty)
                                <option value="{{ $selectProperty->id }}">{{ $selectProperty->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>
            @endif
            <x-input-error :messages="$errors->get('newTitle')" />

            @php
                $toneClasses = [
                    'danger' => 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300',
                    'warning' => 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200',
                    'success' => 'text-green-700 dark:text-green-400',
                    'muted' => 'text-gray-500 dark:text-gray-400',
                    'normal' => 'text-gray-700 dark:text-gray-200',
                ];
                $deadlineProperty = $visibleProperties->first(fn ($property) => $property->type === \App\Models\CollectionProperty::TYPE_DATE && ($property->remindDays() !== null || $property->system_key === 'due'))
                    ?? $visibleProperties->firstWhere('type', \App\Models\CollectionProperty::TYPE_DATE);
                $badgeProperty = $visibleProperties->firstWhere('type', \App\Models\CollectionProperty::TYPE_SELECT);
                $sumProperties = $visibleProperties->where('type', \App\Models\CollectionProperty::TYPE_NUMBER);
            @endphp

            @if (in_array($currentView, ['cards', 'list'], true) && $entries->isNotEmpty())
                {{-- Summary: count and sums --}}
                <div class="flex flex-wrap items-center gap-x-5 gap-y-1 px-1 text-sm text-gray-500 dark:text-gray-400">
                    <span>{{ trans_choice(':count entry|:count entries', $entries->count()) }}</span>
                    @foreach ($sumProperties as $sumProperty)
                        @php $sum = $entries->sum(fn ($entry) => is_numeric($entry->propertyValue($sumProperty)) ? (float) $entry->propertyValue($sumProperty) : 0) @endphp
                        <span wire:key="sum-{{ $sumProperty->id }}">Σ {{ $sumProperty->name }}: <strong class="text-gray-800 dark:text-gray-100">{{ \App\Support\Collections\PropertyFormat::number($sumProperty, (float) $sum) }}</strong></span>
                    @endforeach
                </div>
            @endif

            @if ($currentView === 'cards')
                {{-- Cards --}}
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @forelse ($entries as $entry)
                        @php
                            $badge = $badgeProperty ? \App\Support\PropertyDisplay::format($badgeProperty, $entry) : null;
                            $deadline = $deadlineProperty ? \App\Support\PropertyDisplay::format($deadlineProperty, $entry) : null;
                            $rows = $visibleProperties
                                ->reject(fn ($property) => $property->is($badgeProperty) || $property->is($deadlineProperty))
                                ->map(fn ($property) => ['property' => $property, 'display' => \App\Support\PropertyDisplay::format($property, $entry, $memberNames, $relationNodes)])
                                ->filter(fn ($row) => $row['display'] !== null)
                                ->take(5);
                            $isDone = $collection->isTasks() && $entry->done;
                        @endphp
                        <button type="button" wire:key="card-{{ $entry->id }}" wire:click="openEntry({{ $entry->id }})" class="group flex flex-col gap-3 rounded-2xl bg-white p-4 text-start {{ isset($entryColors[$entry->id]) ? 'e11-tint-'.$entryColors[$entry->id] : '' }} shadow-xs ring-1 ring-gray-200 transition hover:shadow-md hover:ring-indigo-300 dark:bg-gray-800 dark:ring-gray-700 dark:hover:ring-indigo-500">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p @class(['font-semibold leading-snug break-words', 'line-through text-gray-500 dark:text-gray-400' => $isDone, 'text-gray-900 dark:text-gray-100' => ! $isDone])>{{ $entry->title }}</p>
                                    @if ($entry->tags->isNotEmpty() || ($entry->isPrivate() && ! $collection->isPrivate()))
                                        <p class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-indigo-600 dark:text-indigo-300">
                                            @foreach ($entry->tags->sortBy('name') as $entryTag)
                                                <span>#{{ $entryTag->name }}</span>
                                            @endforeach
                                            @if ($entry->isPrivate() && ! $collection->isPrivate())
                                                <x-private-badge />
                                            @endif
                                        </p>
                                    @endif
                                </div>
                                <span class="flex shrink-0 items-center gap-1.5">
                                    @if ($entry->attachments_count > 0)
                                        <span class="text-xs text-gray-500 dark:text-gray-400" title="{{ __('Documents') }}">📎 {{ $entry->attachments_count }}</span>
                                    @endif
                                    @if ($badge)
                                        <x-option-badge :option="$badge['options'][0]" />
                                    @endif
                                </span>
                            </div>

                            @if ($rows->isNotEmpty())
                                <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                                    @foreach ($rows as $row)
                                        <dt class="text-gray-500 dark:text-gray-400">{{ $row['property']->name }}</dt>
                                        <dd class="min-w-0 truncate {{ $toneClasses[$row['display']['tone']] ?? '' }}">
                                            @if ($row['display']['options'] !== [])
                                                <span class="inline-flex flex-wrap gap-1">@foreach ($row['display']['options'] as $option)<x-option-badge :option="$option" />@endforeach</span>
                                            @else
                                                {{ $row['display']['text'] }}
                                            @endif
                                        </dd>
                                    @endforeach
                                </dl>
                            @endif

                            @if ($deadline)
                                <p class="mt-auto flex flex-wrap items-center gap-x-2 rounded-lg px-3 py-2 text-sm {{ $deadline['tone'] === 'normal' ? 'bg-gray-50 text-gray-700 dark:bg-gray-900/40 dark:text-gray-200' : $toneClasses[$deadline['tone']] }}">
                                    <span aria-hidden="true">{{ $deadlineProperty->remindDays() !== null ? '🔔' : '📅' }}</span>
                                    <span class="text-xs opacity-80">{{ $deadlineProperty->name }}</span>
                                    <span class="font-medium">{{ $deadline['text'] }}</span>
                                    <span class="text-xs opacity-80">· {{ $deadline['hint'] }}</span>
                                </p>
                            @endif
                        </button>
                    @empty
                        <div class="sm:col-span-2 xl:col-span-3 rounded-2xl border-2 border-dashed border-gray-200 p-10 text-center dark:border-gray-700">
                            <p class="text-gray-500 dark:text-gray-400">{{ $search !== '' ? __('No entries match your filter.') : __('No entries yet.') }}</p>
                            <x-primary-button type="button" wire:click="newEntry" class="mt-3">＋ {{ __('New entry') }}</x-primary-button>
                        </div>
                    @endforelse
                </div>
            @elseif ($currentView === 'list')
                {{-- List --}}
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs ring-1 ring-gray-200 dark:divide-gray-700 dark:bg-gray-800 dark:ring-gray-700">
                    @forelse ($entries as $entry)
                        @php
                            $deadline = $deadlineProperty ? \App\Support\PropertyDisplay::format($deadlineProperty, $entry) : null;
                            $secondary = $visibleProperties
                                ->reject(fn ($property) => $property->is($deadlineProperty))
                                ->map(fn ($property) => \App\Support\PropertyDisplay::format($property, $entry, $memberNames, $relationNodes))
                                ->filter()
                                ->take(3);
                            $isDone = $collection->isTasks() && $entry->done;
                        @endphp
                        <li wire:key="list-{{ $entry->id }}" @class(['e11-tint-'.($entryColors[$entry->id] ?? '') => isset($entryColors[$entry->id])])>
                            <button type="button" wire:click="openEntry({{ $entry->id }})" class="flex w-full items-center gap-3 px-4 py-3 text-start hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                <div class="min-w-0 flex-1">
                                    <p @class(['truncate font-medium', 'line-through text-gray-500 dark:text-gray-400' => $isDone, 'text-gray-900 dark:text-gray-100' => ! $isDone])>{{ $entry->title }}{{ $entry->attachments_count > 0 ? ' 📎' : '' }}</p>
                                    @if ($secondary->isNotEmpty())
                                        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                            @foreach ($secondary as $display)
                                                @if ($display['options'] !== [])
                                                    @foreach ($display['options'] as $option)<x-option-badge :option="$option" />@endforeach
                                                @else
                                                    <span>{{ $display['text'] }}</span>
                                                @endif
                                                @if (! $loop->last)<span aria-hidden="true">·</span>@endif
                                            @endforeach
                                        </p>
                                    @endif
                                </div>
                                @if ($deadline)
                                    <span class="shrink-0 rounded-full px-2.5 py-1 text-xs {{ $deadline['tone'] === 'normal' ? 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' : $toneClasses[$deadline['tone']] }}" title="{{ $deadlineProperty->name }}: {{ $deadline['text'] }}">{{ $deadline['text'] }} · {{ $deadline['hint'] }}</span>
                                @endif
                                <span class="text-gray-300 dark:text-gray-600" aria-hidden="true">›</span>
                            </button>
                        </li>
                    @empty
                        <li class="p-10 text-center">
                            <p class="text-gray-500 dark:text-gray-400">{{ $search !== '' ? __('No entries match your filter.') : __('No entries yet.') }}</p>
                            <x-primary-button type="button" wire:click="newEntry" class="mt-3">＋ {{ __('New entry') }}</x-primary-button>
                        </li>
                    @endforelse
                </ul>
            @elseif ($currentView === 'table')
                {{-- Table --}}
                <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl overflow-x-auto {{ $embed !== null ? 'max-h-[70vh] overflow-y-auto ring-1 ring-gray-200 dark:ring-gray-700' : '' }}" x-data="{ closed: [], toggle(id) { this.closed = this.closed.includes(id) ? this.closed.filter((other) => other !== id) : [...this.closed, id] } }">
                    <table class="min-w-full text-sm">
                        <thead class="border-b border-gray-200 dark:border-gray-700 text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                @if ($selecting)
                                    <th class="w-10 px-3 py-2"><input type="checkbox" wire:click.prevent="selectAll" @checked($entries->isNotEmpty() && count($selected) >= $entries->count()) wire:key="select-all-{{ count($selected) }}" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" aria-label="{{ __('Choose all') }}" /></th>
                                @endif
                                @if ($collection->isTasks())
                                    <th class="w-10 px-3 py-2"><span class="sr-only">{{ __('Done') }}</span></th>
                                @endif
                                <th class="sticky start-0 z-10 min-w-[9rem] bg-white px-3 py-2 dark:bg-gray-800 sm:min-w-[14rem]">
                                    <button type="button" wire:click="openColumn('title')" title="{{ __('Edit column') }}" class="group -ms-2 flex items-center whitespace-nowrap gap-1.5 rounded-lg px-2 py-1 text-sm font-medium normal-case tracking-normal text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-gray-100">
                                        <span class="shrink-0 text-gray-400" aria-hidden="true">{!! \App\Support\Symbols::html($typeIcons[$titleColumn->type] ?? '🔤') !!}</span>
                                        <span class="max-w-[14rem] truncate">{{ $collection->titleName() }}</span>
                                        @if ($sort === 'title')<span class="text-indigo-600 dark:text-indigo-400" title="{{ $direction === 'asc' ? __('Ascending') : __('Descending') }}">{{ $direction === 'asc' ? '↑' : '↓' }}</span>@endif
                                        <x-icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400 group-hover:text-gray-700 dark:group-hover:text-gray-200" stroke-width="2" />
                                    </button>
                                </th>
                                @foreach ($visibleProperties as $property)
                                    <th class="relative px-3 py-2 {{ $property->width() ? '' : 'min-w-[10rem]' }}" @if ($property->width()) style="width: {{ $property->width() }}px; min-width: {{ $property->width() }}px; max-width: {{ $property->width() }}px" @endif wire:key="th-{{ $property->id }}-{{ $property->width() }}">
                                        <span x-data="e11ColumnWidth((width) => $wire.setColumnWidth({{ $property->id }}, String(width)))" x-on:pointerdown.stop.prevent="start($event)" class="absolute inset-y-1 end-0 hidden w-1.5 cursor-col-resize rounded-full hover:bg-indigo-400 sm:block" title="{{ __('Pull to change the width') }}" aria-hidden="true"></span>
                                        <button type="button" wire:click="openColumn('{{ $property->id }}')" title="{{ __('Edit column') }}" class="group -ms-2 flex items-center whitespace-nowrap gap-1.5 rounded-lg px-2 py-1 text-sm font-medium normal-case tracking-normal text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-gray-100">
                                            <span class="shrink-0 text-gray-400" aria-hidden="true">{!! \App\Support\Symbols::html($typeIcons[$property->type] ?? '') !!}</span>
                                            <span class="max-w-[14rem] truncate">{{ $property->name }}</span>
                                            @if ($sort === (string) $property->id)<span class="text-indigo-600 dark:text-indigo-400" title="{{ $direction === 'asc' ? __('Ascending') : __('Descending') }}">{{ $direction === 'asc' ? '↑' : '↓' }}</span>@endif
                                            <x-icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400 group-hover:text-gray-700 dark:group-hover:text-gray-200" stroke-width="2" />
                                        </button>
                                    </th>
                                @endforeach
                                @if ($collection->system_key === null)
                                    <th class="w-10 px-3 py-2">
                                        <button type="button" wire:click="openColumn('new')" title="{{ __('Add column') }}" class="whitespace-nowrap rounded-lg px-2 py-1 text-sm font-medium normal-case tracking-normal text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-gray-200">＋ {{ __('Column') }}</button>
                                    </th>
                                @endif
                                <th class="w-10 px-3 py-2"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        @php $undoFiles = \App\Support\UndoDelete::withFiles($entries); @endphp
                        @php $tableColspan = $visibleProperties->count() + ($collection->isTasks() ? 3 : 2) + ($collection->system_key === null ? 1 : 0) + ($selecting ? 1 : 0); @endphp
                        @if ($entries->isEmpty())
                            <tbody>
                                <tr>
                                    <td colspan="{{ $tableColspan }}" class="px-3 py-6 text-center text-gray-500 dark:text-gray-400">
                                        {{ $search !== '' ? __('No entries match your filter.') : __('No entries yet.') }}
                                    </td>
                                </tr>
                            </tbody>
                        @elseif ($tableGroupProperty)
                            @foreach (\App\Support\Collections\EntryList::groups($entries, $tableGroupProperty, $memberNames) as $tableGroup)
                                @php $groupKey = 'group-'.$tableGroupProperty->id.'-'.($tableGroup['id'] ?: 'none'); @endphp
                                <tbody wire:key="{{ $groupKey }}" class="divide-y divide-gray-100 border-t border-gray-100 dark:divide-gray-700 dark:border-gray-700">
                                    <tr class="bg-gray-50 dark:bg-gray-900/40">
                                        <td colspan="{{ $tableColspan }}" class="px-3 py-1">
                                            <button type="button" x-on:click="toggle('{{ $groupKey }}')" :aria-expanded="! closed.includes('{{ $groupKey }}')" class="sticky start-3 inline-flex min-h-[2rem] items-center gap-2 text-sm font-semibold text-gray-700 dark:text-gray-200">
                                                <span class="transition-transform" :class="closed.includes('{{ $groupKey }}') && '-rotate-90'"><x-icon name="chevron-down" class="h-4 w-4" stroke-width="2" /></span>
                                                @if ($tableGroup['option'])<x-option-badge :option="$tableGroup['option']" />@else{{ $tableGroup['label'] }}@endif
                                                <span class="font-normal text-gray-500 dark:text-gray-400">{{ $tableGroup['entries']->count() }}@if (($groupLine = \App\Support\Collections\ColumnSummary::line($tableGroup['entries'], $visibleProperties, $properties)) !== '') · {{ $groupLine }}@endif</span>
                                            </button>
                                        </td>
                                    </tr>
                                    @foreach (\App\Support\Collections\EntryList::tree($tableGroup['entries']) as $row)
                                        @include('collections.partials.table-row', ['entry' => $row['entry'], 'above' => [$groupKey, ...$row['above']]])
                                    @endforeach
                                </tbody>
                            @endforeach
                        @else
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach (\App\Support\Collections\EntryList::tree($entries) as $row)
                                    @include('collections.partials.table-row', ['entry' => $row['entry'], 'above' => $row['above']])
                                @endforeach
                            </tbody>
                        @endif
                        @if ($entries->isNotEmpty() && ($visibleProperties->isNotEmpty() || $titleColumn->type !== 'text'))
                            <tfoot class="border-t-2 border-gray-200 dark:border-gray-700 text-xs text-gray-600 dark:text-gray-300">
                                <tr>
                                    @if ($selecting)
                                        <td></td>
                                    @endif
                                    @if ($collection->isTasks())
                                        <td></td>
                                    @endif
                                    <td class="sticky start-0 z-10 bg-white px-3 py-2 font-medium dark:bg-gray-800">
                                        <span class="relative block">
                                            @php $summary = \App\Support\Collections\ColumnSummary::text($titleColumn, $entries, $properties); @endphp
                                            <span class="flex items-center gap-1 whitespace-nowrap">{{ $summary ?? trans_choice(':count entry|:count entries', $entries->count()) }}@if ($titleColumn->type !== 'text')<x-icon name="chevron-down" class="h-3 w-3 text-gray-400" stroke-width="2" />@endif</span>
                                            @if ($titleColumn->type !== 'text')
                                                @include('collections.partials.summary-select', ['property' => $titleColumn, 'save' => 'setTitleSummary($event.target.value)'])
                                            @endif
                                        </span>
                                    </td>
                                    @foreach ($visibleProperties as $property)
                                        @if ($property->type === \App\Models\CollectionProperty::TYPE_BUTTON)
                                            <td wire:key="tf-{{ $property->id }}"></td>
                                            @continue
                                        @endif
                                        @php $summary = \App\Support\Collections\ColumnSummary::text($property, $entries, $properties); $summaryKey = \App\Support\Collections\ColumnSummary::current($property).\App\Support\Collections\ColumnSummary::rounding($property); @endphp
                                        <td class="relative px-3 py-2" wire:key="tf-{{ $property->id }}-{{ $summaryKey }}">
                                            {{-- The native list lies invisibly on top, so one tap opens it everywhere. --}}
                                            <span class="flex items-center gap-1 whitespace-nowrap {{ $summary === null ? 'text-gray-400 dark:text-gray-500' : 'font-semibold' }}">{{ $summary ?? __('Calculate') }}<x-icon name="chevron-down" class="h-3 w-3 text-gray-400" stroke-width="2" /></span>
                                            @include('collections.partials.summary-select', ['save' => 'setPropertySummary('.$property->id.', $event.target.value)'])
                                        </td>
                                    @endforeach
                                    <td></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            @elseif ($currentView === 'calendar')
                {{-- Calendar --}}
                <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-3 sm:p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button" wire:click="changeMonth(-1)" class="rounded-md border border-gray-300 dark:border-gray-600 px-2 py-1 text-sm" aria-label="{{ $calendar['isWeek'] ? __('Previous week') : __('Previous month') }}">‹</button>
                            <h2 class="min-w-[10rem] text-center font-semibold text-gray-900 dark:text-gray-100">
                                @if ($calendar['isWeek'])
                                    {{ $calendar['weekStart']->translatedFormat('j. M') }} – {{ $calendar['weekStart']->copy()->addDays(6)->translatedFormat('j. M Y') }}
                                    <span class="text-xs font-normal text-gray-500">· {{ __('Week :number', ['number' => $calendar['weekStart']->isoWeek()]) }}</span>
                                @else
                                    {{ $calendar['month']->translatedFormat('F Y') }}
                                @endif
                            </h2>
                            <button type="button" wire:click="changeMonth(1)" class="rounded-md border border-gray-300 dark:border-gray-600 px-2 py-1 text-sm" aria-label="{{ $calendar['isWeek'] ? __('Next week') : __('Next month') }}">›</button>
                            <button type="button" wire:click="currentMonth" class="text-sm text-indigo-600 dark:text-indigo-400 underline">{{ __('Today') }}</button>
                            <div class="inline-flex rounded-md ring-1 ring-gray-300 dark:ring-gray-600 text-sm" role="group" aria-label="{{ __('Calendar range') }}">
                                <button type="button" wire:click="setCalendarRange('month')" aria-pressed="{{ $calendar['isWeek'] ? 'false' : 'true' }}" @class(['rounded-s-md px-2 py-1', 'bg-indigo-600 text-white' => ! $calendar['isWeek'], 'text-gray-700 dark:text-gray-300' => $calendar['isWeek']])>{{ __('Month') }}</button>
                                <button type="button" wire:click="setCalendarRange('week')" aria-pressed="{{ $calendar['isWeek'] ? 'true' : 'false' }}" @class(['rounded-e-md px-2 py-1', 'bg-indigo-600 text-white' => $calendar['isWeek'], 'text-gray-700 dark:text-gray-300' => ! $calendar['isWeek']])>{{ __('Week') }}</button>
                            </div>
                        </div>
                        @if ($dateProperties->count() > 1)
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                {{ __('Date field') }}
                                <select wire:model.live="dateBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                                    @foreach ($dateProperties as $candidate)
                                        <option value="{{ $candidate->id }}" @selected($candidate->id === $dateProperty->id)>{{ $candidate->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    </div>

                    <div class="grid grid-cols-7 text-center text-xs font-medium uppercase text-gray-500 dark:text-gray-400">
                        @foreach ([__('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat'), __('Sun')] as $weekday)
                            <div class="py-1">{{ $weekday }}</div>
                        @endforeach
                    </div>
                    <div class="grid grid-cols-7 border-s border-t border-gray-200 dark:border-gray-700">
                        @foreach ($calendar['weeks'] as $week)
                            @foreach ($week as $day)
                                <div
                                    wire:key="day-{{ $day['date'] }}"
                                    @class([
                                        'group relative border-e border-b border-gray-200 dark:border-gray-700 p-1',
                                        'min-h-[5.5rem]' => ! $calendar['isWeek'],
                                        'min-h-[16rem]' => $calendar['isWeek'],
                                        'bg-gray-50 dark:bg-gray-900/40' => ! $day['inMonth'],
                                    ])
                                >
                                    <div class="flex items-center justify-between">
                                        <span @class([
                                            'inline-flex h-6 w-6 items-center justify-center rounded-full text-xs',
                                            'bg-indigo-600 text-white font-semibold' => $day['isToday'],
                                            'text-gray-700 dark:text-gray-300' => ! $day['isToday'] && $day['inMonth'],
                                            'text-gray-500 dark:text-gray-400' => ! $day['isToday'] && ! $day['inMonth'],
                                        ])>{{ $day['day'] }}</span>
                                        <button
                                            type="button"
                                            wire:click="newEntry(null, '{{ $day['date'] }}')"
                                            class="px-1 text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 sm:opacity-0 sm:group-hover:opacity-100 focus:opacity-100"
                                            title="{{ __('New entry on this day') }}"
                                        >+</button>
                                    </div>
                                    <ul
                                        x-sort="$wire.moveToDate($item, '{{ $day['date'] }}')"
                                        x-sort:group="calendar-{{ $collection->id }}"
                                        class="mt-0.5 min-h-[2rem] space-y-0.5"
                                    >
                                        @foreach ($day['entries'] as $calendarEntry)
                                            <x-calendar-chip :entry="$calendarEntry" :collection="$collection" :group-property="$groupProperty" />
                                        @endforeach
                                    </ul>
                                    @foreach ($day['previews'] as $previewEntry)
                                        <button type="button" wire:key="preview-{{ $day['date'] }}-{{ $previewEntry->id }}" wire:click="openEntry({{ $previewEntry->id }})" class="mt-0.5 flex w-full items-center gap-1 truncate rounded-sm border border-dashed border-indigo-200 dark:border-indigo-800 px-1.5 py-0.5 text-start text-xs text-indigo-400 dark:text-indigo-300/70" title="{{ __('Repeats: :title', ['title' => $previewEntry->title]) }}">
                                            <span aria-hidden="true">↻</span><span class="truncate">{{ $previewEntry->title }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endforeach
                        @endforeach
                    </div>

                    <div class="mt-4">
                        <h3 class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ __('Without :name', ['name' => $dateProperty->name]) }} ({{ count($calendar['undated']) }})</h3>
                        <ul
                            x-sort="$wire.moveToDate($item, '')"
                            x-sort:group="calendar-{{ $collection->id }}"
                            class="mt-1 max-h-48 min-h-[2.25rem] space-y-0.5 overflow-y-auto rounded-md border border-dashed border-gray-300 dark:border-gray-600 p-1 sm:max-w-sm"
                        >
                            @foreach ($calendar['undated'] as $calendarEntry)
                                <x-calendar-chip :entry="$calendarEntry" :collection="$collection" :group-property="$groupProperty" />
                            @endforeach
                        </ul>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Drag entries onto a day to give them a date.') }}</p>
                    </div>
                </section>
            @elseif ($currentView === 'map')
                @include('collections.partials.map')
            @elseif ($currentView === 'chart')
                @include('collections.partials.chart')
            @elseif ($currentView === 'gallery')
                @include('collections.partials.gallery')
            @elseif ($currentView === 'feed')
                @include('collections.partials.feed')
            @elseif ($currentView === 'timeline')
                {{-- Timeline / Gantt --}}
                <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-3 sm:p-4 space-y-3">
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($dateProperties->count() > 1)
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                {{ __('Start date') }}
                                <select wire:model.live="dateBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                                    @foreach ($dateProperties as $candidate)
                                        <option value="{{ $candidate->id }}" @selected($candidate->id === $dateProperty?->id)>{{ $candidate->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                {{ __('End date') }}
                                <select wire:model.live="endDateBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                                    <option value="">{{ __('none (single day)') }}</option>
                                    @foreach ($dateProperties as $candidate)
                                        <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        @if ($dependsColumns->isNotEmpty())
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                {{ __('Waits for') }}
                                <select wire:model.live="dependsBy" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 text-sm">
                                    <option value="">{{ __('nothing') }}</option>
                                    @foreach ($dependsColumns as $candidate)
                                        <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    </div>
                    @if (($timeline['early'] ?? []) !== [])
                        <div class="flex flex-wrap items-center gap-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-200" role="status">
                            <span class="min-w-0 flex-1">{{ trans_choice(':count entry begins before what it waits for is over.|:count entries begin before what they wait for is over.', count($timeline['early'])) }}</span>
                            <x-secondary-button type="button" wire:click="settleTimeline">{{ __('Move them back') }}</x-secondary-button>
                        </div>
                    @endif

                    @if (! $timeline || $timeline['rows'] === [])
                        <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No entries with a date in this view yet.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <div class="min-w-[48rem]">
                                <div class="flex border-b border-gray-200 pb-1 text-xs font-medium text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                    @foreach ($timeline['months'] as $month)
                                        <div class="shrink-0 border-s border-gray-100 ps-1 dark:border-gray-700" style="width: {{ $month['width'] }}%">{{ $month['label'] }}</div>
                                    @endforeach
                                </div>
                                <div class="relative mt-1">
                                @if ($timeline['lines'] !== [])
                                    <svg viewBox="0 0 100 {{ count($timeline['rows']) * 36 }}" preserveAspectRatio="none" class="pointer-events-none absolute inset-x-0 top-0 w-full" style="height: {{ count($timeline['rows']) * 36 }}px" aria-hidden="true">
                                        @foreach ($timeline['lines'] as $line)
                                            <path d="M{{ $line['x1'] }} {{ $line['y1'] }}V{{ $line['y2'] }}H{{ $line['x2'] }}" fill="none" stroke="{{ $line['early'] ? 'var(--color-red-500)' : 'var(--color-gray-400)' }}" stroke-width="2" vector-effect="non-scaling-stroke" />
                                        @endforeach
                                    </svg>
                                @endif
                                <ul class="space-y-1">
                                    @foreach ($timeline['rows'] as $row)
                                        <li wire:key="tl-{{ $row['entry']->id }}" class="relative h-8">
                                            <div class="absolute inset-y-0 flex items-center" style="left: {{ $row['left'] }}%; width: {{ $row['width'] }}%">
                                                <button type="button" wire:click="openEntry({{ $row['entry']->id }})" class="flex h-6 w-full items-center gap-1 overflow-hidden rounded-md {{ in_array($row['entry']->id, $timeline['early'], true) ? 'bg-red-600 hover:bg-red-700' : 'bg-indigo-500/90 hover:bg-indigo-600' }} px-2 text-xs font-medium text-white" title="{{ $row['entry']->title }} · {{ $row['startLabel'] }}{{ $row['endLabel'] ? ' – '.$row['endLabel'] : '' }}">
                                                    @if ($row['width'] >= 12)<span class="truncate">{{ $row['entry']->title }}</span>@else<span class="sr-only">{{ $row['entry']->title }}</span>@endif
                                                </button>
                                                {{-- Too narrow for its title: it stands next to the bar, on the side with room. --}}
                                                @if ($row['width'] < 12)<span aria-hidden="true" @class(['pointer-events-none absolute whitespace-nowrap rounded-sm bg-white/80 px-1.5 text-xs font-medium text-gray-700 dark:bg-gray-800/80 dark:text-gray-200', 'start-full ms-1' => $row['left'] + $row['width'] < 80, 'end-full me-1' => $row['left'] + $row['width'] >= 80])>{{ $row['entry']->title }}</span>@endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                                </div>
                            </div>
                        </div>
                    @endif
                </section>
            @else
                {{-- Board --}}
                @php
                    $columns = collect($groupProperty->selectOptions())->map(fn ($option) => ['id' => $option['id'], 'option' => $option])
                        ->push(['id' => '', 'option' => null]);
                @endphp
                <div class="flex gap-4 overflow-x-auto pb-4 -mx-4 px-4 sm:mx-0 sm:px-0 snap-x">
                    @foreach ($columns as $column)
                        @php $cards = $entries->filter(fn ($entry) => (string) $entry->propertyValue($groupProperty) === $column['id']); @endphp
                        @continue($column['id'] === '' && $cards->isEmpty())
                        <section wire:key="column-{{ $groupProperty->id }}-{{ $column['id'] ?: 'none' }}" class="w-72 shrink-0 snap-start rounded-lg bg-gray-200/60 dark:bg-gray-800/60 p-2">
                            <header class="flex items-center justify-between px-1 pb-2">
                                @if ($column['option'])
                                    <x-option-badge :option="$column['option']" />
                                @else
                                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('No :name', ['name' => $groupProperty->name]) }}</span>
                                @endif
                                <span class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $cards->count() }}
                                    @if (($numberProperty = $properties->firstWhere('type', \App\Models\CollectionProperty::TYPE_NUMBER)) && ($sum = $numberProperty->aggregate($cards)) !== null)
                                        · Σ {{ $sum }}
                                    @endif
                                </span>
                            </header>

                            <ul
                                x-sort="$wire.moveCard($item, @js($column['id']), $position)"
                                x-sort:group="board-{{ $groupProperty->id }}"
                                class="min-h-[3rem] space-y-2"
                            >
                                @foreach ($cards as $card)
                                    <li
                                        x-sort:item="{{ $card->id }}"
                                        wire:key="card-{{ $card->id }}"
                                        class="cursor-grab rounded-md bg-white dark:bg-gray-800 p-3 shadow-xs ring-1 ring-gray-200 dark:ring-gray-700 hover:ring-indigo-300"
                                    >
                                        <button type="button" wire:click="openEntry({{ $card->id }})" x-sort:ignore @class(['block w-full text-start text-sm font-medium', 'line-through text-gray-500 dark:text-gray-400' => $collection->isTasks() && $card->done, 'text-gray-900 dark:text-gray-100' => ! ($collection->isTasks() && $card->done)])>
                                            {{ $card->title }}
                                        </button>
                                        <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                            @if ($card->isPrivate() && ! $collection->isPrivate())
                                                <x-private-badge />
                                            @endif
                                            @foreach ($card->tags->sortBy('name') as $cardTag)
                                                <span class="text-indigo-600 dark:text-indigo-300">#{{ $cardTag->name }}</span>
                                            @endforeach
                                            @foreach ($properties as $property)
                                                @continue($property->id === $groupProperty->id)
                                                @php $value = $card->propertyValue($property); @endphp
                                                @continue($value === null)
                                                @switch($property->type)
                                                    @case(\App\Models\CollectionProperty::TYPE_SELECT)
                                                        @if ($option = $property->option($value))
                                                            <x-option-badge :option="$option" />
                                                        @endif
                                                        @break
                                                    @case(\App\Models\CollectionProperty::TYPE_MULTI_SELECT)
                                                        @foreach ((array) $value as $optionId)
                                                            @if ($option = $property->option($optionId))
                                                                <x-option-badge :option="$option" />
                                                            @endif
                                                        @endforeach
                                                        @break
                                                    @case(\App\Models\CollectionProperty::TYPE_RELATION)
                                                        @foreach ((array) $value as $key)
                                                            @if ($node = $relationNodes[$key] ?? null)
                                                                <span class="rounded-sm bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5">{{ $node['icon'] }} {{ $node['title'] }}</span>
                                                            @endif
                                                        @endforeach
                                                        @break
                                                    @case(\App\Models\CollectionProperty::TYPE_DATE)
                                                        <span @class(['rounded-sm bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5', 'text-red-600 dark:text-red-400 font-medium' => $property->system_key === 'due' && ! $card->done && $value < now()->toDateString()])>
                                                            📅 {{ isset($property->options['date_format']) || $card->propertyTime($property) !== null || $card->propertyEnd($property) !== null ? \App\Support\Collections\PropertyFormat::entryDate($property, $card) : \Illuminate\Support\Carbon::parse($value)->translatedFormat('j. M') }}
                                                        </span>
                                                        @break
                                                    @case(\App\Models\CollectionProperty::TYPE_PERSON)
                                                        <span class="rounded-sm bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5">👤 {{ $members->firstWhere('id', $value)?->name ?? '—' }}</span>
                                                        @break
                                                    @case(\App\Models\CollectionProperty::TYPE_CHECKBOX)
                                                        <span>☑ {{ $property->name }}</span>
                                                        @break
                                                    @default
                                                        <span class="truncate max-w-full">{{ $property->name }}: {{ \App\Support\PropertyDisplay::format($property, $card)['text'] ?? '' }}</span>
                                                @endswitch
                                            @endforeach
                                        </div>
                                    </li>
                                @endforeach
                            </ul>

                            <form x-data="{ title: '' }" x-on:submit.prevent="if (title.trim()) { $wire.addEntry(@js($column['id'] ?: null), title); title = '' }" class="mt-2 flex items-center gap-1">
                                <input x-model="title" type="text" placeholder="+ {{ __('New') }}" aria-label="{{ __('New entry in this column') }}" class="block w-full rounded-md border-transparent bg-transparent text-sm placeholder-gray-500 focus:border-indigo-500 focus:bg-white dark:focus:bg-gray-900 focus:ring-indigo-500" />
                                <button type="button" wire:click="newEntry(@js($column['id'] ?: null))" class="shrink-0 rounded-md px-2 py-1 text-xs text-gray-500 hover:bg-white dark:hover:bg-gray-800" title="{{ __('New entry with form') }}" aria-label="{{ __('New entry with form') }}">⤢</button>
                            </form>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- Entry detail (popup) --}}
    @if ($openEntry && ! $showEntryForm)
        @php
            $fileProperties = $properties->filter(fn ($property) => $property->isFiles())->values();
            $details = $properties->reject(fn ($property) => $property->isFiles() || $property->type === \App\Models\CollectionProperty::TYPE_BUTTON)
                ->map(fn ($property) => ['property' => $property, 'display' => \App\Support\PropertyDisplay::format($property, $openEntry, $memberNames, $relationNodes)]);
            $filled = $details->filter(fn ($row) => $row['display'] !== null);
            $emptyCount = $details->count() - $filled->count();
            $detailTones = [
                'danger' => 'text-red-700 dark:text-red-300',
                'warning' => 'text-amber-700 dark:text-amber-300',
                'success' => 'text-green-700 dark:text-green-400',
                'muted' => 'text-gray-500 dark:text-gray-400',
                'normal' => 'text-gray-900 dark:text-gray-100',
            ];
        @endphp
        <x-sheet close="closeEntry" :label="$openEntry->title" wire:key="entry-sheet-{{ $openEntry->id }}">
            <x-slot:header>
                <span aria-hidden="true">{{ $collection->displayIcon() }}</span>
                <span class="truncate">{{ $collection->name }}</span>
                @if ($openEntry->isPrivate() && ! $collection->isPrivate())
                    <x-private-badge />
                @endif
            </x-slot:header>

            <div class="space-y-6">
                <div class="flex items-start gap-3">
                    @if ($collection->isTasks())
                        <button type="button" wire:click="toggleDone({{ $openEntry->id }})" role="checkbox" aria-checked="{{ $openEntry->done ? 'true' : 'false' }}" aria-label="{{ __('Mark as done') }}" @class([
                            'mt-1.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 text-sm',
                            'border-green-600 bg-green-600 text-white' => $openEntry->done,
                            'border-gray-300 hover:bg-green-50 dark:border-gray-500' => ! $openEntry->done,
                        ])>{{ $openEntry->done ? '✓' : '' }}</button>
                    @endif
                    <h2 @class(['text-2xl font-bold leading-tight break-words', 'line-through text-gray-500 dark:text-gray-400' => $collection->isTasks() && $openEntry->done, 'text-gray-900 dark:text-gray-100' => ! ($collection->isTasks() && $openEntry->done)])><x-inline-title :value="$openEntry->title" :save="'$wire.updateTitle('.$openEntry->id.', name)'" :label="$collection->titleName()" wire:key="title-{{ $openEntry->id }}" /></h2>
                    @if (($titleHref = \App\Support\Collections\TitleColumn::href($openEntry)) !== null)
                        <a href="{{ $titleHref }}" @if (str_starts_with($titleHref, 'http')) target="_blank" rel="noopener noreferrer" @endif class="mt-1 inline-block text-sm text-indigo-700 underline dark:text-indigo-300">{{ str_starts_with($titleHref, 'tel:') ? __('Call') : (str_starts_with($titleHref, 'mailto:') ? __('Write an email') : __('Open web page')) }}</a>
                    @endif
                </div>

                @if (($entryButtons = $properties->where('type', \App\Models\CollectionProperty::TYPE_BUTTON))->isNotEmpty())
                    <div class="flex flex-wrap gap-2">
                        @foreach ($entryButtons as $property)<x-property-input :property="$property" :item="$openEntry" :members="$members" wire:key="detail-button-{{ $property->id }}" />@endforeach
                    </div>
                @endif

                @if ($filled->isNotEmpty())
                    <dl class="grid gap-3 sm:grid-cols-2">
                        @foreach ($filled as $row)
                            <div wire:key="detail-{{ $row['property']->id }}" @class(['rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-900/40', 'sm:col-span-2' => in_array($row['property']->type, [\App\Models\CollectionProperty::TYPE_MULTI_SELECT, \App\Models\CollectionProperty::TYPE_RELATION, \App\Models\CollectionProperty::TYPE_TEXT, \App\Models\CollectionProperty::TYPE_LONG_TEXT], true) && mb_strlen($row['display']['text']) > 40])>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400"><button type="button" wire:click="openColumn('{{ $row['property']->id }}')" title="{{ __('Edit column') }}" class="uppercase hover:text-indigo-600 hover:underline dark:hover:text-indigo-400">{{ $row['property']->name }}</button></dt>
                                <dd class="mt-1 {{ $detailTones[$row['display']['tone']] ?? '' }}">
                                    @if ($row['display']['options'] !== [])
                                        <span class="inline-flex flex-wrap gap-1.5">@foreach ($row['display']['options'] as $option)<x-option-badge :option="$option" />@endforeach</span>
                                    @elseif ($row['display']['url'])
                                        <a href="{{ $row['display']['url'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 underline dark:text-indigo-400">{{ $row['display']['text'] }} ↗</a>
                                    @elseif ($row['display']['nodes'] !== [])
                                        <span class="inline-flex flex-wrap gap-1.5">
                                            @foreach ($row['display']['nodes'] as $node)
                                                <a href="{{ $node['url'] }}" wire:navigate class="rounded-full bg-white px-2.5 py-0.5 text-sm ring-1 ring-gray-200 hover:ring-indigo-300 dark:bg-gray-800 dark:ring-gray-700">{{ $node['icon'] }} {{ $node['title'] }}</a>
                                            @endforeach
                                        </span>
                                    @else
                                        <span class="font-medium">{{ $row['display']['text'] }}</span>
                                        @if ($row['display']['hint'])
                                            <span class="text-sm opacity-80">· {{ $row['display']['hint'] }}</span>
                                        @endif
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
                @include('collections.partials.entry-children')

                @if ($emptyCount > 0)
                    <button type="button" wire:click="editEntry({{ $openEntry->id }})" class="-mt-3 text-sm text-gray-500 dark:text-gray-400 hover:text-indigo-600">{{ trans_choice(':count empty field – fill in|:count empty fields – fill in', $emptyCount) }} →</button>
                @endif

                @foreach ($fileProperties as $fileProperty)
                    @php $columnFiles = $openEntry->attachments->whereIn('id', array_filter((array) $openEntry->propertyValue($fileProperty), 'is_numeric')); @endphp
                    <section wire:key="file-column-{{ $fileProperty->id }}">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $fileProperty->type === \App\Models\CollectionProperty::TYPE_IMAGE ? '🖼️' : '📎' }} {{ $fileProperty->name }}</h3>
                            @if ($columnTargetId === $fileProperty->id)
                                <label class="cursor-pointer text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                                    {{ __('Choose files …') }}
                                    <input type="file" multiple autofocus x-init="$el.click()" wire:model="columnUpload" accept="{{ $fileProperty->type === \App\Models\CollectionProperty::TYPE_IMAGE ? 'image/*,video/*' : '.'.implode(',.', \App\Models\Attachment::EXTENSIONS) }}" class="sr-only" />
                                </label>
                            @else
                                <button type="button" wire:click="pickColumn({{ $fileProperty->id }})" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">+ {{ __('Add') }}</button>
                            @endif
                        </div>
                        <p wire:loading wire:target="columnUpload" class="text-xs text-gray-500">{{ __('Uploading …') }}</p>
                        @if ($columnFiles->isNotEmpty())
                            @if ($fileProperty->type === \App\Models\CollectionProperty::TYPE_IMAGE)
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($columnFiles->sortByDesc('id') as $file)
                                        <div wire:key="colfile-{{ $file->id }}" class="group relative">
                                            @if ($file->isVideo())
                                                <video src="{{ $file->url() }}" controls class="h-24 w-24 rounded-lg object-cover ring-1 ring-gray-200 dark:ring-gray-700"></video>
                                            @else
                                                <a href="{{ $file->url() }}" target="_blank" rel="noopener">
                                                    @if ($file->isImage())
                                                        <img src="{{ $file->url() }}" alt="{{ $file->original_name }}" class="h-24 w-24 rounded-lg object-cover ring-1 ring-gray-200 dark:ring-gray-700" loading="lazy" />
                                                    @else
                                                        <span class="flex h-24 w-24 items-center justify-center rounded-lg bg-gray-50 text-2xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">📎</span>
                                                    @endif
                                                </a>
                                            @endif
                                            <button type="button" wire:click="removePropertyFile({{ $fileProperty->id }}, {{ $file->id }})" wire:confirm="{{ __('Remove this file?') }}" class="absolute -right-1.5 -top-1.5 h-5 w-5 rounded-full bg-gray-700 text-xs text-white opacity-0 group-hover:opacity-100" aria-label="{{ __('Remove') }}">×</button>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <ul class="grid gap-2 sm:grid-cols-2">
                                    @foreach ($columnFiles->sortByDesc('id') as $file)
                                        <li wire:key="colfile-{{ $file->id }}" class="group flex items-center gap-3 rounded-xl bg-gray-50 p-2 dark:bg-gray-900/40">
                                            <a href="{{ $file->url() }}" target="_blank" rel="noopener" class="flex min-w-0 flex-1 items-center gap-3">
                                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" aria-hidden="true">{{ $file->isPdf() ? '📄' : ($file->isImage() ? '🖼️' : '📎') }}</span>
                                                <span class="min-w-0">
                                                    <span class="block truncate text-sm font-medium text-gray-800 dark:text-gray-100">{{ $file->original_name }}</span>
                                                    <span class="block text-xs text-gray-500">{{ $file->sizeLabel() }}</span>
                                                </span>
                                            </a>
                                            <button type="button" wire:click="removePropertyFile({{ $fileProperty->id }}, {{ $file->id }})" wire:confirm="{{ __('Remove this file?') }}" class="px-1 text-gray-500 dark:text-gray-400 hover:text-red-600 sm:opacity-0 sm:group-hover:opacity-100" aria-label="{{ __('Remove') }}">×</button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @else
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing here yet.') }}</p>
                        @endif
                        @if ($columnTargetId === $fileProperty->id)
                            <x-input-error :messages="array_merge($errors->get('columnUpload'), $errors->get('columnUpload.*'))" class="mt-1" />
                        @endif
                    </section>
                @endforeach

                @if ($isContracts)
                    <div>
                        @if ($letterText === null)
                            <button type="button" wire:click="openCancellationLetter" class="rounded-md px-3 py-1.5 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:ring-gray-600 dark:hover:bg-gray-700">✉️ {{ __('Write cancellation letter') }}</button>
                        @else
                            <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">✉️ {{ __('Cancellation letter') }}</h3>
                            <p class="mb-1.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Fill in the parts in [brackets], then download it as a PDF or copy the text.') }}</p>
                            <textarea wire:model="letterText" rows="16" aria-label="{{ __('Cancellation letter') }}" class="w-full rounded-md border-gray-300 font-mono text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"></textarea>
                            <x-input-error :messages="$errors->get('letterText')" />
                            <div class="mt-2 flex flex-wrap gap-2" x-data="{ copied: false }">
                                <x-primary-button type="button" wire:click="downloadCancellationLetter">⬇ {{ __('Download PDF') }}</x-primary-button>
                                <x-secondary-button type="button" x-on:click="navigator.clipboard.writeText($wire.letterText).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                                    <span x-show="! copied">📋 {{ __('Copy') }}</span><span x-show="copied" x-cloak>✓ {{ __('Copied') }}</span>
                                </x-secondary-button>
                                <x-secondary-button type="button" wire:click="$set('letterText', null)">{{ __('Close') }}</x-secondary-button>
                            </div>
                        @endif
                    </div>
                @endif

                <div>
                    <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400"># {{ __('Tags') }}</h3>
                        <div class="flex gap-1.5">
                            <input
                                type="text"
                                value="{{ $openEntry->tags->sortBy('name')->pluck('name')->implode(', ') }}"
                                wire:change="updateTags({{ $openEntry->id }}, $event.target.value, $event.target.defaultValue)"
                                wire:key="panel-tags-{{ $openEntry->id }}-{{ md5($openEntry->tags->sortBy('name')->pluck('name')->implode(',')) }}"
                                placeholder="{{ __('e.g. garden, urgent') }}"
                                aria-label="{{ __('Tags') }}"
                                class="w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm"
                            />
                            @if ($aiAvailable)
                                <button type="button" wire:click="suggestEntryTags({{ $openEntry->id }})" wire:loading.attr="disabled" wire:target="suggestEntryTags" title="{{ __('Suggest tags') }}" aria-label="{{ __('Suggest tags') }}" class="shrink-0 rounded-md px-2 text-sm ring-1 ring-gray-300 dark:ring-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700">
                                    <span wire:loading.remove wire:target="suggestEntryTags">✨</span>
                                    <span wire:loading wire:target="suggestEntryTags">…</span>
                                </button>
                            @endif
                        </div>
                        @if ($entryTagSuggestions !== [])
                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                @foreach ($entryTagSuggestions as $suggestion)
                                    <button type="button" wire:key="entry-tag-suggestion-{{ $suggestion }}" wire:click="addEntryTag({{ $openEntry->id }}, @js($suggestion))" class="rounded-full bg-indigo-50 dark:bg-indigo-900/40 px-2.5 py-0.5 text-xs text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100">+ #{{ $suggestion }}</button>
                                @endforeach
                            </div>
                        @endif
                </div>

                <x-drop-zone model="documentUploads" multiple>
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">📎 {{ __('Documents') }} <span class="hidden font-normal normal-case text-gray-500 dark:text-gray-400 sm:inline">· {{ __('or drop files here') }}</span></h3>
                        <label class="cursor-pointer text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                            + {{ __('Add files') }}
                            <input type="file" multiple wire:model="documentUploads" accept=".{{ implode(',.', \App\Models\Attachment::EXTENSIONS) }}" class="sr-only" />
                        </label>
                    </div>
                    <p wire:loading wire:target="documentUploads" class="text-xs text-gray-500">{{ __('Uploading …') }}</p>
                    <x-input-error :messages="array_merge($errors->get('documentUploads'), $errors->get('documentUploads.*'))" />
                    @if ($openEntry->attachments->isNotEmpty())
                        <ul class="grid gap-2 sm:grid-cols-2">
                            @foreach ($openEntry->attachments->sortByDesc('id') as $document)
                                <li wire:key="document-{{ $document->id }}" class="group flex items-center gap-3 rounded-xl bg-gray-50 p-2 dark:bg-gray-900/40">
                                    <a href="{{ $document->url() }}" target="_blank" rel="noopener" class="flex min-w-0 flex-1 items-center gap-3">
                                        @if ($document->isImage())
                                            <img src="{{ $document->url() }}" alt="" class="h-12 w-12 shrink-0 rounded-lg object-cover" loading="lazy" />
                                        @else
                                            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-white text-2xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" aria-hidden="true">{{ $document->isPdf() ? '📄' : '📎' }}</span>
                                        @endif
                                        <span class="min-w-0">
                                            <span class="block truncate text-sm font-medium text-gray-800 dark:text-gray-100">{{ $document->original_name }}</span>
                                            <span class="block text-xs text-gray-500">{{ $document->sizeLabel() }} · {{ $document->created_at->translatedFormat('j. M Y') }}</span>
                                        </span>
                                    </a>
                                    <button type="button" wire:click="deleteDocument({{ $document->id }})" wire:confirm="{{ __('Delete this document?') }}" class="px-1 text-gray-500 dark:text-gray-400 hover:text-red-600 sm:opacity-0 sm:group-hover:opacity-100" aria-label="{{ __('Delete') }}">×</button>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No documents yet.') }}</p>
                    @endif
                </x-drop-zone>

                <div class="space-y-4 border-t border-gray-100 pt-4 dark:border-gray-700">
                    <livewire:documents-panel type="item" :id="$openEntry->id" :wire:key="'documents-entry-'.$openEntry->id" />
                    <livewire:links-panel type="item" :id="$openEntry->id" :wire:key="'links-entry-'.$openEntry->id" />
                </div>

                <dl class="border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
                    <div class="flex flex-wrap gap-x-1">
                        <dt>{{ __('Created') }}:</dt>
                        <dd>{{ $openEntry->created_at?->translatedFormat('j. M Y, H:i') }}@if ($openEntry->creator) · {{ __('by :name', ['name' => $openEntry->creator->name]) }}@endif</dd>
                    </div>
                    <div class="flex flex-wrap gap-x-1">
                        <dt>{{ __('Last edited') }}:</dt>
                        <dd>{{ $openEntry->updated_at?->translatedFormat('j. M Y, H:i') }}</dd>
                    </div>
                </dl>

                <section class="border-t border-gray-100 dark:border-gray-700 pt-4">
                    @if ($editingBody)
                        <form wire:submit="saveBody" class="space-y-3">
                            <x-body-editor :page-titles="$pageTitles" :label="__('Notes')" wire:key="entry-editor-{{ $openEntry->id }}" />
                            <div class="flex items-center gap-3">
                                <x-primary-button>{{ __('Save') }}</x-primary-button>
                                <button type="button" wire:click="cancelBody" class="text-sm text-gray-500 dark:text-gray-400 underline">{{ __('Cancel') }}</button>
                            </div>
                        </form>
                    @else
                        <div class="flex items-center justify-between gap-3 mb-2">
                            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Notes') }}</h3>
                            <button type="button" wire:click="editBody" class="text-sm text-indigo-600 dark:text-indigo-400 underline">{{ __('Edit') }}</button>
                        </div>
                        @if ($openEntry->body() !== '')
                            <div class="note-content">{!! $openEntryHtml !!}</div>
                        @else
                            <button type="button" wire:click="editBody" class="text-sm text-gray-500 dark:text-gray-400 hover:text-gray-600">{{ __('Add notes, checklists or links …') }}</button>
                        @endif
                    @endif
                </section>

                <div class="border-t border-gray-100 pt-4 dark:border-gray-700">
                    <livewire:entries.activity :item-id="$openEntry->id" :wire:key="'activity-entry-'.$openEntry->id" />
                </div>

                <p class="text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Created') }} {{ $openEntry->created_at->translatedFormat('j. F Y') }}@if ($openEntry->creator) · {{ $openEntry->creator->name }}@endif
                    @if (! $collection->isPrivate() && $openEntry->visibilityCanBeChangedBy(auth()->user()))
                        · <button type="button" wire:click="toggleEntryVisibility({{ $openEntry->id }})" class="underline hover:text-gray-600">{{ $openEntry->isPrivate() ? __('Private – share with household') : __('Shared – make private') }}</button>
                    @endif
                </p>
            </div>

            <x-slot:footer>
                <x-primary-button type="button" wire:click="editEntry({{ $openEntry->id }})">✎ {{ __('Edit') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="addToShoppingList({{ $openEntry->id }})" title="{{ __('Add to shopping list') }}">🛒 <span class="hidden sm:inline ms-1">{{ __('Shopping list') }}</span></x-secondary-button>
                <x-secondary-button type="button" wire:click="convertEntryToTask({{ $openEntry->id }})" wire:confirm="{{ __('Turn this entry into a task? It leaves this collection.') }}" title="{{ __('Turn into a task') }}">✅ <span class="hidden sm:inline ms-1">{{ __('Task') }}</span></x-secondary-button>
                <x-secondary-button type="button" wire:click="duplicateEntry({{ $openEntry->id }})" title="{{ __('Duplicate') }}"><x-icon name="document-duplicate" class="h-4 w-4" /> <span class="hidden sm:inline ms-1">{{ __('Duplicate') }}</span></x-secondary-button>
                <x-secondary-button type="button" x-data x-on:click="const name = window.prompt({{ \Illuminate\Support\Js::from(__('Name of the template (everybody who sees this collection can use it):')) }}, {{ \Illuminate\Support\Js::from($openEntry->title) }}); if (name && name.trim()) { $wire.saveEntryTemplate({{ $openEntry->id }}, name.trim()) }" title="{{ __('Save as template') }}">📋 <span class="hidden sm:inline ms-1">{{ __('Template') }}</span></x-secondary-button>
                <button type="button" wire:click="deleteEntry({{ $openEntry->id }})" @if ($undoQuestion = \App\Support\UndoDelete::question(\App\Models\Item::find($openEntry->id), __('Delete this entry?'))) wire:confirm="{{ $undoQuestion }}" @endif class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30">🗑 {{ __('Delete') }}</button>
            </x-slot:footer>
        </x-sheet>
    @endif

    {{-- Entry form (popup): new entry or edit --}}
    @if ($showEntryForm)
        <x-sheet close="closeEntryForm" :label="$formEntryId ? __('Edit entry') : __('New entry')" wire:key="entry-form-{{ $formEntryId ?? 'new' }}">
            <x-slot:header>
                <span aria-hidden="true">{{ $collection->displayIcon() }}</span>
                <span class="truncate">{{ $collection->name }} · <strong class="text-gray-800 dark:text-gray-100">{{ $formEntryId ? __('Edit entry') : ($collection->isTasks() ? __('New task') : __('New entry')) }}</strong></span>
            </x-slot:header>

            <form id="entry-form" wire:submit="saveEntryForm" @if (! $formEntryId) data-draft="entry-{{ $collection->id }}" data-draft-restored="{{ __('Draft restored') }}" @endif class="space-y-5">
                <div>
                    <label for="form-title" class="sr-only">{{ $collection->titleName() }}</label>
                    <div class="flex gap-2">
                        <input id="form-title" {{ \App\Support\Collections\TitleColumn::inputAttributes($titleColumn->type) }} wire:model="form.title" autofocus x-init="$nextTick(() => $el.focus())" placeholder="{{ $collection->titleName() }}" class="block w-full rounded-lg border-gray-300 text-lg font-semibold shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                        @if ($titleColumn->type === 'text')<x-voice-button for="form-title" />@endif
                    </div>
                    <x-input-error :messages="$errors->get('form.title')" class="mt-1" />
                </div>

                @if ($properties->isNotEmpty())
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach ($properties->reject(fn ($property) => $property->isAutomatic()) as $property)
                            <x-property-field :property="$property" :members="$members" :nodes="$relationNodes" wire:key="form-field-{{ $property->id }}" />
                        @endforeach
                    </div>
                @endif

                <div class="rounded-xl border border-dashed border-gray-300 p-4 dark:border-gray-600">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">📎 {{ __('Documents') }}</p>
                        <label class="cursor-pointer rounded-lg px-3 py-1.5 text-sm text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">
                            + {{ __('Add files') }}
                            <input type="file" multiple wire:model="formDocuments" accept=".{{ implode(',.', \App\Models\Attachment::EXTENSIONS) }}" class="sr-only" />
                        </label>
                    </div>
                    <p wire:loading wire:target="formDocuments" class="mt-2 text-xs text-gray-500">{{ __('Uploading …') }}</p>
                    @if ($formDocuments !== [])
                        <ul class="mt-2 space-y-1 text-sm">
                            @foreach ($formDocuments as $index => $document)
                                <li wire:key="form-document-{{ $index }}" class="flex items-center gap-2">
                                    <span aria-hidden="true">{{ str_starts_with((string) $document->getMimeType(), 'image/') ? '🖼️' : '📄' }}</span>
                                    <span class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-200">{{ $document->getClientOriginalName() }}</span>
                                    <button type="button" wire:click="removeFormDocument({{ $index }})" class="text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove') }}">×</button>
                                </li>
                            @endforeach
                        </ul>
                        @if ($documentAiAvailable)
                            <button type="button" wire:click="fillFormFromDocument" wire:loading.attr="disabled" wire:target="fillFormFromDocument" class="mt-3 inline-flex items-center gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">
                                <span wire:loading.remove wire:target="fillFormFromDocument">✨ {{ __('Fill in from document') }}</span>
                                <span wire:loading wire:target="fillFormFromDocument">{{ __('Reading the document …') }}</span>
                            </button>
                        @endif
                    @else
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $documentAiAvailable ? __('Contract, policy, invoice or photo – the AI can fill in the fields from it.') : __('Contract, policy, invoice or photo.') }}</p>
                    @endif
                    @if ($aiFillMessage)
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-200" role="status">{{ $aiFillMessage }}</p>
                    @endif
                    <x-input-error :messages="array_merge($errors->get('formDocuments'), $errors->get('formDocuments.*'))" class="mt-1" />
                </div>

                <div>
                    <label for="form-tags" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400"># {{ __('Tags') }}</label>
                    <input id="form-tags" type="text" wire:model="form.tags" placeholder="{{ __('e.g. garden, urgent') }}" class="block w-full rounded-lg border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                </div>

                <div>
                    <label for="form-body" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">📝 {{ __('Notes') }}</label>
                    <textarea id="form-body" rows="4" wire:model="form.body" placeholder="{{ __('Notes, details, checklists (- [ ] …) …') }}" class="block w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></textarea>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Images and files can be added in the entry afterwards (Notes → Edit).') }}</p>
                </div>
            </form>

            <x-slot:footer>
                <x-primary-button type="submit" form="entry-form" wire:loading.attr="disabled" wire:target="saveEntryForm">{{ __('Save') }}</x-primary-button>
                @if (! $formEntryId)
                    <x-secondary-button type="button" wire:click="saveEntryForm(true)">{{ __('Save & add another') }}</x-secondary-button>
                @endif
                <button type="button" wire:click="closeEntryForm" class="ms-auto rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
            </x-slot:footer>
        </x-sheet>
    @endif
    @if ($showColors)
        @include('collections.partials.colors')
    @endif
    @if ($selecting)
        @include('collections.partials.bulk')
    @endif
    @include('collections.partials.column')
    @if ($showImport)
        <x-sheet close="closeImport" :label="__('Import entries')" wire:key="import-sheet">
            <x-slot:header>
                <span aria-hidden="true">{{ $collection->displayIcon() }}</span>
                <span class="truncate">{{ $collection->name }} · <strong class="text-gray-800 dark:text-gray-100">{{ __('Import entries') }}</strong></span>
            </x-slot:header>
            <livewire:collections.import :collection-id="$collection->id" :wire:key="'import-'.$collection->id" />
        </x-sheet>
    @endif
</div>
