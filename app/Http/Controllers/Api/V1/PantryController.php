<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Support\Pantry;
use App\Support\Shopping\MyLists;
use App\Support\ShoppingLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The pantry for the app: what is in stock (groceries and household supplies), one more / one
 * less, and putting what runs low on the shopping list.
 */
class PantryController extends ApiController
{
    public function index(): JsonResponse
    {
        $household = $this->household();
        $collection = Pantry::ensure($this->user(), $household->id);

        return $this->ok([
            // Tells the app that the crisis stock is known here, also while the pantry is empty.
            'has_crisis_stock' => true,
            'kinds' => collect(Pantry::kindOptions())->map(fn (array $kind) => ['key' => $kind['id'], 'label' => $kind['name']])->all(),
            'places' => collect(Pantry::places($collection))->map(fn (string $name, string $id) => ['key' => $id, 'label' => $name])->values()->all(),
            'items' => $this->rows($household->id),
        ]);
    }

    /**
     * Adds an entry, or adds the quantity to an existing one with the same name.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->entry($request);

        $household = $this->household();
        $item = Pantry::add($this->user(), $household->id, $data);

        return $this->ok(collect($this->rows($household->id))->firstWhere('id', $item->id), 201);
    }

    /**
     * Changes an entry to what the form says.
     */
    public function update(Request $request, int $item): JsonResponse
    {
        $entry = Pantry::update($this->user(), $this->find($item), $this->entry($request));

        return $this->ok(collect($this->rows($this->household()->id))->firstWhere('id', $entry->id));
    }

    /**
     * Back to the normal stock, to use it up.
     */
    public function release(int $item): JsonResponse
    {
        $entry = $this->find($item);
        Pantry::setCrisis($entry, false);

        return $this->ok(collect($this->rows($this->household()->id))->firstWhere('id', $entry->id));
    }

    /**
     * One more or one less of an entry (never below zero).
     */
    public function adjust(Request $request, int $item): JsonResponse
    {
        $data = $request->validate(['delta' => ['required', 'integer', Rule::in([-1, 1])]]);
        $entry = $this->find($item);
        Pantry::adjust($entry, (int) $data['delta']);

        return $this->ok(collect($this->rows($this->household()->id))->firstWhere('id', $entry->id));
    }

    /**
     * Puts one entry (or, without an id, everything running low) on the shopping list.
     */
    public function toShopping(Request $request): JsonResponse
    {
        $data = $request->validate(['item' => ['nullable', 'integer'], 'crisis' => ['nullable', 'boolean']]);
        $household = $this->household();
        $itemId = $data['item'] ?? null;

        $rows = Pantry::inventory($this->user(), $household->id)
            ->filter(fn (array $row) => $itemId === null ? $row['low'] && (! isset($data['crisis']) || $row['crisis'] === (bool) $data['crisis']) : $row['item']->id === $itemId);
        abort_if($itemId !== null && $rows->isEmpty(), 404);

        $list = MyLists::ownStandard($this->user(), $household->id);

        foreach ($rows as $row) {
            ShoppingLists::add($list, $row['name'], Pantry::missing($row), $this->user()->id);
        }

        return $this->ok(['added' => $rows->count()]);
    }

    public function destroy(int $item): JsonResponse
    {
        return $this->deleted($this->find($item));
    }

    /**
     * @return array{name: string, kind: string, quantity: ?float, unit: string, minimum: ?float, place: string, best_before: ?string, crisis: bool}
     */
    private function entry(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in([Pantry::KIND_FOOD, Pantry::KIND_SUPPLIES])],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'unit' => ['nullable', 'string', 'max:30'],
            'minimum' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'place' => ['nullable', 'string', 'max:20'],
            'crisis' => ['nullable', 'boolean'],
            'best_before' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return [
            'name' => $data['name'],
            'kind' => $data['kind'],
            'quantity' => ($data['quantity'] ?? null) !== null ? (float) $data['quantity'] : null,
            'unit' => trim((string) ($data['unit'] ?? '')),
            'minimum' => ($data['minimum'] ?? null) !== null ? (float) $data['minimum'] : null,
            'place' => (string) ($data['place'] ?? ''),
            'best_before' => ($data['best_before'] ?? null) ?: null,
            'crisis' => (bool) ($data['crisis'] ?? false),
        ];
    }

    private function find(int $itemId): Item
    {
        // Without a pantry there is nothing to find; asking for "no collection" would find any page.
        $collection = Pantry::collectionFor($this->household()->id) ?? abort(404);

        return Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->where('collection_id', $collection->id)->find($itemId) ?? abort(404);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $householdId): array
    {
        return Pantry::inventory($this->user(), $householdId)->map(fn (array $row) => [
            'id' => $row['item']->id,
            'name' => $row['name'],
            'quantity' => $row['quantity'],
            'unit' => $row['unit'],
            'minimum' => $row['minimum'],
            'best_before' => $row['best_before']?->toDateString(),
            'kind' => $row['kind'],
            'crisis' => $row['crisis'],
            'place' => $row['place'],
            'place_id' => $row['place_id'],
            'low' => $row['low'],
        ])->values()->all();
    }
}
