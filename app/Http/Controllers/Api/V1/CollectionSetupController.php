<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\CollectionForm;
use App\Models\CollectionProperty;
use App\Models\CollectionTemplate;
use App\Models\CollectionView;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Support\Collections\AutoNumbers;
use App\Support\Collections\ColorRules;
use App\Support\Collections\ColumnSummary;
use App\Support\Collections\EntryButton;
use App\Support\Collections\EntryChart;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\EntryDependencies;
use App\Support\Collections\EntryRepeats;
use App\Support\Collections\FormulaEvaluator;
use App\Support\Collections\LookupResolver;
use App\Support\Collections\PropertyConversion;
use App\Support\Collections\PropertyFormat;
use App\Support\Collections\PublicForms;
use App\Support\Collections\TitleColumn;
use App\Support\CollectionTemplates;
use App\Support\ConvertsToTask;
use App\Support\LinkTargets;
use App\Support\Security\ApiTaskLens;
use App\Support\ShoppingLists;
use App\Support\SourceAi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API: sets up collections – create from a template, rename, delete, share, and the fields
 * with their options. The entries are served by {@see CollectionController}.
 */
class CollectionSetupController extends ApiController
{
    private const TYPES = [
        CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_SELECT,
        CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_URL, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS,
        CollectionProperty::TYPE_RELATION, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP, CollectionProperty::TYPE_LOOKUP, CollectionProperty::TYPE_BUTTON, CollectionProperty::TYPE_DOCUMENTS, CollectionProperty::TYPE_FILE, CollectionProperty::TYPE_IMAGE,
        CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_EMAIL, CollectionProperty::TYPE_ADDRESS, ...CollectionProperty::AUTOMATIC,
    ];

    public function templates(): JsonResponse
    {
        $templates = [];

        foreach (CollectionTemplates::all() as $key => $template) {
            $templates[] = ['key' => $key, 'label' => $template['label'], 'icon' => $template['icon'], 'description' => $template['description'], 'private' => (bool) ($template['private'] ?? false)];
        }

        foreach (CollectionTemplate::where('household_id', $this->household()->id)->orderBy('name')->get() as $template) {
            $templates[] = ['key' => 'custom:'.$template->id, 'label' => $template->name, 'icon' => $template->icon ?: Collection::DEFAULT_ICON, 'description' => __('Own template'), 'private' => false];
        }

        return $this->ok($templates);
    }

