<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\EntryList;
use App\Support\Security\ApiTaskLens;
use App\Support\Security\ProtectedCollections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API for the generic collections/items system (notes, pantry/household supplies and custom
 * databases). It lets the app read and edit these entries offline and sync the changes back; tasks
 * keep their own dedicated endpoints in {@see LifeController}.
 */
class CollectionController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $household = $this->household();

        $closed = ProtectedCollections::areClosed($this->user());

        // Older apps do not know closed collections: there they are missing until the areas are open.
        return $this->ok(
            Collection::query()->visibleTo($this->user(), $household->id)
                ->when($closed && ! $request->boolean('locked'), fn ($query) => $query->where('protected', false))
                ->withCount('items')->orderBy('name')->get()
                ->map(fn (Collection $collection) => $collection->protected && $closed
                    ? ['item_count' => 0, 'locked' => true] + $this->collectionData($collection)
                    : $this->collectionData($collection))
                ->all()
        );
    }

    /**
     * One collection with its property definitions and its visible entries.
     */
    public function items(Collection $collection): JsonResponse
    {
        $this->authorizeCollection($collection);

        return $this->ok([
            'collection' => $this->collectionData($collection) + [
                'properties' => CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->get()
                    ->map(fn (CollectionProperty $property) => [
                        'id' => $property->id,
                        'name' => $property->name,
                        'type' => $property->type,
                        'options' => $property->options,
                        'system_key' => $property->system_key,
                    ])->all(),
            ],
            'items' => Item::query()->forHousehold($collection->household_id)->visibleTo($this->user())
                ->where('collection_id', $collection->id)
                ->when($collection->isTasks(), fn ($query) => $query->inTaskLens(Space::CONTEXT_PERSONAL, $collection->household_id))
                ->orderBy('position')->orderBy('id')->get()
                ->map(fn (Item $item) => $this->itemData($item))->all(),
        ]);
    }

    public function storeItem(Request $request, Collection $collection): JsonResponse
    {
        $this->authorizeCollection($collection);
        $data = $this->validateItem($request);

        $item = new Item([
            'household_id' => $collection->household_id,
            'collection_id' => $collection->id,
            'parent_id' => isset($data['parent_id']) ? $this->sibling($collection->id, $data['parent_id'])->id : null,
            'type' => $collection->isTasks() ? Item::TYPE_TODO : Item::TYPE_ENTRY,
            'visibility' => $collection->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'title' => $data['title'],
            'icon' => $data['icon'] ?? null,
            'content' => $data['content'] ?? null,
            'created_by' => $this->user()->id,
            'position' => (int) Item::where('collection_id', $collection->id)->max('position') + 1,
        ]);
        $item->save();

        $this->applyProperties($item, $collection, $data['properties'] ?? []);

        if (isset($data['tags'])) {
            $item->syncTagNames($data['tags']);
        }

        return $this->ok($this->itemData($item->fresh()), 201);
    }

    public function updateItem(Request $request, Item $item): JsonResponse
    {
        $this->authorizeItem($item);
        $data = $this->validateItem($request, required: false);

        $item->fill(array_filter([
            'title' => $data['title'] ?? null,
            'icon' => $data['icon'] ?? null,
            // Subtasks, contract details and the like stay when only the text is sent.
            'content' => isset($data['content']) ? [...($item->content ?? []), ...$data['content']] : null,
        ], fn ($value) => $value !== null));

        if (array_key_exists('parent_id', $data)) {
            $parent = $data['parent_id'] === null ? null : $this->sibling((int) $item->collection_id, $data['parent_id']);
            abort_if($parent !== null && ! EntryList::mayBelongTo($item, $parent), 422);
            $item->parent_id = $parent?->id;
        }

        if ($request->has('done')) {
            $item->done = (bool) $request->boolean('done');
        }

        $item->save();
        $this->applyProperties($item, Collection::findOrFail($item->collection_id), $data['properties'] ?? []);

        return $this->ok($this->itemData($item->fresh()));
    }

    public function duplicateItem(Item $item): JsonResponse
    {
        $this->authorizeItem($item);
        abort_if($item->collection_id === null, 404);

        return $this->ok($this->itemData(EntryCopies::duplicate($item, $this->user())->refresh()), 201);
    }

    /**
     * An entry of the collection the member can see.
     */
    private function sibling(int $collectionId, int $id): Item
    {
        return Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->where('collection_id', $collectionId)->findOrFail($id);
    }

    public function destroyItem(Item $item): JsonResponse
    {
        $this->authorizeItem($item);

        return $this->deleted($item, ['id' => $item->id]);
    }

    /**
     * @return array{title?: string, icon?: ?string, content?: array<string, mixed>|null, properties?: array<int|string, mixed>, parent_id?: ?int, tags?: array<int, string>}
     */
    private function validateItem(Request $request, bool $required = true): array
    {
        return $request->validate([
            'title' => [$required ? 'required' : 'sometimes', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:16'],
            'content' => ['nullable', 'array'],
            'properties' => ['nullable', 'array'],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'tags' => ['sometimes', 'array', 'max:50'],
            'tags.*' => ['string', 'max:50'],
        ]);
    }

    /**
     * Writes the given {propertyId: value} map, ignoring keys that are not real properties of the
     * collection so a stale app cannot set arbitrary data.
     *
     * @param  array<int|string, mixed>  $values
     */
    private function applyProperties(Item $item, Collection $collection, array $values): void
    {
        if ($values === []) {
            return;
        }

        $properties = $collection->properties()->get()->keyBy('id');
        $members = $this->household()->members()->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($values as $propertyId => $value) {
            // "12:time" is the time of field 12, see below.
            $property = ctype_digit((string) $propertyId) ? $properties->get((int) $propertyId) : null;
            $time = $propertyId.':time';

            if (is_string($value) && $value !== '' && ! str_contains($value, 'T') && $property instanceof CollectionProperty && $property->type === CollectionProperty::TYPE_DATE && array_key_exists($time, $values)) {
                $value .= 'T'.(is_string($values[$time]) ? $values[$time] : '');
            }

            // "12:end" is where a period of field 12 ends.
            if (is_string($value) && $value !== '' && ! str_contains($value, '/') && $property instanceof CollectionProperty && $property->type === CollectionProperty::TYPE_DATE && array_key_exists($propertyId.':end', $values)) {
                $value .= '/'.(is_string($values[$propertyId.':end']) ? $values[$propertyId.':end'] : '');
            }

            // Computed fields have no value of their own, files are attached in the web version.
            if ($property instanceof CollectionProperty && ! $property->isComputed() && ! $property->isFiles()) {
                $item->setPropertyValue($property, $property->normalizeValue($value, $members));
            }
        }

        $item->save();
    }

    /**
     * @return array{id: int, name: string, icon: string, is_tasks: bool, protected: bool, item_count: int}
     */
    private function collectionData(Collection $collection): array
    {
        return [
            'id' => $collection->id,
            'name' => $collection->name,
            'icon' => $collection->icon ?: Collection::DEFAULT_ICON,
            'is_tasks' => $collection->isTasks(),
            'protected' => (bool) $collection->protected,
            'item_count' => (int) ($collection->items_count ?? $collection->items()->count()),
        ];
    }

    /**
     * @return array{id: int, collection_id: int, parent_id: ?int, title: string, icon: ?string, content: array<string, mixed>|null, done: bool, properties: array<int, mixed>, position: int}
     */
    private function itemData(Item $item): array
    {
        return [
            'id' => $item->id,
            'collection_id' => (int) $item->collection_id,
            'parent_id' => $item->parent_id !== null ? (int) $item->parent_id : null,
            'title' => $item->title,
            'icon' => $item->icon,
            'content' => $item->content,
            'done' => (bool) $item->done,
            'properties' => ($item->properties ?? []),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
            'position' => (int) $item->position,
        ];
    }

    private function authorizeCollection(Collection $collection): void
    {
        abort_unless(
            Collection::query()->visibleTo($this->user(), $this->household()->id)->whereKey($collection->id)->exists(),
            404
        );
    }

    private function authorizeItem(Item $item): void
    {
        abort_unless(
            Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->whereKey($item->id)->exists(),
            404
        );
        ApiTaskLens::guard($item);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
