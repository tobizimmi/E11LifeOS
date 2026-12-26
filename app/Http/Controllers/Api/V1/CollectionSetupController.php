<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\CollectionTemplate;
use App\Models\CollectionView;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Support\CollectionTemplates;
use App\Support\ConvertsToTask;
use App\Support\Security\ApiTaskLens;
use App\Support\ShoppingLists;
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
    /** Kinds of fields the app can create; computed ones and files need the web version. */
    private const TYPES = [
        CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_SELECT,
        CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_URL, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS,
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
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:100'], 'icon' => ['sometimes', 'nullable', 'string', 'max:16'], 'default_view' => ['sometimes', 'nullable', Rule::in(Collection::VIEWS)]]);
        $model->update($data);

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
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:100'], 'required' => ['sometimes', 'boolean'], 'move' => ['sometimes', 'in:up,down']]);

        if (isset($data['move'])) {
            $this->move($model, $field, $data['move'] === 'up' ? -1 : 1);
            unset($data['move']);
        }

        $field->update($data);

        return $this->ok($this->setup($model));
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
            'system' => $collection->system_key !== null,
            'share_url' => $collection->public_token ? route('collections.public', $collection->public_token) : null,
            'share_expires_at' => $this->moment($collection->getAttribute('public_expires_at')),
            'members' => $members,
            'me' => $this->user()->id,
            'default_view' => $collection->default_view,
            'start_view' => $collection->startView(),
            'views' => CollectionView::listOf($collection->id),
            'properties' => CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->orderBy('id')->get()->map(fn (CollectionProperty $property): array => [
                'id' => $property->id, 'name' => $property->name, 'type' => $property->type, 'options' => $property->options, 'system_key' => $property->system_key, 'required' => (bool) $property->required,
            ])->all(),
        ];
    }
}