    public function store(Request $request): JsonResponse
    {
        $household = $this->household();
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'icon' => ['nullable', 'string', 'max:16'], 'template' => ['required', 'string', 'max:60'], 'private' => ['sometimes', 'boolean']]);
        $visibility = ($data['private'] ?? false) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;
        $icon = trim((string) ($data['icon'] ?? '')) ?: null;

        if (str_starts_with($data['template'], 'custom:')) {
            $template = CollectionTemplate::where('household_id', $household->id)->findOrFail((int) Str::after($data['template'], ':'));
            $collection = $template->createCollection($household->id, $this->user(), trim($data['name']), $visibility);
            $icon && $collection->update(['icon' => $icon]);
        } else {
            $templates = CollectionTemplates::all();
            abort_unless(isset($templates[$data['template']]), 422);
            $collection = Collection::create(['household_id' => $household->id, 'name' => trim($data['name']), 'icon' => $icon ?? $templates[$data['template']]['icon'], 'visibility' => $visibility, 'created_by' => $this->user()->id]);
            CollectionTemplates::apply($collection, $data['template']);
        }

        return $this->ok($this->setup($collection), 201);
    }

    public function show(int $collection): JsonResponse
    {
        return $this->ok($this->setup($this->find($collection)));
    }

    public function update(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:100'], 'icon' => ['sometimes', 'nullable', 'string', 'max:16'], 'default_view' => ['sometimes', 'nullable', Rule::in(Collection::VIEWS)], 'title_name' => ['sometimes', 'nullable', 'string', 'max:100'], 'title_type' => ['sometimes', Rule::in(TitleColumn::TYPES)], 'title_summary' => ['sometimes', 'string', 'max:20'], 'color_rules' => ['sometimes', 'nullable', 'array', 'max:10'], 'protected' => ['sometimes', 'boolean'], 'map_enabled' => ['sometimes', 'boolean'], 'chart' => ['sometimes', 'nullable', 'array', 'max:5']]);
        abort_if(isset($data['protected']) && $model->system_key !== null, 422);

        if (isset($data['chart'])) {
            $data['chart'] = EntryChart::sanitize($data['chart'], $this->columns($model));
        }

        if (isset($data['title_type'])) {
            abort_unless(TitleColumn::change($model, $data['title_type']), 422);
        }

        if (isset($data['title_summary'])) {
            abort_unless(TitleColumn::setSummary($model, $data['title_summary']), 422);
        }

        $model->update(array_diff_key($data, ['title_type' => 0, 'title_summary' => 0]));

        // Only rules whose column and condition exist are kept.
        if (isset($data['color_rules'])) {
            $model->update(['color_rules' => ColorRules::of($model) ?: null]);
        }

        return $this->ok($this->setup($model));
    }

    /**
     * Deletes the collection with its entries; the app asks before.
     */
    public function destroy(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        abort_if($model->system_key !== null, 403);
        $model->delete();

        return $this->ok();
    }

    public function saveTemplate(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:100']])['name']);
        CollectionTemplate::updateOrCreate(['household_id' => $model->household_id, 'name' => $name], ['created_by' => $this->user()->id, 'icon' => $model->icon, 'definition' => CollectionTemplate::definitionOf($model)]);

        return $this->ok(null, 201);
    }

    public function destroyTemplate(int $template): JsonResponse
    {
        CollectionTemplate::where('household_id', $this->household()->id)->findOrFail($template)->delete();

        return $this->ok();
    }

    public function share(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        abort_if($model->isTasks(), 404);
        $data = $request->validate(['days' => ['present', 'nullable', 'integer', Rule::in([7, 30, 90])]]);
        $model->forceFill(['public_token' => $model->public_token ?: Str::random(40), 'public_expires_at' => $this->linkExpiry($data['days'])])->save();

        return $this->ok($this->setup($model));
    }

    /**
     * The form for people without an account.
     */
    public function form(int $collection): JsonResponse
    {
        return $this->ok(PublicForms::describe($this->find($collection)));
    }

    public function saveForm(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        PublicForms::save($model, $this->user(), $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:150'], 'intro' => ['sometimes', 'nullable', 'string', 'max:2000'], 'fields' => ['sometimes', 'array', 'max:100'], 'fields.*' => ['integer'],
            'days' => ['sometimes', 'integer', Rule::in(PublicForms::DAYS)], 'max_entries' => ['sometimes', 'integer', Rule::in(PublicForms::LIMITS)],
        ]));

        return $this->ok(PublicForms::describe($model));
    }

    public function destroyForm(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        CollectionForm::where('collection_id', $model->id)->delete();

        return $this->ok(PublicForms::describe($model));
    }

    public function unshare(int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $model->forceFill(['public_token' => null, 'public_expires_at' => null])->save();

        return $this->ok($this->setup($model));
    }

    // ── Fields ───────────────────────────────────────────────────────
    public function addProperty(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'type' => ['required', Rule::in(self::TYPES)], 'options' => ['sometimes', 'array', 'max:50'], 'options.*' => ['string', 'max:100']]);
        $property = new CollectionProperty(['collection_id' => $model->id, 'name' => trim($data['name']), 'type' => $data['type'], 'position' => (int) $model->properties()->max('position') + 1]);
        $property->fill(['options' => $property->hasOptions() ? [] : null])->save();
        AutoNumbers::fill($property);

        if ($property->hasOptions()) {
            foreach (array_filter(array_map(trim(...), $data['options'] ?? [])) as $name) {
                $property->addOption($name);
            }
        }

        return $this->ok($this->setup($model), 201);
    }

    public function updateProperty(Request $request, int $collection, int $property): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'required' => ['sometimes', 'boolean'],
            'help' => ['sometimes', 'nullable', 'string', 'max:255'],
            'move' => ['sometimes', 'in:up,down'],
            'default' => ['sometimes', 'nullable'],
            'remind_days' => ['sometimes', 'nullable', 'integer', 'between:0,365'],
            'create_task' => ['sometimes', 'boolean'],
            'summary' => ['sometimes', 'string', 'max:20', fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && ColumnSummary::layout($field, $value) !== null ? null : $fail(__('This value does not fit the column.'))],
            'formula' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'button' => ['sometimes', 'array'],
            'button.label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'button.task' => ['sometimes', 'nullable', 'string', 'max:200'],
            'button.confirm' => ['sometimes', 'boolean'],
            'button.steps' => ['sometimes', 'array', 'max:'.EntryButton::MOST_STEPS],
            'relation' => ['sometimes', 'nullable', 'regex:/^(\d+|'.CollectionProperty::ROLLUP_CHILDREN.')$/'],
            'target' => ['sometimes', 'nullable', 'string', 'max:100'],
            'aggregate' => ['sometimes', Rule::in(CollectionProperty::ROLLUP_AGGREGATES)],
            'link_target' => ['sometimes', 'nullable', 'string', 'max:40'],
            'lookup_relation' => ['sometimes', 'nullable', 'integer'],
            'lookup_field' => ['sometimes', 'nullable', 'string', 'max:120'],
            'format' => ['sometimes', Rule::in(PropertyFormat::NUMBER_FORMATS)],
            'unit' => ['sometimes', 'nullable', 'string', 'max:12'],
            'decimals' => ['sometimes', 'nullable', 'integer', 'between:0,4'],
            'date_format' => ['sometimes', Rule::in(PropertyFormat::DATE_FORMATS)],
            'time' => ['sometimes', 'boolean'],
            'range' => ['sometimes', 'boolean'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:12'],
            'width' => ['sometimes', 'nullable', 'integer', 'between:80,800'],
            'wrap' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('link_target', $data)) {
            $target = (string) $data['link_target'];
            abort_unless($field->type === CollectionProperty::TYPE_RELATION && array_key_exists($target, LinkTargets::relationTargets($this->user(), $model->household_id)), 422);
            $field->update(['options' => array_filter([...($field->options ?? []), 'target' => $target]) ?: null]);
        }

        if (isset($data['button'])) {
            abort_unless($field->type === CollectionProperty::TYPE_BUTTON, 422);
            $options = EntryButton::options($field, array_map(fn (mixed $value): mixed => $value ?? '', $data['button']), $this->memberIds()) ?? abort(422, __('This value does not fit the column.'));
            $field->update(['options' => $options ?: null]);
        }

        foreach (['lookup_relation' => 'relation', 'lookup_field' => 'field'] as $key => $setting) {
            if (array_key_exists($key, $data)) {
                abort_unless($field->type === CollectionProperty::TYPE_LOOKUP && ($options = LookupResolver::change($field, $setting, (string) $data[$key], $this->user(), $model->household_id)) !== null, 422);
                $field->update(['options' => $options]);
            }
        }

        if (array_key_exists('width', $data) || array_key_exists('wrap', $data)) {
            $field->update(['layout' => array_filter([...($field->layout ?? []), ...array_intersect_key($data, ['width' => 0, 'wrap' => 0])]) ?: null]);
        }

        if (isset($data['name'])) {
            $field->rename($data['name']);
        }

        if (isset($data['summary'])) {
            ColumnSummary::choose($field, $data['summary']);
        }

        foreach (array_intersect_key($data, array_flip(['format', 'unit', 'decimals', 'date_format', 'time', 'range', 'prefix'])) as $key => $value) {
            $options = PropertyFormat::change($field, $key, $value) ?? abort(422);
            $field->update(['options' => $options ?: null]);
        }

        if (isset($data['move'])) {
            $this->move($model, $field, $data['move'] === 'up' ? -1 : 1);
        }

        $changes = array_intersect_key($data, array_flip(['required', 'help']));

        if (array_key_exists('default', $data)) {
            $changes['default_value'] = $this->defaultFor($field, $data['default']);
        }

        $options = $this->optionsFor($model, $field, $data);
        $field->update($changes + ($options !== null ? ['options' => $options ?: null] : []));

        return $this->ok($this->setup($model));
    }

    /**
     * Changes the kind of a field and takes the values along. When some would not fit, nothing
     * happens yet: the answer says how many, and the app asks before it sends "confirm".
     */
    /**
     * What a relation can be limited to, or which values a lookup can show.
     */
    public function propertyChoices(int $collection, int $property): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        $list = fn (array $choices): array => array_map(fn (string|int $key, string $name): array => ['key' => (string) $key, 'name' => $name], array_keys($choices), array_values($choices));
        $relation = $field->type === CollectionProperty::TYPE_LOOKUP ? CollectionProperty::where('collection_id', $model->id)->where('type', CollectionProperty::TYPE_RELATION)->find((int) data_get($field->options, 'relation')) : null;

        return $this->ok([
            'targets' => $field->type === CollectionProperty::TYPE_RELATION ? $list(LinkTargets::relationTargets($this->user(), $model->household_id)) : [],
            'fields' => $relation ? collect(LookupResolver::choices($relation, $this->user(), $model->household_id))->map(fn (array $fields, string $heading): array => ['heading' => $heading, 'fields' => $list($fields)])->values()->all() : [],
        ]);
    }

    public function changeType(Request $request, int $collection, int $property): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        $data = $request->validate(['type' => ['required', Rule::in(PropertyConversion::targets($field))], 'confirm' => ['sometimes', 'boolean']]);
        $plan = PropertyConversion::plan($field, $data['type']);
        $changed = $plan['lost'] === 0 || ($data['confirm'] ?? false);

        if ($changed) {
            PropertyConversion::apply($field, $data['type']);
        }

        return $this->ok(['changed' => $changed, 'lost' => $plan['lost'], 'examples' => $plan['examples'], 'setup' => $this->setup($model)]);
    }

    /**
     * Removes the field and what the entries have in it.
     */
    public function destroyProperty(int $collection, int $property): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        abort_if($field->isSystem(), 403);

        $this->eachItem($model, function (Item $item) use ($field): bool {
            if ($item->propertyValue($field) === null) {
                return false;
            }

            $item->setPropertyValue($field, null);

            return true;
        });
        $field->delete();

        return $this->ok($this->setup($model));
    }

    public function addOption(Request $request, int $collection, int $property): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        abort_unless($field->hasOptions() && ! $field->isSystem(), 403);
        $field->addOption(trim($request->validate(['name' => ['required', 'string', 'max:100']])['name']));

        return $this->ok($this->setup($model), 201);
    }

    public function renameOption(Request $request, int $collection, int $property, string $option): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        abort_unless($field->hasOptions() && $field->option($option) !== null, 404);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:100']])['name']);
        $field->update(['options' => array_map(fn (array $row): array => $row['id'] === $option ? ['name' => $name] + $row : $row, $field->selectOptions())]);

        return $this->ok($this->setup($model));
    }

    public function destroyOption(int $collection, int $property, string $option): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        abort_if($field->isSystem() || ! $field->hasOptions(), 403);
        $field->update(['options' => array_values(array_filter($field->selectOptions(), fn (array $row): bool => $row['id'] !== $option))]);

        $this->eachItem($model, function (Item $item) use ($field, $option): bool {
            $value = $item->propertyValue($field);

            if ($value !== $option && ! (is_array($value) && in_array($option, $value, true))) {
                return false;
            }

            $item->setPropertyValue($field, is_array($value) ? (array_values(array_diff($value, [$option])) ?: null) : null);

            return true;
        });

        return $this->ok($this->setup($model));
    }

    // ── Entries ──────────────────────────────────────────────────────

    /**
     * Keeps an entry as a template that new entries start from.
     */
    public function saveEntryTemplate(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $request->validate(['item' => ['required', 'integer'], 'name' => ['required', 'string', 'max:100']]);
        $item = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)->findOrFail($data['item']);
        EntryCopies::saveTemplate($model, $item, $data['name']);

        return $this->ok($this->setup($model), 201);
    }

    /**
     * Makes a template the usual start of new entries, or lets it add its entry by itself.
     */
    public function updateEntryTemplate(Request $request, int $collection, string $template): JsonResponse
    {
        $model = $this->find($collection);
        $known = collect(EntryCopies::templates($model))->firstWhere('id', $template) ?? abort(404);
        $data = $request->validate(['standard' => ['sometimes', 'boolean'], 'repeat' => ['sometimes', 'nullable', Rule::in(EntryRepeats::RULES)], 'from' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        if (isset($data['standard']) && $data['standard'] !== $known['standard']) {
            EntryCopies::toggleStandard($model, $template);
        }

        if (array_key_exists('repeat', $data)) {
            abort_if($model->isTasks(), 422);
            EntryRepeats::set($model, $template, (string) $data['repeat'], $data['from'] ?? null, $this->user());
        }

        return $this->ok($this->setup($model));
    }

    public function destroyEntryTemplate(int $collection, string $template): JsonResponse
    {
        $model = $this->find($collection);
        EntryCopies::deleteTemplate($model, $template);

        return $this->ok($this->setup($model));
    }

    public function itemToTask(int $item): JsonResponse
    {
        ConvertsToTask::convert($this->entry($item));

        return $this->ok(['id' => $item]);
    }

    public function itemToShopping(int $item): JsonResponse
    {
        $entry = $this->entry($item);
        ShoppingLists::add(ShoppingList::defaultFor((int) $entry->household_id), $entry->title, null, $this->user()->id);

        return $this->ok();
    }

    /**
     * @param  callable(Item): bool  $change  says whether the entry changed
     */
    private function eachItem(Collection $collection, callable $change): void
    {
        foreach (Item::where('collection_id', $collection->id)->whereNotNull('properties')->lazyById(200) as $item) {
            $change($item) && $item->saveQuietly();
        }
    }

    /**
     * What new entries start with. Dates may be relative ("today", "today+7"), a person may be "me".
     */
    private function defaultFor(CollectionProperty $field, mixed $value): mixed
    {
        abort_if($field->type === CollectionProperty::TYPE_RELATION || $field->isFiles() || $field->isComputed(), 422);

        return match (true) {
            $value === null, $value === '', $value === [] => null,
            $field->type === CollectionProperty::TYPE_DATE && is_string($value) && preg_match('/^today(\+\d{1,3})?$/', $value) === 1,
            $field->type === CollectionProperty::TYPE_PERSON && $value === 'me' => $value,
            default => $field->normalizeValue($value, $this->memberIds()),
        };
    }

    /**
     * The settings that belong to one kind of field, on top of what it has; null when nothing changes.
     *
     * @param  array<string, mixed>  $data
     * @return array<int|string, mixed>|null
     */
    private function optionsFor(Collection $collection, CollectionProperty $field, array $data): ?array
    {
        $kinds = [
            'remind_days' => CollectionProperty::TYPE_DATE, 'create_task' => CollectionProperty::TYPE_DATE, 'formula' => CollectionProperty::TYPE_FORMULA,
            'relation' => CollectionProperty::TYPE_ROLLUP, 'target' => CollectionProperty::TYPE_ROLLUP, 'aggregate' => CollectionProperty::TYPE_ROLLUP,
        ];
        $given = array_intersect_key($data, $kinds);

        if ($given === []) {
            return null;
        }

        $options = $field->options ?? [];

        foreach ($given as $key => $value) {
            abort_unless($field->type === $kinds[$key], 422);
            $options[$key] = is_string($value) ? trim($value) : $value;
        }

        if (isset($given['relation']) && $given['relation'] !== CollectionProperty::ROLLUP_CHILDREN) {
            $options['relation'] = (int) $given['relation'];
            abort_unless($this->property($collection, (int) $given['relation'])->type === CollectionProperty::TYPE_RELATION, 422);
        }

        // Without a reminder there is no day on which a task could be made.
        if ($field->type === CollectionProperty::TYPE_DATE && ! isset($options['remind_days'])) {
            unset($options['remind_days'], $options['create_task']);
        }

        return $options;
    }

    private function move(Collection $collection, CollectionProperty $property, int $by): void
    {
        $ordered = CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->orderBy('id')->get()->all();
        $index = (int) array_search($property->id, array_column($ordered, 'id'), true);

        if (isset($ordered[$index + $by])) {
            [$ordered[$index], $ordered[$index + $by]] = [$ordered[$index + $by], $ordered[$index]];
        }

        foreach ($ordered as $position => $field) {
            CollectionProperty::whereKey($field->id)->update(['position' => $position + 1]);
        }

        $property->refresh();
    }

    private function find(int $id): Collection
    {
        return Collection::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function property(Collection $collection, int $id): CollectionProperty
    {
        return CollectionProperty::where('collection_id', $collection->id)->findOrFail($id);
    }

    private function entry(int $id): Item
    {
        $item = Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->where('type', Item::TYPE_ENTRY)->findOrFail($id);
        ApiTaskLens::guard($item);

        return $item;
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * Presses a button column for one entry.
     */
    public function pressButton(int $collection, int $property, int $item): JsonResponse
    {
        $model = $this->find($collection);
        $field = $this->property($model, $property);
        abort_unless($field->type === CollectionProperty::TYPE_BUTTON, 422);
        $entry = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)->findOrFail($item);

        return $this->ok(['message' => EntryButton::press($field, $entry, $this->user(), $this->memberIds())]);
    }

    /**
     * Moves entries of the timeline that begin before what they wait for is over.
     */
    public function settle(Request $request, int $collection): JsonResponse
    {
        $model = $this->find($collection);
        $data = $request->validate(['waits' => ['required', 'integer'], 'start' => ['required', 'integer'], 'end' => ['nullable', 'integer']]);
        $columns = $this->columns($model);
        $date = fn (mixed $id): ?CollectionProperty => $columns->first(fn (CollectionProperty $column): bool => $column->id === (int) $id && $column->type === CollectionProperty::TYPE_DATE);
        $relation = EntryDependencies::columns($columns)->firstWhere('id', $data['waits']) ?? abort(422);
        $start = $date($data['start']) ?? abort(422);
        $entries = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)->get()->toBase();

        return $this->ok(['moved' => EntryDependencies::settle($entries, $relation, $start, $date($data['end'] ?? 0))]);
    }

    /**
     * @return list<int>
     */
    private function memberIds(): array
    {
        return $this->household()->members()->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, CollectionProperty>
     */
    private function columns(Collection $collection): \Illuminate\Support\Collection
    {
        return CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->orderBy('id')->get()->toBase();
    }

    /**
     * @return array<string, mixed>
     */
    private function setup(Collection $collection): array
    {
        $members = [];

        foreach ($this->household()->members()->with('user:id,name')->get() as $member) {
            $members[] = ['id' => (int) $member->user_id, 'name' => (string) $member->user?->name];
        }

        return [
            'id' => $collection->id,
            'name' => $collection->name,
            'icon' => $collection->icon ?: Collection::DEFAULT_ICON,
            'private' => $collection->isPrivate(),
            'protected' => (bool) $collection->protected,
            'map_enabled' => (bool) $collection->map_enabled,
            'lookups' => true,
            'buttons' => true,
            'repeats' => true,
            'cells' => true,
            'exports' => true,
            'converts' => SourceAi::isConfigured(),
            'chart' => EntryChart::sanitize($collection->chart, $this->columns($collection)),
            'system' => $collection->system_key !== null,
            'share_url' => $collection->public_token ? route('collections.public', $collection->public_token) : null,
            'share_expires_at' => $this->moment($collection->getAttribute('public_expires_at')),
            'members' => $members,
            'me' => $this->user()->id,
            'title_name' => $collection->title_name,
            'title_type' => TitleColumn::type($collection),
            'title_summary' => ColumnSummary::current($title = TitleColumn::property($collection)),
            'title_round' => ColumnSummary::rounding($title),
            'color_rules' => ColorRules::of($collection),
            'entry_templates' => array_map(fn (array $template): array => ['values' => (object) $template['values']] + $template, EntryCopies::templates($collection)),
            'default_view' => $collection->default_view,
            'start_view' => $collection->startView(),
            'views' => CollectionView::listOf($collection->id),
            'properties' => ($columns = $this->columns($collection))->map(fn (CollectionProperty $property): array => [
                'id' => $property->id, 'name' => $property->name, 'type' => $property->type, 'options' => $property->options, 'system_key' => $property->system_key, 'required' => (bool) $property->required, 'help' => $property->help, 'default' => $property->default_value,
                'layout' => $property->layout, 'summary' => ColumnSummary::current($property), 'round' => ColumnSummary::rounding($property), 'format' => PropertyFormat::numberFormat($property), 'types' => PropertyConversion::targets($property),
                'problem' => $property->type === CollectionProperty::TYPE_FORMULA ? FormulaEvaluator::problem($property->formulaExpression(), $columns, $collection->titleName()) : null,
                'button' => $property->type === CollectionProperty::TYPE_BUTTON ? EntryButton::config($property) : null,
            ])->all(),
        ];
    }
}
