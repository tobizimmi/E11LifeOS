<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\HouseholdItemsChanged;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\CollectionView;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Models\User;
use App\Support\Collections\EntryChart;
use App\Support\Collections\EntryCompare;
use App\Support\Collections\EntryList;
use App\Support\Collections\EntryMap;
use App\Support\Collections\LookupResolver;
use App\Support\EntryFilters;
use App\Support\Import\CollectionImporter;
use App\Support\Import\TableFileReader;
use App\Support\Links;
use App\Support\NoteMarkdown;
use App\Support\PropertyDisplay;
use App\Support\Security\ProtectedCollections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Mobile API: saved views of a collection (the app builds table, board, calendar and timeline from
 * its own copy), what only the server can work out about the entries, and importing a table file.
 */
class CollectionViewsController extends ApiController
{
    public function store(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $this->validated($request, 'required');
        CollectionView::create([
            'collection_id' => $model->id,
            'created_by' => $this->user()->id,
            'name' => trim($data['name']),
            'settings' => $this->settings($model, $data['settings'] ?? []),
            'position' => (int) CollectionView::where('collection_id', $model->id)->max('position') + 1,
        ]);

        return $this->ok($this->views($model), 201);
    }

    /**
     * Settings the app does not know (or did not send) stay as they are.
     */
    public function update(Request $request, int $collection, int $view): JsonResponse
    {
        $model = $this->find($collection);
        $record = CollectionView::where('collection_id', $model->id)->findOrFail($view);
        $data = $this->validated($request, 'sometimes');
        $record->update(array_filter([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'settings' => isset($data['settings']) ? [...$record->settings, ...$this->settings($model, $data['settings'])] : null,
        ], fn (mixed $value): bool => $value !== null));

        return $this->ok($this->views($model));
    }

    /**
     * Two columns, a few entries or two collections next to each other, see EntryCompare.
     */
    public function compare(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $request->validate([
            'mode' => ['required', Rule::in(EntryCompare::MODES)],
            'a' => ['sometimes', 'string', 'regex:/^(title|\d+)$/'],
            'b' => ['sometimes', 'string', 'regex:/^(title|\d+)$/'],
            'ids' => ['required_if:mode,entries', 'array', 'max:'.EntryCompare::MOST_ENTRIES],
            'ids.*' => ['integer'],
            'with' => ['required_if:mode,collections', 'integer'],
        ]);
        $compare = new EntryCompare($this->user(), (int) $model->household_id);
        [$a, $b] = [$data['a'] ?? 'title', $data['b'] ?? 'title'];

        return $this->ok(match ($data['mode']) {
            'columns' => $compare->byColumns($model, $a, $b),
            'entries' => $compare->byEntries($model, array_map(intval(...), array_values($data['ids']))),
            default => $compare->byCollections($model, $this->other((int) $data['with']), $a, $b),
        });
    }

    /** A second collection next to the one the page is about; the vault only knows the first. */
    private function other(int $id): Collection
    {
        $model = $this->find($id);
        abort_if($model->protected && ProtectedCollections::areClosed($this->user()), 423, __('Please confirm that it is you.'));

        return $model;
    }

    public function destroy(int $collection, int $view): JsonResponse
    {
        return $this->deleted(CollectionView::where('collection_id', $this->find($collection)->id)->findOrFail($view));
    }

    /**
     * Who wrote the entries and when, and how their text begins, the newest first: what a feed shows
     * besides the fields.
     */
    public function feed(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $entries = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)
            ->when($model->isTasks(), fn ($query) => $query->inTaskLens(Space::CONTEXT_PERSONAL, $model->household_id))
            ->with('creator')->latest('created_at')->latest('id')->limit(200)->get();

