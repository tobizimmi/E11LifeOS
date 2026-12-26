<?php

namespace App\Http\Controllers\Api\V1;

use App\Jobs\LoadTripPlaces;
use App\Models\Trip;
use App\Models\TripPlace;
use App\Models\TripStop;
use App\Support\Life\PlaceFinder;
use App\Support\Life\TripDiscover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Mobile API: "Discover" of a trip – sights, restaurants … of the trip area with pictures and links,
 * searching for any place, and putting places into the plan.
 */
class TripDiscoverController extends ApiController
{
    /** The best described places of all kinds, on top of the categories of {@see TripDiscover}. */
    private const TIPS = 'tips';

    public function index(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $categories = TripDiscover::categories();
        $data = $request->validate([
            'category' => ['nullable', Rule::in([self::TIPS, ...array_keys($categories)])],
            'visited' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);
        $category = $data['category'] ?? self::TIPS;
        $limit = (int) ($data['limit'] ?? 30);

        // Trips without a destination or a place on the map have no area to look at.
        $located = (bool) $model->destination || $model->stops->contains(fn (TripStop $stop): bool => $stop->hasPosition());

        if ($model->places_loaded_at === null && $located) {
            LoadTripPlaces::start($model);
        }

        $visited = $model->visited_places ?? [];
        $counts = $model->places()->when($visited !== [], fn ($query) => $query->whereNotIn('osm_id', $visited))
            ->selectRaw('category, COUNT(*) as total')->groupBy('category')->pluck('total', 'category');
        $places = $category === self::TIPS
            ? TripDiscover::highlights($model, ['sights', 'museums', 'nature', 'activities'], 10)->concat(TripDiscover::highlights($model, ['restaurants', 'cafes', 'bars'], 5))
            : $model->places()->whereIn('category', $categories[$category]['types'])
                ->when(! ($data['visited'] ?? false) && $visited !== [], fn ($query) => $query->whereNotIn('osm_id', $visited))->get()
                ->sortBy(fn (TripPlace $place): array => [-TripDiscover::richness($place), mb_strtolower($place->name)])->values();

        return $this->ok([
            'destination' => $model->destination,
            'located' => $located,
            'loading' => Cache::has(LoadTripPlaces::lockKey($model->id)),
            'category' => $category,
            'categories' => array_map(fn (string $key, array $entry): array => [
                'key' => $key, 'label' => $entry['label'], 'icon' => $entry['icon'], 'count' => array_sum(array_map(fn (string $type): int => (int) ($counts[$type] ?? 0), $entry['types'])),
            ], array_keys($categories), $categories),
            'visited_count' => count($visited),
            'places' => $this->places($model, $places->take($limit)),
            'more' => $places->count() > $limit,
        ]);
    }

    /**
     * A few sentences about the destination; an answer of its own because Wikipedia is asked the first time.
     */
    public function about(int $trip): JsonResponse
    {
        $model = $this->find($trip);

        return $this->ok($model->destination ? TripDiscover::destinationSummary((string) $model->destination, app()->getLocale()) : null);
    }

    /**
     * The picture of a place known through its Wikipedia article.
     */
    public function picture(int $trip, int $place): JsonResponse
    {
        $article = $this->find($trip)->places()->findOrFail($place)->info['wikipedia'] ?? null;

        return $this->ok(['url' => $article ? TripDiscover::wikipediaThumbnail($article) : null]);
    }

    /**
     * Any place by name: first those of the trip area, then OpenStreetMap.
     */
    public function search(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $term = trim($request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $known = $model->places()->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')->limit(60)->get()
            ->sortBy(fn (TripPlace $place): array => [str_starts_with(mb_strtolower($place->name), mb_strtolower($term)) ? 0 : 1, -TripDiscover::richness($place)])->take(8)->values();
        $area = $model->map_area;
        $found = PlaceFinder::search($term, is_array($area) && count($area) === 4 ? array_values($area) : null);
        $new = array_values(array_filter($found, fn (array $place): bool => ! $known->contains(fn (TripPlace $other): bool => $other->name === $place['name'] && abs($other->lat - $place['lat']) < 0.001)));

        return $this->ok(['places' => $this->places($model, $known), 'found' => array_map(fn (array $place): array => array_intersect_key($place, array_flip(['name', 'address', 'lat', 'lng', 'kind'])), $new)]);
    }

    /**
     * Puts a place into the plan, without a day as an idea.
     */
    public function plan(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate([
            'place_id' => ['nullable', 'integer'],
            'name' => ['required_without:place_id', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'lat' => ['required_without:place_id', 'numeric', 'between:-90,90'],
            'lng' => ['required_without:place_id', 'numeric', 'between:-180,180'],
            'kind' => ['nullable', Rule::in(TripStop::KINDS)],
            'day' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (isset($data['place_id'])) {
            $place = $model->places()->findOrFail($data['place_id']);
            $data = ['name' => mb_substr($place->name, 0, 150), 'address' => $place->address, 'lat' => $place->lat, 'lng' => $place->lng, 'kind' => $place->kind, 'day' => $data['day'] ?? null];
        }

        $day = $data['day'] ?? null;
        $stop = $model->stops()->create([
            'kind' => $data['kind'] ?? 'sight', 'title' => $data['name'], 'day' => $day,
            'location' => ($data['address'] ?? null) ?: null, 'lat' => (float) $data['lat'], 'lng' => (float) $data['lng'],
            'position' => (int) $model->stops()->when($day, fn ($query) => $query->whereDate('day', $day), fn ($query) => $query->whereNull('day'))->max('position') + 1,
            'created_by' => $this->user()->id,
        ]);

        return $this->ok(['id' => $stop->id], 201);
    }

    public function visited(int $trip, int $place): JsonResponse
    {
        $model = $this->find($trip);

        return $this->ok(['visited' => TripDiscover::toggleVisited($model, $model->places()->findOrFail($place)->osm_id)]);
    }

    /**
     * Loads the places anew, on request for the part of the map the app shows.
     */
    public function load(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate([
            'south' => ['nullable', 'required_with:west,north,east', 'numeric', 'between:-90,90'],
            'west' => ['nullable', 'required_with:south,north,east', 'numeric', 'between:-180,180'],
            'north' => ['nullable', 'required_with:south,west,east', 'numeric', 'between:-90,90', 'gt:south'],
            'east' => ['nullable', 'required_with:south,west,north', 'numeric', 'between:-180,180', 'gt:west'],
        ]);
        $area = isset($data['south']) ? ['map_area' => [(float) $data['south'], (float) $data['west'], (float) $data['north'], (float) $data['east']]] : [];
        $model->forceFill(['places_loaded_at' => null] + $area)->save();
        Cache::forget(LoadTripPlaces::lockKey($model->id));
        LoadTripPlaces::start($model);

        return $this->ok();
    }

    /**
     * @param  Collection<int, TripPlace>  $places
     * @return list<array<string, mixed>>
     */
    private function places(Trip $trip, Collection $places): array
    {
        $planned = $trip->stops->pluck('title')->all();

        return array_values($places->map(function (TripPlace $place) use ($trip, $planned): array {
            $info = $place->info ?? [];
            $direct = isset($info['image']) || isset($info['commons']);

            return [
                'id' => $place->id, 'name' => $place->name, 'address' => $place->address, 'lat' => $place->lat, 'lng' => $place->lng, 'kind' => $place->kind,
                'cuisine' => isset($info['cuisine']) ? ucfirst($info['cuisine']) : null,
                'opening_hours' => $info['opening_hours'] ?? null,
                'image' => $direct ? TripDiscover::imageUrl($place) : null,
                // Asked for one by one, as Wikipedia has to be read first.
                'picture' => ! $direct && isset($info['wikipedia']),
                'visited' => TripDiscover::isVisited($trip, $place),
                'planned' => in_array($place->name, $planned, true),
                'links' => TripDiscover::links($place, $trip->destination),
            ];
        })->all());
    }

    private function find(int $id): Trip
    {
        $household = $this->user()->currentHousehold() ?? abort(404);

        return Trip::query()->visibleTo($this->user(), $household->id)->with('stops')->findOrFail($id);
    }
}
