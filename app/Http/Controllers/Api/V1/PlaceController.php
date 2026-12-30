<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Models\Place;
use App\Support\Places\PlaceCategories;
use App\Support\Places\PlaceMap;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Places to remember for the app: restaurants, cafés and sights with rating and visits.
 */
class PlaceController extends ApiController
{
    public function index(): JsonResponse
    {
        $places = $this->places();

        return $this->ok([
            'categories' => $this->categories($places->pluck('category')->all()),
            'map_enabled' => PlaceMap::isOn($this->household()->id),
            'places' => $places->map(fn (Place $place) => $this->placeData($place))->all(),
        ]);
    }

    /**
     * Positions for the map; each question finds one more place, until none is waiting.
     */
    public function map(): JsonResponse
    {
        abort_unless(PlaceMap::isOn($this->household()->id), 409, __('The map is switched off.'));
        $places = $this->places();
        $isAnswering = PlaceMap::locateNext($places);
        $state = PlaceMap::state($places);

        return $this->ok([
            'pins' => $places->whereNotNull('latitude')->map(fn (Place $place) => ['id' => $place->id, 'lat' => $place->latitude, 'lng' => $place->longitude])->values()->all(),
            'waiting' => $state['waiting'],
            'unknown' => $state['unknown']->pluck('id')->all(),
            'without' => $state['without'],
            'failed' => ! $isAnswering,
        ]);
    }

    public function switchMap(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        PlaceMap::switch($this->household()->id, (bool) $data['enabled']);

        return $this->ok(['map_enabled' => (bool) $data['enabled']]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $this->categoryInput($request);
        $category = PlaceCategories::save($this->household()->id, null, $data['name'], $data['icon'] ?? null);

        return $this->ok(['key' => $category->key(), 'categories' => $this->categories()], 201);
    }

    public function updateCategory(Request $request, int $category): JsonResponse
    {
        $data = $this->categoryInput($request);
        PlaceCategories::save($this->household()->id, $category, $data['name'], $data['icon'] ?? null);

        return $this->ok(['categories' => $this->categories()]);
    }

    /**
     * Its places stay and move to "Other".
     */
    public function destroyCategory(int $category): JsonResponse
    {
        PlaceCategories::delete($this->household()->id, $category);

        return $this->ok(['categories' => $this->categories()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $visited = (bool) ($data['visited'] ?? false);

        $place = Place::create($this->attributes($data) + $this->position($data) + [
            'household_id' => $this->household()->id,
            'created_by' => $this->user()->id,
            'visibility' => ($data['private'] ?? false) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'visited' => $visited,
            'visit_count' => $visited ? 1 : 0,
            'last_visited_on' => $visited ? today() : null,
        ]);

        return $this->ok($this->placeData($place->refresh()), 201);
    }

    public function update(Request $request, int $place): JsonResponse
    {
        $model = $this->find($place);
        $data = $this->validated($request, $model);
        $attributes = $this->onlySent($request, $this->attributes($data));

        if (array_key_exists('private', $data) && $model->created_by === $this->user()->id) {
            $attributes['visibility'] = $data['private'] ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;
        }

        if (array_key_exists('visited', $data)) {
            $attributes['visited'] = (bool) $data['visited'];
        }

        $model->update($attributes + $this->position($data));

        return $this->ok($this->placeData($model));
    }

    /**
     * Counts one more visit today.
     */
    public function visit(int $place): JsonResponse
    {
        $model = $this->find($place);
        $model->update(['visited' => true, 'visit_count' => $model->visit_count + 1, 'last_visited_on' => today()]);

        return $this->ok($this->placeData($model));
    }

    /**
     * Rates the place with 1–5 stars (0 removes the rating); a rated place counts as visited.
     */
    public function rate(Request $request, int $place): JsonResponse
    {
        $data = $request->validate(['stars' => ['required', 'integer', 'between:0,5']]);
        $model = $this->find($place);
        $model->update([
            'rating' => $data['stars'] ?: null,
            'visited' => true,
            'visit_count' => max(1, $model->visit_count),
            'last_visited_on' => $model->last_visited_on ?? today(),
        ]);

        return $this->ok($this->placeData($model));
    }

    public function destroy(int $place): JsonResponse
    {
        $model = $this->find($place);
        abort_unless($model->household_id === $this->household()->id, 403);

        return $this->deleted($model);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Place $place = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', PlaceCategories::rule($this->household()->id, $place)],
            'cuisine' => ['nullable', 'string', 'max:60'],
            'hint' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'url' => ['nullable', 'url:http,https', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'price_level' => ['nullable', 'integer', 'between:1,4'],
            'recommended_by' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'visited' => ['sometimes', 'boolean'],
            'private' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = [
            'name' => trim($data['name']),
            'category' => $data['category'],
            'price_level' => ($data['price_level'] ?? null) !== null ? (int) $data['price_level'] : null,
        ];

        foreach (['cuisine', 'hint', 'address', 'city', 'url', 'phone', 'recommended_by', 'notes'] as $field) {
            $attributes[$field] = trim((string) ($data[$field] ?? '')) ?: null;
        }

        return $attributes;
    }

    /**
     * Where the phone stands ("I am here now"); only when it was sent.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function position(array $data): array
    {
        return isset($data['latitude'], $data['longitude']) ? ['latitude' => (float) $data['latitude'], 'longitude' => (float) $data['longitude'], 'located_at' => now()] : [];
    }

    /**
     * @return Collection<int, Place>
     */
    private function places(): Collection
    {
        return Place::query()->visibleTo($this->user(), $this->household()->id)->orderBy('name')->get();
    }

    /**
     * @param  list<string>  $used
     * @return list<array{key: string, label: string, icon: string, id: ?int}>
     */
    private function categories(array $used = []): array
    {
        return collect(PlaceCategories::shown($this->household()->id, $used))->map(fn (array $category, string $key) => ['key' => $key] + $category)->values()->all();
    }

    /**
     * @return array{name: string, icon?: ?string}
     */
    private function categoryInput(Request $request): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:40'], 'icon' => ['nullable', 'string', 'max:16']]);
    }

    private function find(int $id): Place
    {
        return Place::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function placeData(Place $place): array
    {
        return [
            'id' => $place->id,
            'name' => $place->name,
            'category' => $place->category,
            'cuisine' => $place->cuisine,
            'hint' => $place->hint,
            'latitude' => $place->latitude,
            'longitude' => $place->longitude,
            'address' => $place->address,
            'city' => $place->city,
            'url' => $place->url,
            'phone' => $place->phone,
            'price_level' => $place->price_level,
            'rating' => $place->rating,
            'recommended_by' => $place->recommended_by,
            'notes' => $place->notes,
            'visited' => (bool) $place->visited,
            'visit_count' => (int) $place->visit_count,
            'last_visited_on' => $place->last_visited_on?->toDateString(),
            'maps_url' => $place->mapsUrl(),
            'private' => $place->isPrivate(),
            'mine' => $place->created_by === $this->user()->id,
        ];
    }
}
