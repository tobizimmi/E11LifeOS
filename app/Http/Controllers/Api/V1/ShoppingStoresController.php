<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\ShoppingStore;
use App\Support\Shopping\MyLists;
use App\Support\Shopping\StoreRoute;
use App\Support\ShoppingAisles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The stores of the household for the app: the order of their sections, whether it follows the
 * ticking off, and which store the shopping list belongs to.
 */
class ShoppingStoresController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok($this->data());
    }

    public function store(Request $request): JsonResponse
    {
        $household = $this->household();
        $name = trim($request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        $store = ShoppingStore::firstOrCreate(['household_id' => $household->id, 'name' => $name], ['position' => (int) ShoppingStore::where('household_id', $household->id)->max('position') + 1]);
        MyLists::ownStandard($this->user(), $household->id)->update(['store_id' => $store->id]);

        return $this->ok($this->data(), 201);
    }

    public function update(Request $request, int $store): JsonResponse
    {
        $model = $this->find($store);
        $data = $request->validate([
            'learns' => ['sometimes', 'boolean'],
            'aisle_order' => ['sometimes', 'array'],
            'aisle_order.*' => [Rule::in(array_keys(ShoppingAisles::all()))],
        ]);

        if (array_key_exists('aisle_order', $data)) {
            // Sorted by hand: that counts, learning starts afresh.
            StoreRoute::forget($model);
            $data['aisle_order'] = array_values($data['aisle_order']);
        }

        $model->update($data);

        return $this->ok($this->data());
    }

    /**
     * The store of the app's shopping list; null for none.
     */
    public function choose(Request $request): JsonResponse
    {
        $id = $request->validate(['store_id' => ['present', 'nullable', 'integer']])['store_id'];
        MyLists::ownStandard($this->user(), $this->household()->id)->update(['store_id' => $id !== null ? $this->find((int) $id)->id : null]);

        return $this->ok($this->data());
    }

    /**
     * @return array<string, mixed>
     */
    private function data(): array
    {
        $household = $this->household();
        $list = MyLists::ownStandard($this->user(), $household->id)->load('store');

        if ($list->store instanceof ShoppingStore) {
            StoreRoute::settle($list->store);
        }

        $labels = ShoppingAisles::all();

        return [
            'store_id' => $list->store_id,
            'stores' => ShoppingStore::where('household_id', $household->id)->orderBy('position')->orderBy('id')->get()->map(fn (ShoppingStore $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'learns' => $store->learns,
                'learned' => ($store->learned ?? []) !== [],
                'aisles' => array_map(fn (string $key): array => ['key' => $key, 'label' => $labels[$key]['label'], 'icon' => $labels[$key]['icon']], $store->aisleOrder()),
            ])->all(),
        ];
    }

    private function find(int $id): ShoppingStore
    {
        return ShoppingStore::where('household_id', $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