        return $this->ok($entries->map(fn (Item $entry): array => [
            'id' => $entry->id, 'by' => $entry->creator?->name, 'at' => $entry->created_at?->toDateString(), 'text' => NoteMarkdown::excerpt($entry->body(), 700),
        ])->values()->all());
    }

    /**
     * Where the entries stand on the map; looks up at most one new address per call.
     */
    public function map(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        abort_unless($model->map_enabled, 409, __('The map is switched off for this collection.'));
        $property = CollectionProperty::where('collection_id', $model->id)->where('type', CollectionProperty::TYPE_ADDRESS)->orderBy('position')->orderBy('id')->first() ?? abort(404);
        $entries = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)->orderBy('id')->get()->toBase();
        $answers = EntryMap::locateNext($entries, $property);
        $map = EntryMap::of($entries, $property);

        return $this->ok(['property' => $property->id, 'pins' => array_map(fn (array $pin): array => ['id' => $pin['id'], 'lat' => $pin['lat'], 'lng' => $pin['lng']], $map['pins']), 'waiting' => $map['waiting'], 'unknown' => array_map(fn (Item $entry): int => $entry->id, $map['unknown']), 'failed' => ! $answers]);
    }

    /**
     * Tags, and the fields the server works out (formulas, rollups, relations), as text per entry.
     */
    public function facts(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $worked = $this->properties($model)->filter(fn (CollectionProperty $property): bool => $property->isComputed() || $property->type === CollectionProperty::TYPE_RELATION);
        $relations = $worked->where('type', CollectionProperty::TYPE_RELATION);
        $entries = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())
            ->where('collection_id', $model->id)
            ->when($model->isTasks(), fn ($query) => $query->inTaskLens(Space::CONTEXT_PERSONAL, $model->household_id))
            ->with('tags')->withCount('comments')->get();

        LookupResolver::prepare($worked->concat($relations), $entries);
        $refs = [];

        foreach ($entries as $entry) {
            $entry->setRelation('collection', $model);

            foreach ($relations as $relation) {
                foreach ((array) $entry->propertyValue($relation) as $key) {
                    $ref = Links::parseKey($key);
                    $ref !== null && $refs[] = $ref;
                }
            }
        }

        $nodes = Links::nodes($refs, $this->user(), $model->household_id);
        $members = User::whereIn('id', $entries->pluck('created_by')->filter()->unique())->pluck('name', 'id')->all();
        $facts = [];

        foreach ($entries as $entry) {
            $texts = [];

            foreach ($worked as $property) {
                $text = PropertyDisplay::format($property, $entry, $members, $nodes)['text'] ?? '';
                $text !== '' && $texts[$property->id] = $text;
            }

            $facts[] = ['id' => $entry->id, 'tags' => $entry->tags->pluck('name')->all(), 'comments' => (int) $entry->getAttribute('comments_count'), 'values' => (object) $texts];
        }

        return $this->ok($facts);
    }

    // ── Import ───────────────────────────────────────────────────────

    /**
     * Reads the file without changing anything: its columns, examples and where they could go.
     */
    public function readImport(Request $request, int $collection, TableFileReader $reader): JsonResponse
    {
        $model = $this->find($collection);
        $table = $this->table($request, $reader);
        $mapping = CollectionImporter::suggestMapping($model, $table['headers']);
        $columns = [];

        foreach ($table['headers'] as $index => $header) {
            $examples = array_filter(array_column(array_slice($table['rows'], 0, 5), $index), fn (mixed $value): bool => trim((string) $value) !== '');
            $columns[] = ['name' => $header, 'examples' => array_slice(array_values($examples), 0, 3), 'target' => $mapping[$index]];
        }

        return $this->ok(['rows' => count($table['rows']), 'columns' => $columns]);
    }

    public function import(Request $request, int $collection, TableFileReader $reader): JsonResponse
    {
        $model = $this->find($collection);
        $mapping = $request->validate(['mapping' => ['required', 'array', 'max:200'], 'mapping.*' => ['string', 'max:40']])['mapping'];
        $table = $this->table($request, $reader);
        $count = CollectionImporter::import($model, $table['headers'], $table['rows'], CollectionImporter::cleanMapping($model, $table['headers'], $mapping), $this->user(), $model->household_id);
        HouseholdItemsChanged::dispatch($model->household_id, 'collection');

        return $this->ok(['imported' => $count], 201);
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function table(Request $request, TableFileReader $reader): array
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx']], attributes: ['file' => __('File')]);
        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            return $reader->read((string) $file->getRealPath(), $file->getClientOriginalName());
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }
    }

    /**
     * @return array{name?: string, settings?: array<string, mixed>}
     */
    private function validated(Request $request, string $name): array
    {
        return $request->validate([
            'name' => [$name, 'string', 'max:100'],
            'settings' => ['sometimes', 'array'],
            'settings.viewMode' => ['sometimes', 'nullable', Rule::in(Collection::VIEWS)],
            'settings.search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'settings.tag' => ['sometimes', 'nullable', 'string', 'max:100'],
            'settings.sort' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'settings.moreSorts' => ['sometimes', 'array', 'max:5'],
            'settings.moreSorts.*.column' => ['string', 'max:20'],
            'settings.moreSorts.*.direction' => [Rule::in(['asc', 'desc'])],
            'settings.filterGroups' => ['sometimes', 'array', 'max:10'],
            'settings.groupBy' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.hideDone' => ['sometimes', 'boolean'],
            'settings.calendarRange' => ['sometimes', Rule::in(['month', 'week'])],
            'settings.dateBy' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.endDateBy' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.dependsBy' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.filters' => ['sometimes', 'array', 'max:20'],
            'settings.filterMatch' => ['sometimes', Rule::in(['all', 'any'])],
            'settings.hiddenProperties' => ['sometimes', 'array', 'max:200'],
            'settings.hiddenProperties.*' => ['integer'],
            'settings.chart' => ['sometimes', 'nullable', 'array', 'max:5'],
        ]);
    }

    /**
     * Only what a view stores; empty texts instead of null, as the web page expects.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function settings(Collection $collection, array $given): array
    {
        $settings = array_map(fn (mixed $value): mixed => $value ?? '', array_intersect_key($given, array_flip(CollectionView::SETTINGS)));

        if (isset($settings['filters'])) {
            $settings['filters'] = EntryFilters::sanitize((array) $settings['filters'], $this->properties($collection));
        }

        if (array_key_exists('chart', $settings)) {
            $settings['chart'] = $settings['chart'] ? EntryChart::sanitize($settings['chart'], $this->properties($collection)) : [];
        }

        if (isset($settings['filterGroups'])) {
            $settings['filterGroups'] = EntryFilters::sanitizeGroups($settings['filterGroups']);
        }

        if (isset($settings['moreSorts'])) {
            $settings['moreSorts'] = EntryList::sanitizeSorts((array) $settings['moreSorts'], $this->properties($collection));
        }

        return $settings;
    }

    /**
     * @return list<array{id: int, name: string, settings: object}>
     */
    private function views(Collection $collection): array
    {
        return CollectionView::listOf($collection->id);
    }

    /**
     * @return SupportCollection<int, CollectionProperty>
     */
    private function properties(Collection $collection): SupportCollection
    {
        return CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->get()->toBase();
    }

    private function find(int $id): Collection
    {
        return Collection::query()->visibleTo($this->user(), $this->household()->id)->with('properties')->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
