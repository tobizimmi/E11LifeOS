<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Support\PageRevisions;
use App\Support\PropertyDisplay;
use App\Support\Sharing;
use App\Support\ShoppingLists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API: lists, pages and collections other households share through a group, with what group
 * members may do with them ({@see Sharing::permissions()}).
 */
class SharedContentController extends ApiController
{
    /** Fields with values that mean something outside the household (no persons, links to entries or files). */
    private const FIELDS = [
        CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_SELECT,
        CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_URL,
    ];

    // ── Shopping list ────────────────────────────────────────────────
    public function shoppingList(int $list): JsonResponse
    {
        return $this->ok($this->listData($this->findList($list)));
    }

    public function addToList(Request $request, int $list): JsonResponse
    {
        $model = $this->findList($list);
        ShoppingLists::add($model, $request->validate(['label' => ['required', 'string', 'max:255']])['label'], null, $this->user()->id);

        return $this->ok($this->listData($model), 201);
    }

    public function toggleOnList(int $list, int $entry): JsonResponse
    {
        $model = $this->findList($list);
        $row = ShoppingListEntry::where('shopping_list_id', $model->id)->findOrFail($entry);
        $row->update(['checked' => ! $row->checked]);

        return $this->ok($this->listData($model));
    }

    // ── Page ─────────────────────────────────────────────────────────
    public function page(int $page): JsonResponse
    {
        return $this->ok($this->pageData($this->findPage($page)));
    }

    public function updatePage(Request $request, int $page): JsonResponse
    {
        $model = $this->findPage($page);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'body' => ['nullable', 'string', 'max:100000']]);
        PageRevisions::record($model, $this->user(), $data['title'], array_key_exists('body', $data) ? (string) $data['body'] : $model->body());
        $model->update(['title' => $data['title'], 'content' => [...($model->content ?? []), ...(array_key_exists('body', $data) ? ['body' => (string) $data['body']] : [])]]);

        return $this->ok($this->pageData($model));
    }

    // ── Collection ───────────────────────────────────────────────────
    public function collection(int $collection): JsonResponse
    {
        return $this->ok($this->collectionData($this->findCollection($collection)));
    }

    public function addToCollection(Request $request, int $collection): JsonResponse
    {
        $model = $this->findCollection($collection);
        Item::create([
            'household_id' => $model->household_id,
            'collection_id' => $model->id,
            'type' => Item::TYPE_ENTRY,
            'visibility' => Item::VISIBILITY_SHARED,
            'title' => $request->validate(['title' => ['required', 'string', 'max:255']])['title'],
            'content' => ['body' => ''],
            'created_by' => $this->user()->id,
        ]);

        return $this->ok($this->collectionData($model), 201);
    }

    public function toggleInCollection(int $collection, int $entry): JsonResponse
    {
        $model = $this->findCollection($collection);
        $row = $this->entries($model)->findOrFail($entry);
        $row->update(['done' => ! $row->done, 'completed_at' => $row->done ? null : now()]);

        return $this->ok($this->collectionData($model));
    }

    /**
     * @return array<string, mixed>
     */
    private function listData(ShoppingList $list): array
    {
        return [
            'name' => $list->name,
            'household' => $this->owner($list->household_id),
            'entries' => ShoppingListEntry::where('shopping_list_id', $list->id)->orderBy('checked')->orderBy('label')->get()
                ->map(fn (ShoppingListEntry $entry): array => ['id' => $entry->id, 'label' => $entry->label, 'quantity' => $entry->quantity, 'note' => $entry->note, 'checked' => (bool) $entry->checked])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(Item $page): array
    {
        return ['title' => $page->title, 'icon' => $page->icon, 'body' => $page->body(), 'household' => $this->owner($page->household_id), 'updated_at' => $this->moment($page->updated_at)];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectionData(Collection $collection): array
    {
        $fields = CollectionProperty::where('collection_id', $collection->id)->whereIn('type', self::FIELDS)->orderBy('position')->limit(4)->get();

        return [
            'name' => $collection->name,
            'icon' => $collection->icon ?: Collection::DEFAULT_ICON,
            'household' => $this->owner($collection->household_id),
            'entries' => $this->entries($collection)->orderBy('done')->latest('id')->limit(500)->get()->map(fn (Item $entry): array => [
                'id' => $entry->id,
                'title' => $entry->title,
                'done' => (bool) $entry->done,
                'values' => $fields->map(fn (CollectionProperty $field): array => ['name' => $field->name, 'text' => (string) (PropertyDisplay::format($field, $entry, [], [])['text'] ?? '')])
                    ->filter(fn (array $value): bool => $value['text'] !== '')->values()->all(),
            ])->all(),
        ];
    }

    /**
     * Private entries of the other household stay private.
     *
     * @return Builder<Item>
     */
    private function entries(Collection $collection): Builder
    {
        return Item::query()->where('collection_id', $collection->id)->where('household_id', $collection->household_id)->where('visibility', Item::VISIBILITY_SHARED);
    }

    /**
     * The household the content comes from.
     */
    private function owner(int $household): ?string
    {
        return Household::whereKey($household)->value('name');
    }

    private function findList(int $id): ShoppingList
    {
        $list = $this->find(Sharing::SHOPPING, $id);

        return $list instanceof ShoppingList ? $list : abort(404);
    }

    private function findPage(int $id): Item
    {
        $page = $this->find(Sharing::PAGE, $id);

        return $page instanceof Item ? $page : abort(404);
    }

    private function findCollection(int $id): Collection
    {
        $collection = $this->find(Sharing::COLLECTION, $id);

        return $collection instanceof Collection ? $collection : abort(404);
    }

    private function find(string $type, int $id): mixed
    {
        return Sharing::find($type, $id, $this->user(), $this->user()->currentHousehold()->id ?? 0);
    }
}
