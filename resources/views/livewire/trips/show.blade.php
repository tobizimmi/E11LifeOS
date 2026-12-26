<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Jobs\LoadTripPlaces;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ChecklistTemplate;
use App\Models\ExpenseGroup;
use App\Models\Item;
use App\Models\Place;
use App\Models\Trip;
use App\Models\TripBooking;
use App\Models\TripFeedback;
use App\Models\TripPackingItem;
use App\Models\TripPlace;
use App\Support\Life\TripDiscover;
use App\Support\Life\TripFeedbackBox;
use App\Models\TripStop;
use App\Models\InboundMail;
use App\Support\Life\BookingMail;
use App\Support\Mail\MailIntake;
use App\Support\Life\ExchangeRates;
use App\Support\Life\TripCovers;
use App\Support\Life\TripDayPlanner;
use App\Support\Life\PlaceFinder;
use App\Support\Life\TripItinerary;
use App\Support\Life\TripPlanner;
use App\Support\Life\TripRoutes;
use App\Support\Weather;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * One trip, laid out like Lambus: a cover with countdown and travellers, the day-by-day plan with
 * ideas and drag & drop, routes per day, bookings with documents, costs and the packing list.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold, WithFileUploads;

    private const TABS = ['overview', 'plan', 'map', 'discover', 'bookings', 'costs', 'packing'];

    #[Locked]
    public int $tripId;

    /** overview, plan, map, bookings, costs or packing */
    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /**
     * @var array<string, mixed>
     */
    public array $booking = [];

    public ?int $editingBookingId = null;

    /**
     * @var array{label: string, category: string, person: string}
     */
    public array $item = ['label' => '', 'category' => 'other', 'person' => '', 'quantity' => 1];

    public string $template = 'beach';

    public string $templatePerson = '';

    /** Packing list shown: "shared" (everybody) or "mine" (only visible to the member). */
    #[Url(as: 'list', except: 'shared')]
    public string $packingList = 'shared';

    public string $templateName = '';

    public bool $templatePrivate = false;

    /** Discover: category of places shown (see TripDiscover::categories()). */
    public string $feedbackText = '';

    public string $feedbackStop = '';

    /**
     * Chosen day per suggestion when approving ("" = as an idea).
     *
     * @var array<int, string>
     */
    public array $suggestionDays = [];

    #[Url(as: 'what', except: 'restaurants')]
    public string $discoverCategory = 'restaurants';

    public string $discoverSearch = '';

    public int $discoverLimit = 24;

    public bool $showVisited = false;

    /** The plan shows only the entries of this type (e.g. all restaurants), or everything. */
    public ?string $planKind = null;

    /** The tips for the destination are loaded once the section is opened. */
    public bool $showTips = false;

    /**
     * @var array<string, mixed>
     */
    public array $details = [];

    /** Cover photo while uploading (saved right away). */
    public $cover = null;

    /**
     * @var array{kind: string, title: string, day: string, time: string, end_time: string, location: string, lat: string, lng: string, cost: string, notes: string}
     */
    public array $stop = [];

    public ?int $editingStopId = null;

    public bool $stopSheet = false;

    public string $idea = '';

    /** A saved booking confirmation (.eml) to read. */
    public $bookingMail = null;

    public string $bookingMailText = '';

    /**
     * Bookings read from a confirmation mail, waiting to be taken over.
     *
     * @var list<array{kind: string, title: string, provider: string, starts_at: string, ends_at: string, reference: string, amount: string, currency: string}>
     */
    public array $mailDrafts = [];

    /**
     * Forecast per day, loaded after the page is shown (keyed by Y-m-d).
     *
     * @var array<string, array{icon: string, label: string, min: int, max: int, rain: int}>
     */
    #[Locked]
    public array $weather = [];

    /** Amount for the currency converter of the overview (in the trip's currency). */
    public string $convertAmount = '100';

    public function mount(Trip $trip): void
    {
        $this->resolveHousehold();
        $this->tripId = $this->findTrip($trip->id)->id;
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'overview';
        $this->packingList = $this->packingList === 'mine' ? 'mine' : 'shared';
        $this->resetStop();
        $this->resetBooking();
        $this->fillDetails();
    }

    private function findTrip(?int $id = null): Trip
    {
        return Trip::query()->visibleTo($this->currentUser(), (int) $this->householdId)->find($id ?? $this->tripId) ?? abort(404);
    }

    private function resetBooking(string $kind = 'flight'): void
    {
        $this->booking = ['kind' => $kind, 'title' => '', 'provider' => '', 'starts_at' => '', 'ends_at' => '', 'reference' => '', 'cost' => '', 'currency' => $this->findTrip()->currency ?: 'EUR', 'paid' => false, 'notes' => ''];
        $this->editingBookingId = null;
        $this->resetValidation();
    }

    private function fillDetails(): void
    {
        $trip = $this->findTrip();
        $this->details = [
            'title' => $trip->title, 'destination' => (string) $trip->destination,
            'starts_on' => $trip->starts_on->toDateString(), 'ends_on' => $trip->ends_on->toDateString(),
            'budget' => $trip->budget !== null ? number_format($trip->budget, 2, ',', '') : '', 'travelers' => (string) $trip->travelers,
            'notes' => (string) $trip->notes, 'private' => $trip->visibility === Item::VISIBILITY_PRIVATE,
            'currency' => (string) $trip->currency,
        ];
    }

    public function saveDetails(): void
    {
        $this->details['budget'] = TripPlanner::number((string) $this->details['budget']);
        $data = $this->validate([
            'details.title' => ['required', 'string', 'max:150'],
            'details.destination' => ['nullable', 'string', 'max:150'],
            'details.starts_on' => ['required', 'date'],
            'details.ends_on' => ['required', 'date', 'after_or_equal:details.starts_on'],
            'details.budget' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'details.travelers' => ['nullable', 'string', 'max:255'],
            'details.notes' => ['nullable', 'string', 'max:5000'],
            'details.currency' => ['nullable', Rule::in(ExchangeRates::COMMON)],
        ], attributes: ['details.title' => __('Title'), 'details.ends_on' => __('Until')])['details'];

        $trip = $this->findTrip();
        $newDestination = ($data['destination'] ?: null) !== $trip->destination;
        $trip->update([
            'title' => $data['title'], 'destination' => $data['destination'] ?: null,
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
            'budget' => $data['budget'] !== '' ? $data['budget'] : null, 'travelers' => $data['travelers'] ?: null,
            'notes' => $data['notes'] ?: null, 'currency' => in_array($data['currency'] ?? '', ['', 'EUR'], true) ? null : $data['currency'],
            'visibility' => $trip->created_by === Auth::id() && $this->details['private'] ? Item::VISIBILITY_PRIVATE : ($trip->created_by === Auth::id() ? Item::VISIBILITY_SHARED : $trip->visibility),
        ]);
        if ($newDestination) {
            $trip->forceFill(['map_area' => null, 'places_loaded_at' => null])->save();
            Cache::forget(LoadTripPlaces::lockKey($trip->id));
            LoadTripPlaces::start($trip);
        }

        $this->fillDetails();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function updatedCover(): void
    {
        $this->validate(['cover' => ['image', 'max:15360']], attributes: ['cover' => __('Cover photo')]);
        $trip = $this->findTrip();
        $old = $trip->cover_path;
        $trip->update(['cover_path' => TripCovers::store($this->cover, $trip->household_id)]);
        TripCovers::delete($old);
        $this->cover = null;
    }

    public function removeCover(): void
    {
        $trip = $this->findTrip();
        TripCovers::delete($trip->cover_path);
        $trip->update(['cover_path' => null]);
    }

    public function setColor(string $color): void
    {
        abort_unless(array_key_exists($color, Trip::colorSchemes()), 422);
        $this->findTrip()->update(['color' => $color]);
    }

    private function resetStop(?string $day = null, string $kind = 'sight'): void
    {
        $this->stop = ['kind' => $kind, 'title' => '', 'day' => (string) $day, 'time' => '', 'end_time' => '', 'location' => '', 'lat' => '', 'lng' => '', 'travel_mode' => '', 'cost' => '', 'notes' => ''];
        $this->editingStopId = null;
        $this->resetValidation();
    }

    /**
     * Opens the entry form for a day (Y-m-d) or, without one, for the ideas.
     */
    public function openStop(?string $day = null): void
    {
        $this->resetStop($day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : null);
        $this->stopSheet = true;
    }

    public function editStop(int $id): void
    {
        $stop = $this->findStop($id);
        $this->stop = [
            'kind' => $stop->kind, 'title' => $stop->title, 'day' => (string) $stop->day?->toDateString(),
            'time' => (string) $stop->time, 'end_time' => (string) $stop->end_time, 'location' => (string) $stop->location,
            'lat' => $stop->lat !== null ? (string) $stop->lat : '', 'lng' => $stop->lng !== null ? (string) $stop->lng : '',
            'travel_mode' => (string) $stop->travel_mode,
            'cost' => $stop->cost !== null ? number_format($stop->cost, 2, ',', '') : '', 'notes' => (string) $stop->notes,
        ];
        $this->editingStopId = $stop->id;
        $this->resetValidation();
        $this->stopSheet = true;
    }

    public function closeStop(): void
    {
        $this->stopSheet = false;
        $this->resetStop();
    }

    private function findStop(int $id): TripStop
    {
        return $this->findTrip()->stops()->find($id) ?? abort(404);
    }

    public function saveStop(): void
    {
        $this->stop['cost'] = TripPlanner::number((string) $this->stop['cost']);
        $data = $this->validate([
            'stop.kind' => ['required', Rule::in(TripStop::KINDS)],
            'stop.title' => ['required', 'string', 'max:150'],
            'stop.day' => ['nullable', 'date_format:Y-m-d'],
            'stop.time' => ['nullable', 'date_format:H:i'],
            'stop.end_time' => ['nullable', 'date_format:H:i'],
            'stop.location' => ['nullable', 'string', 'max:255'],
            'stop.lat' => ['nullable', 'numeric', 'between:-90,90'],
            'stop.lng' => ['nullable', 'numeric', 'between:-180,180'],
            'stop.travel_mode' => ['nullable', Rule::in(array_keys(TripRoutes::modes()))],
            'stop.cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'stop.notes' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['stop.title' => __('Title'), 'stop.cost' => __('Cost (€)'), 'stop.time' => __('Time')])['stop'];

        $trip = $this->findTrip();
        $values = [
            'kind' => $data['kind'], 'title' => $data['title'], 'day' => $data['day'] ?: null,
            'time' => $data['time'] ?: null, 'end_time' => $data['end_time'] ?: null, 'location' => $data['location'] ?: null,
            'lat' => $data['lat'] !== '' && $data['lat'] !== null ? (float) $data['lat'] : null,
            'lng' => $data['lng'] !== '' && $data['lng'] !== null ? (float) $data['lng'] : null,
            'travel_mode' => ($data['travel_mode'] ?? '') ?: null,
            'cost' => $data['cost'] !== '' ? $data['cost'] : null, 'notes' => $data['notes'] ?: null,
        ];
        $previous = $this->editingStopId ? $this->findStop($this->editingStopId) : null;

        // A new entry or a changed address gets its position on the map (unless it was picked on the map).
        if ($previous === null ? $values['lat'] === null : ($values['location'] && $previous->location !== $values['location'] && $previous->lat === $values['lat'])) {
            $position = $this->positionFor($trip, $values['title'], $values['location']);
            $values['lat'] = $position['lat'] ?? null;
            $values['lng'] = $position['lng'] ?? null;
        } elseif (! $values['location'] && $previous?->location) {
            $values['lat'] = $values['lng'] = null;
        }

        if ($this->editingStopId) {
            $stop = $this->findStop($this->editingStopId);
            $moved = $stop->day?->toDateString() !== $values['day'];
            $stop->update($values + ($moved ? ['position' => $this->nextPosition($trip, $values['day'])] : []));
        } else {
            $trip->stops()->create($values + ['position' => $this->nextPosition($trip, $values['day']), 'created_by' => Auth::id()]);
        }

        $this->closeStop();
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * Quick idea from the plan: just a title, planned later.
     */
    public function addIdea(): void
    {
        $title = trim($this->idea);

        if ($title === '') {
            return;
        }

        $trip = $this->findTrip();
        $title = mb_substr($title, 0, 150);
        $trip->stops()->create(['kind' => 'sight', 'title' => $title, 'position' => $this->nextPosition($trip, null), 'created_by' => Auth::id()] + ($this->positionFor($trip, $title, null) ?? []));
        $this->idea = '';
    }

    /**
     * Map position of an entry: its address, or without one its title at the trip destination.
     *
     * @return ?array{lat: float, lng: float}
     */
    private function positionFor(Trip $trip, string $title, ?string $location): ?array
    {
        if ($location) {
            return $this->limited(fn () => PlaceFinder::locate($location, $trip->destination));
        }

        if (! $trip->destination) {
            return null;
        }

        return $this->limited(fn () => PlaceFinder::locate($title.', '.$trip->destination));
    }

    private function nextPosition(Trip $trip, ?string $day): int
    {
        return (int) $trip->stops()->when($day, fn ($query) => $query->whereDate('day', $day), fn ($query) => $query->whereNull('day'))->max('position') + 1;
    }

    /**
     * Drag & drop in the plan: puts the entry on the day ("ideas" for none) at the given position.
     */
    public function moveStop(?int $id, string $day, ?int $position = 0): void
    {
        // A dragged hint row ("nothing planned yet") has no entry.
        if (! $id) {
            return;
        }

        $position = (int) $position;
        $trip = $this->findTrip();
        $stop = $this->findStop($id);
        $targetDay = $day === 'ideas' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? null : $day;
        $siblings = $trip->stops()->where('id', '!=', $stop->id)
            ->when($targetDay, fn ($query) => $query->whereDate('day', $targetDay), fn ($query) => $query->whereNull('day'))
            ->get()->values();
        $siblings->splice(max(0, min($position, $siblings->count())), 0, [$stop]);

        foreach ($siblings as $index => $sibling) {
            $sibling->forceFill(['position' => $index + 1] + ($sibling->is($stop) ? ['day' => $targetDay] : []))->save();
        }
    }

    /**
     * Sorts the places of a day by distance (the first stays the start); planned times follow the new order.
     */
    public function optimizeDay(string $day): void
    {
        $stops = $this->dayStops($day);

        foreach (TripDayPlanner::shortestOrder($stops) as $index => $id) {
            $stops->firstWhere('id', $id)?->forceFill(['position' => $index + 1])->save();
        }

        if ($stops->contains(fn (TripStop $stop) => $stop->time !== null)) {
            $this->scheduleDay($day, announce: false);
        }

        $this->dispatch('toast', message: __('The places are now sorted by distance.'));
    }

    /**
     * Sets the times of a day: stay at each place plus the way to the next one.
     */
    public function scheduleDay(string $day, bool $announce = true): void
    {
        $trip = $this->findTrip()->load('stops');
        $mode = $trip->travel_mode ?: 'foot';
        $plan = TripItinerary::build($trip);
        $routes = $this->limited(fn () => TripItinerary::dayRoutes($plan, $mode, fetch: true)) ?? ['days' => []];
        $stops = $this->dayStops($day);

        foreach (TripDayPlanner::schedule($stops, $routes['days'][$day]['legs'] ?? [], $mode) as $id => $times) {
            $stops->firstWhere('id', $id)?->update($times);
        }

        if ($announce) {
            $this->dispatch('toast', message: __('Times planned – change single times in the entry.'));
        }
    }

    /**
     * @return Collection<int, TripStop>
     */
    private function dayStops(string $day): Collection
    {
        abort_unless((bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $day), 422);

        return $this->findTrip()->stops()->whereDate('day', $day)->get()->values();
    }

    public function toggleStopDone(int $id): void
    {
        $stop = $this->findStop($id);
        $stop->update(['done' => ! $stop->done]);
    }

    public function filterPlan(?string $kind = null): void
    {
        $this->planKind = $kind !== null && array_key_exists($kind, TripStop::kinds()) ? $kind : null;
    }

    public function openTips(): void
    {
        $this->showTips = true;
        $trip = $this->findTrip();

        if ($trip->places_loaded_at === null && $trip->destination) {
            LoadTripPlaces::start($trip);
        }
    }

    public function deleteStop(int $id): void
    {
        $this->deleteWithUndo($this->findStop($id));
        $this->closeStop();
    }

    /**
     * Calls OpenStreetMap at most 40 times a minute per person; null when over the limit.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    private function limited(callable $callback): mixed
    {
        $key = 'places:'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, 60)) {
            return null;
        }

        RateLimiter::hit($key, 60);

        return $callback();
    }

    /**
     * Place search on the map (results in the visible area first).
     *
     * @param  list<float>  $bounds  south, west, north, east
     * @return list<array{name: string, address: string, lat: float, lng: float, kind: string}>
     */
    #[Renderless]
    public function searchPlaces(string $query, array $bounds = [], bool $online = true): array
    {
        $query = trim(mb_substr($query, 0, 100));
        $bounds = count($bounds) === 4 ? array_map('floatval', array_values($bounds)) : null;

        if (mb_strlen($query) < 2) {
            return [];
        }

        // First the places loaded for the trip area (instant), then OpenStreetMap search.
        $center = $bounds ? [($bounds[0] + $bounds[2]) / 2, ($bounds[1] + $bounds[3]) / 2] : null;
        $needle = mb_strtolower($query);
        $local = TripPlace::where('trip_id', $this->findTrip()->id)->where('name', 'like', '%'.addcslashes($query, '%_\\').'%')->limit(60)->get()
            ->sortBy(fn (TripPlace $place) => [str_starts_with(mb_strtolower($place->name), $needle) ? 0 : 1, $center ? abs($place->lat - $center[0]) + abs($place->lng - $center[1]) : 0])
            ->take(8)->map(fn (TripPlace $place) => $this->placeData($place))->values()->all();

        if (! $online) {
            return $local;
        }

        $found = $this->limited(fn () => PlaceFinder::search($query, $bounds)) ?? [];

        return array_values(array_merge($local, array_filter($found, fn (array $place) => ! collect($local)->contains(fn (array $known) => $known['name'] === $place['name'] && abs($known['lat'] - $place['lat']) < 0.001))));
    }

    /**
     * A loaded place for the map (with opening hours, website … when known).
     *
     * @return array{name: string, address: string, lat: float, lng: float, kind: string, info: array<string, string>}
     */
    /**
     * Marks a place of the trip area as visited (hidden from the lists) or not visited again.
     */
    public function toggleVisited(int $placeId): void
    {
        $trip = $this->findTrip();
        $place = $trip->places()->find($placeId) ?? abort(404);
        $visited = TripDiscover::toggleVisited($trip, $place->osm_id);
        $this->dispatch('toast', message: $visited ? __(':place marked as visited.', ['place' => $place->name]) : __(':place is open again.', ['place' => $place->name]));
    }

    /**
     * Puts a discovered place on the plan (as an idea or on a day).
     */
    public function planDiscovered(int $placeId, string $day = 'ideas'): void
    {
        $place = $this->findTrip()->places()->find($placeId) ?? abort(404);
        $this->addPlace($this->placeData($place), $day);
    }

    public function updatedDiscoverCategory(): void
    {
        $this->discoverLimit = 24;
    }

    /**
     * Places of the chosen category (not yet visited ones unless asked), the best described first.
     *
     * @return array{places: \Illuminate\Support\Collection<int, TripPlace>, more: bool, counts: array<string, int>, visitedCount: int}
     */
    private function discoverData(Trip $trip): array
    {
        $categories = TripDiscover::categories();
        $category = $categories[$this->discoverCategory] ?? $categories['restaurants'];
        $visited = $trip->visited_places ?? [];
        $byType = $trip->places()->when($visited !== [], fn ($query) => $query->whereNotIn('osm_id', $visited))
            ->selectRaw('category, COUNT(*) as total')->groupBy('category')->pluck('total', 'category');
        $search = mb_strtolower(trim($this->discoverSearch));

        $places = $trip->places()->whereIn('category', $category['types'])
            ->when(! $this->showVisited && $visited !== [], fn ($query) => $query->whereNotIn('osm_id', $visited))
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes($search, '%_\\').'%']))
            ->get()
            ->sortBy(fn (TripPlace $place) => [-TripDiscover::richness($place), mb_strtolower($place->name)])
            ->values();

        return [
            'places' => $places->take($this->discoverLimit),
            'more' => $places->count() > $this->discoverLimit,
            'counts' => collect($categories)->map(fn (array $entry) => (int) collect($entry['types'])->sum(fn (string $type) => $byType[$type] ?? 0))->all(),
            'visitedCount' => count($visited),
        ];
    }

    private function placeData(TripPlace $place): array
    {
        return ['name' => $place->name, 'address' => (string) $place->address, 'lat' => $place->lat, 'lng' => $place->lng, 'kind' => $place->kind, 'info' => $place->info ?? []];
    }

    /**
     * Uses the visible map area as the area of the trip and loads its places again.
     *
     * @param  list<float>  $bounds  south, west, north, east
     */
    public function setMapArea(array $bounds): void
    {
        abort_unless(count($bounds) === 4, 422);
        [$south, $west, $north, $east] = array_map('floatval', array_values($bounds));
        abort_unless($south < $north && $west < $east && abs($south) <= 90 && abs($north) <= 90 && abs($west) <= 180 && abs($east) <= 180, 422);

        $trip = $this->findTrip();
        $trip->forceFill(['map_area' => [$south, $west, $north, $east], 'places_loaded_at' => null])->save();
        Cache::forget(LoadTripPlaces::lockKey($trip->id));
        LoadTripPlaces::start($trip);
        $this->dispatch('toast', message: __('Trip area saved – its places are loading in the background.'));
    }

    /**
     * Loads the places of the trip area again (e.g. after a long time).
     */
    public function reloadPlaces(): void
    {
        $trip = $this->findTrip();
        $trip->forceFill(['places_loaded_at' => null])->save();
        Cache::forget(LoadTripPlaces::lockKey($trip->id));
        LoadTripPlaces::start($trip);
    }

    /**
     * What is at a point tapped on the map.
     *
     * @return ?array{name: string, address: string, lat: float, lng: float, kind: string}
     */
    #[Renderless]
    public function placeAt(float $lat, float $lng): ?array
    {
        abort_unless(abs($lat) <= 90 && abs($lng) <= 180, 422);

        return $this->limited(fn () => PlaceFinder::reverse($lat, $lng));
    }

    /**
     * Sights and restaurants in the visible map area.
     *
     * @param  list<float>  $bounds  south, west, north, east
     * @return list<array{name: string, address: string, lat: float, lng: float, kind: string}>
     */
    #[Renderless]
    public function placesNearby(array $bounds): array
    {
        abort_unless(count($bounds) === 4, 422);
        [$south, $west, $north, $east] = array_map('floatval', array_values($bounds));
        $trip = $this->findTrip();

        // Where the map shows the loaded trip area the places come from the database (instant, also zoomed out).
        $area = $trip->map_area;

        if ($trip->places_loaded_at && is_array($area) && count($area) === 4 && $south < $area[2] && $north > $area[0] && $west < $area[3] && $east > $area[1]) {
            return $trip->places()->whereBetween('lat', [$south, $north])->whereBetween('lng', [$west, $east])
                ->orderByRaw("CASE kind WHEN 'sight' THEN 0 WHEN 'activity' THEN 1 ELSE 2 END")->limit(150)->get()
                ->map(fn (TripPlace $place) => $this->placeData($place))->all();
        }

        return $this->limited(fn () => PlaceFinder::nearby([$south, $west, $north, $east])) ?? [];
    }

    /**
     * Calculates the routes of the days that have none yet (the page shows the times afterwards).
     */
    public function loadRoutes(): void
    {
        $trip = $this->findTrip()->load('stops');
        $this->limited(fn () => TripItinerary::dayRoutes(TripItinerary::build($trip), $trip->travel_mode ?: 'foot', fetch: true));
    }

    /**
     * The way to one entry: on foot → by bike → by car → … (the trip's mode is stored as "as set for the trip").
     */
    public function cycleTravelMode(int $id): void
    {
        $stop = $this->findStop($id);
        $tripMode = $this->findTrip()->travel_mode ?: 'foot';
        $modes = array_keys(TripRoutes::modes());
        $current = $stop->travel_mode ?: $tripMode;
        $next = $modes[(array_search($current, $modes, true) + 1) % count($modes)];
        $stop->update(['travel_mode' => $next === $tripMode ? null : $next]);
    }

    /**
     * On foot, by bike or by car: changes the routes and times of all days.
     */
    public function setTravelMode(string $mode): void
    {
        abort_unless(isset(TripRoutes::modes()[$mode]), 422);
        $this->findTrip()->update(['travel_mode' => $mode]);
    }

    /**
     * Adds a place chosen on the map to a day ("ideas" for none).
     *
     * @param  array{name?: mixed, address?: mixed, lat?: mixed, lng?: mixed, kind?: mixed}  $place
     */
    public function addPlace(array $place, string $day = 'ideas'): void
    {
        $data = validator(['place' => $place, 'day' => $day], [
            'place.name' => ['required', 'string', 'max:150'],
            'place.address' => ['nullable', 'string', 'max:255'],
            'place.lat' => ['required', 'numeric', 'between:-90,90'],
            'place.lng' => ['required', 'numeric', 'between:-180,180'],
            'place.kind' => ['nullable', Rule::in(TripStop::KINDS)],
            'day' => ['required', 'string'],
        ])->validate();

        $trip = $this->findTrip();
        $targetDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['day']) ? $data['day'] : null;
        $trip->stops()->create([
            'kind' => $data['place']['kind'] ?? 'sight', 'title' => $data['place']['name'], 'day' => $targetDay,
            'location' => ($data['place']['address'] ?? null) ?: null, 'lat' => (float) $data['place']['lat'], 'lng' => (float) $data['place']['lng'],
            'position' => $this->nextPosition($trip, $targetDay), 'created_by' => Auth::id(),
        ]);
        $this->dispatch('toast', message: __(':place added to the plan.', ['place' => $data['place']['name']]));
    }

    /**
     * Finds the map position of entries that only have an address (a few at a time).
     */
    public function locateMissing(): void
    {
        $trip = $this->findTrip();
        $found = 0;
        $missing = $this->withoutPosition($trip)->take(5)->values();

        foreach ($missing as $index => $stop) {
            if ($index > 0) {
                usleep(1_000_000); // OpenStreetMap allows one search per second.
            }

            $position = $this->positionFor($trip, $stop->title, $stop->location);

            if ($position) {
                $stop->update($position);
                $found++;
            } elseif (PlaceFinder::$failed) {
                $this->dispatch('toast', message: __('The place search (OpenStreetMap) cannot be reached right now. Please try again later.'));

                return;
            }
        }

        $notFound = $missing->count() - $found;
        $this->dispatch('toast', message: trans_choice(':count place found on the map.|:count places found on the map.', $found).($notFound > 0 ? ' '.trans_choice(':count not found – add an address or pick it on the map.|:count not found – add an address or pick them on the map.', $notFound) : ''));
    }

    /**
     * Adds the route line and the way to each pin (e.g. "🚶 12 min · 900 m") to the map groups.
     *
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, array{duration: float, distance: float, line: list<array{0: float, 1: float}>, legs: array<int, array{duration: float, distance: float}>}>  $routes
     * @return list<array<string, mixed>>
     */
    private function withRoutes(array $groups, array $routes, string $mode): array
    {
        $icon = fn (?string $way) => TripRoutes::modes()[$way ?? $mode]['icon'] ?? '🧭';

        foreach ($groups as &$group) {
            $route = $routes[$group['key']] ?? null;
            $group['line'] = $route['line'] ?? null;
            $group['total'] = $route ? $icon($route['mode'] ?? null).' '.TripRoutes::duration($route['duration']).' · '.TripRoutes::distance($route['distance']) : null;

            foreach ($group['pins'] as &$pin) {
                $leg = $route['legs'][$pin['id']] ?? null;
                $pin['leg'] = $leg ? $icon($leg['mode'] ?? null).' '.TripRoutes::duration($leg['duration']).' · '.TripRoutes::distance($leg['distance']) : null;
            }
        }

        return $groups;
    }

    /**
     * Where the map starts without pins; "not found" is remembered briefly so each click does not wait for OpenStreetMap.
     *
     * @return ?array{lat: float, lng: float}
     */
    /**
     * Forecast for the days of the trip within the next 16 days, at the destination or the first place.
     */
    public function loadWeather(): void
    {
        $trip = $this->findTrip()->load('stops');
        $this->weather = $trip->isPast() ? [] : $this->forecast($trip);
    }

    /**
     * @return array<string, array{icon: string, label: string, min: int, max: int, rain: int}>
     */
    private function forecast(Trip $trip): array
    {
        if ($trip->starts_on->gt(today()->addDays(15))) {
            return [];
        }

        $first = $trip->stops->first(fn (TripStop $stop) => $stop->hasPosition());
        $center = $trip->destination ? $this->mapCenter((string) $trip->destination) : null;
        $center ??= $first ? ['lat' => (float) $first->lat, 'lng' => (float) $first->lng] : null;

        return $center ? Weather::days((float) $center['lat'], (float) $center['lng'], $trip->starts_on, $trip->ends_on) : [];
    }

    private function mapCenter(string $destination): ?array
    {
        $key = 'places:center:'.md5($destination);
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached ?: null;
        }

        $center = PlaceFinder::locate($destination);
        Cache::put($key, $center ?? false, $center ? now()->addDays(30) : now()->addMinutes(10));

        return $center;
    }

    /**
     * Entries that could get a map position (with an address, or a title and a trip destination).
     *
     * @return Collection<int, TripStop>
     */
    private function withoutPosition(Trip $trip): Collection
    {
        return $trip->stops()->whereNull('lat')->get()->filter(fn (TripStop $stop) => $stop->location || $trip->destination);
    }

    /**
     * Opens a booking from the plan in the bookings tab.
     */
    public function showBooking(int $id): void
    {
        $this->tab = 'bookings';
        $this->editBooking($id);
    }

    public function deleteTrip(): void
    {
        $trip = $this->findTrip();
        // Group members from other households may edit, but not delete.
        abort_unless($trip->household_id === $this->householdId, 403);
        $trip->delete();
        $this->redirectRoute('trips.index', navigate: true);
    }

    public function editBooking(int $id): void
    {
        $booking = $this->findTrip()->bookings()->find($id) ?? abort(404);
        $this->booking = [
            'kind' => $booking->kind, 'title' => $booking->title, 'provider' => (string) $booking->provider,
            'starts_at' => (string) $booking->starts_at?->format('Y-m-d\TH:i'), 'ends_at' => (string) $booking->ends_at?->format('Y-m-d\TH:i'),
            'reference' => (string) $booking->reference,
            'cost' => $booking->currency && $booking->foreign_amount !== null ? number_format((float) $booking->foreign_amount, 2, ',', '') : ($booking->cost !== null ? number_format($booking->cost, 2, ',', '') : ''),
            'currency' => $booking->currency ?: 'EUR', 'paid' => $booking->paid, 'notes' => (string) $booking->notes,
        ];
        $this->editingBookingId = $booking->id;
    }

    public function cancelBooking(): void
    {
        $this->resetBooking();
    }

    public function saveBooking(): void
    {
        $this->booking['cost'] = TripPlanner::number((string) $this->booking['cost']);
        $data = $this->validate([
            'booking.kind' => ['required', Rule::in(TripBooking::KINDS)],
            'booking.title' => ['required', 'string', 'max:150'],
            'booking.provider' => ['nullable', 'string', 'max:150'],
            'booking.starts_at' => ['nullable', 'date'],
            'booking.ends_at' => ['nullable', 'date', 'after_or_equal:booking.starts_at'],
            'booking.reference' => ['nullable', 'string', 'max:255'],
            'booking.cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'booking.currency' => ['required', Rule::in(ExchangeRates::COMMON)],
            'booking.paid' => ['boolean'],
            'booking.notes' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['booking.title' => __('Title'), 'booking.cost' => __('Cost')])['booking'];

        $price = $this->price($data['cost'] !== '' ? (float) $data['cost'] : null, $data['currency']);

        if ($price === null) {
            $this->addError('booking.cost', __('No exchange rate for :currency right now – please enter the amount in euros.', ['currency' => $data['currency']]));

            return;
        }

        $values = [
            'kind' => $data['kind'], 'title' => $data['title'], 'provider' => $data['provider'] ?: null,
            'starts_at' => $data['starts_at'] ?: null, 'ends_at' => $data['ends_at'] ?: null, 'reference' => $data['reference'] ?: null,
            'paid' => (bool) $data['paid'], 'notes' => $data['notes'] ?: null, ...$price,
        ];
        $trip = $this->findTrip();

        if ($this->editingBookingId) {
            ($trip->bookings()->find($this->editingBookingId) ?? abort(404))->update($values);
        } else {
            $trip->bookings()->create($values);
        }

        $this->resetBooking($data['kind']);
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * Cost in euros plus the original amount and rate for other currencies; null if the rate is unknown.
     *
     * @return ?array{cost: ?float, currency: ?string, foreign_amount: ?float, exchange_rate: ?float}
     */
    private function price(?float $amount, string $currency): ?array
    {
        if ($amount === null || $currency === 'EUR') {
            return ['cost' => $amount, 'currency' => null, 'foreign_amount' => null, 'exchange_rate' => null];
        }

        $rate = ExchangeRates::rate($currency);

        return $rate ? ['cost' => round($amount / $rate, 2), 'currency' => $currency, 'foreign_amount' => $amount, 'exchange_rate' => $rate] : null;
    }

    /**
     * Reads a saved booking confirmation (.eml) or pasted mail text into draft bookings.
     */
    public function readBookingMail(): void
    {
        $this->validate([
            'bookingMail' => ['nullable', 'file', 'max:5120'],
            'bookingMailText' => ['nullable', 'string', 'max:100000'],
        ]);

        $raw = $this->bookingMail ? (string) file_get_contents($this->bookingMail->getRealPath()) : $this->bookingMailText;
        $this->bookingMail = null;
        $this->bookingMailText = '';
        $this->mailDrafts = array_map(fn (array $draft) => [...$draft, 'currency' => in_array($draft['currency'], ExchangeRates::COMMON, true) ? $draft['currency'] : 'EUR'], BookingMail::read($raw));

        if ($this->mailDrafts === []) {
            $this->dispatch('toast', message: __('No booking found in this mail.'));
        }
    }

    /**
     * Takes over a booking that arrived at the household's mail address for this trip.
     */
    public function takeInboundDraft(int $mailId, int $index): void
    {
        $mail = InboundMail::where('trip_id', $this->findTrip()->id)->findOrFail($mailId);
        $drafts = $mail->drafts ?? [];
        $draft = $drafts[$index] ?? abort(404);
        $this->mailDrafts = [$draft];
        $this->takeMailDraft(0);

        if ($this->getErrorBag()->isEmpty()) {
            $this->dropInboundDraft($mailId, $index);
        }
    }

    public function dropInboundDraft(int $mailId, int $index): void
    {
        $mail = InboundMail::where('trip_id', $this->findTrip()->id)->findOrFail($mailId);
        $drafts = $mail->drafts ?? [];
        unset($drafts[$index]);
        $mail->update(['drafts' => array_values($drafts) ?: null]);
    }

    public function takeMailDraft(int $index): void
    {
        $draft = $this->mailDrafts[$index] ?? abort(404);
        $this->booking = [
            'kind' => in_array($draft['kind'], TripBooking::KINDS, true) ? $draft['kind'] : 'other', 'title' => $draft['title'], 'provider' => $draft['provider'],
            'starts_at' => $draft['starts_at'], 'ends_at' => $draft['ends_at'], 'reference' => $draft['reference'], 'cost' => $draft['amount'],
            'currency' => $draft['currency'], 'paid' => false, 'notes' => '',
        ];
        $this->editingBookingId = null;
        $this->saveBooking();

        if ($this->getErrorBag()->isEmpty()) {
            unset($this->mailDrafts[$index]);
            $this->mailDrafts = array_values($this->mailDrafts);
        }
    }

    public function togglePaid(int $id): void
    {
        $booking = $this->findTrip()->bookings()->find($id) ?? abort(404);
        $booking->update(['paid' => ! $booking->paid]);
    }

    public function deleteBooking(int $id): void
    {
        $this->deleteWithUndo($this->findTrip()->bookings()->find($id) ?? abort(404));
        $this->resetBooking();
    }

    public function addItem(): void
    {
        $data = $this->validate([
            'item.label' => ['required', 'string', 'max:150'],
            'item.category' => ['required', Rule::in(array_keys(TripPlanner::categories()))],
            'item.person' => ['nullable', 'string', 'max:60'],
            'item.quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ], attributes: ['item.label' => __('Item')])['item'];

        $trip = $this->findTrip();
        $trip->packingItems()->create(['owner_id' => $this->packingOwner(), 'label' => $data['label'], 'category' => $data['category'], 'quantity' => (int) $data['quantity'], 'person' => $data['person'] ?: null, 'position' => (int) $trip->packingItems()->max('position') + 1]);
        $this->item['label'] = '';
        $this->item['quantity'] = 1;
    }

    /**
     * Owner of new items: the member on their personal list, nobody on the shared one.
     */
    private function packingOwner(): ?int
    {
        return $this->packingList === 'mine' ? $this->currentUser()->id : null;
    }

    private function findPackingItem(int $id): TripPackingItem
    {
        return $this->findTrip()->packingItems()->visibleTo($this->currentUser())->find($id) ?? abort(404);
    }

    /**
     * Built-in templates ("beach") or own ones ("own-12") onto the shown list.
     */
    public function applyTemplate(): void
    {
        $trip = $this->findTrip();
        $person = mb_substr($this->templatePerson, 0, 60);

        if (str_starts_with($this->template, 'own-')) {
            $template = ChecklistTemplate::query()->visibleTo($this->currentUser(), (int) $this->householdId)->find((int) substr($this->template, 4)) ?? abort(404);
            $added = TripPlanner::addItems($trip, $template->packingPlan(), $person, $this->packingOwner());
        } else {
            abort_unless(array_key_exists($this->template, TripPlanner::templates()), 422);
            $added = TripPlanner::applyTemplate($trip, $this->template, $person, $this->packingOwner());
        }

        $this->dispatch('toast', message: trans_choice(':count item added.|:count items added.', $added));
    }

    /**
     * Saves the shown list as an own template – usable for trips, tasks and checklist pages.
     */
    public function saveTemplate(): void
    {
        $this->validate(['templateName' => ['required', 'string', 'max:255']], attributes: ['templateName' => __('Name')]);
        TripPlanner::saveAsTemplate($this->findTrip(), $this->currentUser(), $this->templateName, $this->templatePrivate, $this->packingList === 'mine');
        $this->reset('templateName', 'templatePrivate');
        $this->dispatch('toast', message: __('Template saved – also available for tasks and pages.'));
    }

    public function togglePacked(int $id): void
    {
        $item = $this->findPackingItem($id);
        $item->setPackedCount($item->packed ? 0 : max(1, $item->quantity));
    }

    /**
     * One more / one fewer of a multi-quantity item (e.g. the third of five T-shirts).
     */
    public function adjustPacked(int $id, int $delta): void
    {
        $item = $this->findPackingItem($id);
        $item->setPackedCount($item->packed_count + $delta);
    }

    public function deleteItem(int $id): void
    {
        $this->findPackingItem($id)->delete();
    }

    public function unpackAll(): void
    {
        $this->findTrip()->packingItems()->when($this->packingOwner(), fn ($query, $owner) => $query->where('owner_id', $owner), fn ($query) => $query->whereNull('owner_id'))->update(['packed' => false, 'packed_count' => 0]);
    }

    private function findFeedback(int $id): TripFeedback
    {
        return $this->findTrip()->feedback()->find($id) ?? abort(404);
    }

    public function postComment(): void
    {
        $this->validate(['feedbackText' => ['required', 'string', 'max:2000']], attributes: ['feedbackText' => __('Comment')]);
        $user = $this->currentUser();
        TripFeedbackBox::comment($this->findTrip(), ['name' => $user->name, 'user' => $user], $this->feedbackText, $this->feedbackStop !== '' ? (int) $this->feedbackStop : null);
        $this->reset('feedbackText', 'feedbackStop');
    }

    /**
     * Takes a suggestion into the plan on the chosen day (or as an idea).
     */
    public function approveSuggestion(int $id): void
    {
        $suggestion = $this->findFeedback($id);
        $day = $this->suggestionDays[$id] ?? ($suggestion->day?->toDateString() ?? '');
        TripFeedbackBox::approve($suggestion, $day, $this->currentUser());
        $this->dispatch('toast', message: __('Added to the plan.'));
    }

    public function declineSuggestion(int $id): void
    {
        TripFeedbackBox::decline($this->findFeedback($id));
    }

    public function deleteFeedback(int $id): void
    {
        $this->deleteWithUndo($this->findFeedback($id));
    }

    public function with(): array
    {
        $trip = $this->findTrip()->load(['bookings', 'packingItems', 'stops', 'participants', 'feedback.stop']);
        $itinerary = TripItinerary::build($trip);

        // The places of the trip area are loaded once in the background when the map is first used.
        if (in_array($this->tab, ['map', 'discover'], true) && $trip->places_loaded_at === null && ($trip->destination || $trip->stops->contains(fn (TripStop $stop) => $stop->hasPosition()))) {
            LoadTripPlaces::start($trip);
        }
        $routes = in_array($this->tab, ['plan', 'map'], true) ? TripItinerary::dayRoutes($itinerary, $trip->travel_mode ?: 'foot') : ['days' => [], 'failed' => [], 'pending' => []];

        return [
            'trip' => $trip,
            'itinerary' => $itinerary,
            'routes' => $routes,
            'travelModes' => TripRoutes::modes(),
            'mapGroups' => $this->tab === 'map' ? $this->withRoutes(TripItinerary::mapGroups($itinerary), $routes['days'], $trip->travel_mode ?: 'foot') : [],
            'mapCenter' => $this->tab === 'map' && $trip->destination ? $this->mapCenter((string) $trip->destination) : null,
            'placesCount' => in_array($this->tab, ['map', 'discover'], true) ? $trip->places()->count() : 0,
            'discover' => $this->tab === 'discover' ? $this->discoverData($trip) : null,
            'placesLoading' => in_array($this->tab, ['map', 'discover'], true) && Cache::has(LoadTripPlaces::lockKey($trip->id)),
            'missingPositions' => $trip->stops->filter(fn (TripStop $stop) => ($stop->location || $trip->destination) && ! $stop->hasPosition())->count(),
            'stopKinds' => TripStop::kinds(),
            'pendingSuggestions' => $trip->feedback->filter->isPending()->values(),
            'comments' => $trip->feedback->where('type', TripFeedback::COMMENT)->take(30)->values(),
            'colors' => Trip::colorSchemes(),
            'overview' => TripPlanner::overview($trip, $this->currentUser()),
            'kinds' => TripBooking::kinds(),
            'categories' => TripPlanner::categories(),
            'templates' => TripPlanner::templates(),
            'ownTemplates' => $this->tab === 'packing' ? ChecklistTemplate::query()->visibleTo($this->currentUser(), (int) $this->householdId)->orderBy('name')->get() : collect(),
            'packingItems' => $trip->packingItems->filter(fn (TripPackingItem $item) => $this->packingList === 'mine' ? $item->owner_id === $this->currentUser()->id : $item->owner_id === null)->values(),
            'myPackingCount' => $trip->packingItems->where('owner_id', $this->currentUser()->id)->count(),
            'people' => $trip->packingItems->whereNull('owner_id')->pluck('person')->filter()->unique()->values(),
            'expenseGroups' => ExpenseGroup::query()->visibleTo($this->currentUser(), (int) $this->householdId)->where('trip_id', $trip->id)->get(),
            'currencies' => ExchangeRates::COMMON,
            'inboundDrafts' => $this->tab === 'bookings' ? MailIntake::pendingFor($trip) : collect(),
            'tripRate' => $trip->currency && $this->tab === 'overview' ? ExchangeRates::rate($trip->currency) : null,
            'tips' => $this->showTips && $this->tab === 'overview' ? [
                'summary' => $trip->destination ? TripDiscover::destinationSummary((string) $trip->destination, app()->getLocale()) : null,
                'sights' => TripDiscover::highlights($trip, ['sights', 'museums', 'nature', 'activities']),
                'food' => TripDiscover::highlights($trip, ['restaurants', 'cafes', 'bars']),
                'loading' => Cache::has(LoadTripPlaces::lockKey($trip->id)),
            ] : null,
            'places' => Place::query()->visibleTo($this->currentUser(), (int) $this->householdId)->where('trip_id', $trip->id)->orderBy('visited')->orderBy('name')->get(),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $euro = fn (float $value) => number_format($value, 2, ',', '.').' €';
    $travelMode = $trip->travel_mode ?: 'foot';
    $legs = collect($routes['days'])->reduce(fn (array $carry, array $route) => $carry + $route['legs'], []);
    $legText = fn (array $way) => ($travelModes[$way['mode'] ?? $travelMode]['icon'] ?? '🧭').' '.TripRoutes::duration($way['duration']).' · '.TripRoutes::distance($way['distance']);
    $levels = ['critical' => 'bg-red-50 text-red-800 ring-red-200 dark:bg-red-900/30 dark:text-red-200 dark:ring-red-800', 'warning' => 'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-900/30 dark:text-amber-200 dark:ring-amber-800', 'hint' => 'bg-gray-50 text-gray-700 ring-gray-200 dark:bg-gray-900/40 dark:text-gray-300 dark:ring-gray-700'];
    $scheme = $trip->colorScheme();
    $travellers = $trip->travellerNames();
    $dayLabel = fn (\Illuminate\Support\Carbon $date, int $number) => __('Day :number', ['number' => $number]).' · '.$date->translatedFormat('D, j. M');
@endphp

<div>
    <x-slot name="header">
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('trips.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">← {{ __('Trips') }}</a>
            <h2 class="flex w-full flex-wrap items-center gap-2 font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ $trip->title }} <x-audience-badge :model="$trip" /></h2>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8" @unless ($trip->isPast() || $trip->starts_on->gt(today()->addDays(15))) wire:init="loadWeather" @endunless>
            {{-- Cover: photo or colour, countdown, dates and travellers (like Lambus) --}}
            <section class="relative isolate overflow-hidden rounded-3xl shadow-xs" style="background-image: linear-gradient(135deg, {{ $scheme['from'] }}, {{ $scheme['to'] }})">
                @if ($trip->coverUrl())
                    <img src="{{ $trip->coverUrl() }}" alt="" class="absolute inset-0 -z-10 h-full w-full object-cover">
                @endif
                <div class="absolute inset-0 -z-10 bg-gradient-to-t from-black/70 via-black/20 to-black/10"></div>
                <div class="flex min-h-52 flex-col justify-between gap-6 p-5 text-white sm:min-h-64 sm:p-6">
                    <div class="flex items-start justify-between gap-3">
                        <span class="rounded-full bg-white/20 px-3 py-1 text-sm font-medium backdrop-blur-sm">
                            @if ($trip->isPast())
                                {{ __('Travelled') }}
                            @elseif ($trip->isOngoing())
                                {{ __('On the road') }} · {{ __('Day :number', ['number' => (int) $trip->starts_on->diffInDays(today()) + 1]) }}
                            @else
                                {{ trans_choice('in :count day|in :count days', $overview['days_until']) }}
                            @endif
                        </span>
                        <div class="flex items-center gap-1" x-data="{ open: false }">
                            <label class="cursor-pointer rounded-full bg-white/20 p-2 backdrop-blur-sm hover:bg-white/30" title="{{ __('Change cover photo') }}">
                                <span class="sr-only">{{ __('Change cover photo') }}</span>
                                <span aria-hidden="true" wire:loading.remove wire:target="cover">📷</span>
                                <span aria-hidden="true" wire:loading wire:target="cover">⏳</span>
                                <input type="file" accept="image/*" class="sr-only" x-on:change="const file = $event.target.files[0]; if (file) { $wire.upload('cover', await window.e11ShrinkImage(file), () => {}, () => $dispatch('toast', { message: @js(__('The cover photo could not be uploaded. Please try a smaller photo.')) })); } $event.target.value = ''">
                            </label>
                            <button type="button" x-on:click="open = ! open" class="rounded-full bg-white/20 p-2 backdrop-blur-sm hover:bg-white/30" title="{{ __('Colour') }}" aria-label="{{ __('Colour') }}">🎨</button>
                            <div x-show="open" x-cloak x-on:click.outside="open = false" class="absolute end-5 top-16 z-10 flex gap-2 rounded-2xl bg-white p-2 shadow-lg dark:bg-gray-800">
                                @foreach ($colors as $key => $color)
                                    <button type="button" wire:click="setColor('{{ $key }}')" x-on:click="open = false" class="h-8 w-8 rounded-full ring-2 ring-offset-2 {{ $trip->color === $key ? 'ring-gray-900 dark:ring-white' : 'ring-transparent' }}" style="background-image: linear-gradient(135deg, {{ $color['from'] }}, {{ $color['to'] }})" aria-label="{{ $key }}"></button>
                                @endforeach
                                @if ($trip->cover_path)
                                    <button type="button" wire:click="removeCover" x-on:click="open = false" class="rounded-full px-2 text-xs text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Remove photo') }}</button>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div class="min-w-0">
                            @if ($trip->destination)
                                <p class="text-sm font-medium uppercase tracking-wide text-white/80">📍 {{ $trip->destination }}</p>
                            @endif
                            <p class="text-3xl font-bold leading-tight drop-shadow-sm sm:text-4xl">{{ $trip->title }}</p>
                            <p class="mt-1 text-sm text-white/90">{{ $trip->starts_on->translatedFormat('j. M') }} – {{ $trip->ends_on->translatedFormat('j. M Y') }} · {{ trans_choice(':count night|:count nights', $overview['nights']) }}</p>
                        </div>
                        @if ($travellers !== [])
                            <div class="flex -space-x-2" title="{{ implode(', ', $travellers) }}">
                                @foreach (array_slice($travellers, 0, 4) as $name)
                                    <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white/90 text-sm font-semibold text-gray-800 ring-2 ring-white/60">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
                                @endforeach
                                @if (count($travellers) > 4)
                                    <span class="flex h-9 w-9 items-center justify-center rounded-full bg-black/40 text-xs font-semibold text-white ring-2 ring-white/60">+{{ count($travellers) - 4 }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
                <x-input-error :messages="$errors->get('cover')" class="px-5 pb-3 text-white" />
            </section>

            <x-section-nav area="trips" sticky :label="__('Trip')" :active="$tab" :groups="[
                __('Plan') => ['overview' => ['🧭', __('Overview')], 'plan' => ['🗓️', __('Itinerary')], 'map' => ['🗺️', __('Map')], 'discover' => ['🔎', __('Discover')]],
                __('Organise') => ['bookings' => ['🎫', __('Bookings')], 'costs' => ['💶', __('Costs')], 'packing' => ['🧳', __('Packing list')], 'group' => ['👥', __('Group'), route('trips.group', $trip)]],
            ]" />

            @if ($tab === 'overview')
                @if ($itinerary['next'])
                    @php($next = $itinerary['next'])
                    <button type="button" wire:click="$set('tab', 'plan')" class="flex w-full items-center gap-4 rounded-2xl bg-white p-4 text-left shadow-xs transition hover:ring-1 hover:ring-indigo-200 dark:bg-gray-800 dark:hover:ring-indigo-800">
                        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-indigo-50 text-2xl dark:bg-indigo-900/40" aria-hidden="true">{{ $next['icon'] }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-xs font-semibold uppercase tracking-wide text-indigo-600 dark:text-indigo-400">{{ __('Up next') }}</span>
                            <span class="block truncate font-semibold text-gray-900 dark:text-gray-100">{{ $next['title'] }}</span>
                            <span class="block text-sm text-gray-500 dark:text-gray-400">{{ $next['when']->isToday() ? __('Today') : ($next['when']->isTomorrow() ? __('Tomorrow') : $next['when']->translatedFormat('D, j. M')) }}@if ($next['when']->format('H:i') !== '23:59') · {{ $next['when']->format('H:i') }}@endif @if ($next['day']) · {{ __('Day :number', ['number' => $next['day']]) }}@endif</span>
                        </span>
                        <span class="text-gray-300" aria-hidden="true">›</span>
                    </button>
                @endif

                <section class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <button type="button" wire:click="$set('tab', 'plan')" class="rounded-2xl bg-white p-4 text-left shadow-xs transition hover:ring-1 hover:ring-indigo-200 dark:bg-gray-800 dark:hover:ring-indigo-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">🗓️ {{ __('Itinerary') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $itinerary['planned_days'] }} / {{ count($itinerary['days']) }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('days planned') }}@if ($itinerary['ideas']->isNotEmpty()) · {{ trans_choice(':count idea|:count ideas', $itinerary['ideas']->count()) }}@endif</p>
                    </button>
                    <button type="button" wire:click="$set('tab', 'costs')" class="rounded-2xl bg-white p-4 text-left shadow-xs transition hover:ring-1 hover:ring-indigo-200 dark:bg-gray-800 dark:hover:ring-indigo-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">💶 {{ __('Costs') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['costs']) }}</p>
                        @if ($overview['budget_percent'] !== null)
                            <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ (int) $overview['budget_percent'] }}" aria-valuemin="0" aria-valuemax="100"><div @class(['h-full rounded-full', 'bg-emerald-500' => $overview['budget_percent'] < 90, 'bg-amber-500' => $overview['budget_percent'] >= 90 && $overview['budget_percent'] <= 100, 'bg-red-500' => $overview['budget_percent'] > 100]) style="width: {{ min(100, $overview['budget_percent']) }}%"></div></div>
                        @endif
                    </button>
                    <button type="button" wire:click="$set('tab', 'bookings')" class="rounded-2xl bg-white p-4 text-left shadow-xs transition hover:ring-1 hover:ring-indigo-200 dark:bg-gray-800 dark:hover:ring-indigo-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">🎫 {{ __('Bookings') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $trip->bookings->count() }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">@if ($overview['open'] > 0){{ __(':amount still to pay', ['amount' => $euro($overview['open'])]) }}@else{{ __('Tickets & documents') }}@endif</p>
                    </button>
                    <button type="button" wire:click="$set('tab', 'packing')" class="rounded-2xl bg-white p-4 text-left shadow-xs transition hover:ring-1 hover:ring-indigo-200 dark:bg-gray-800 dark:hover:ring-indigo-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">🧳 {{ __('Packing list') }}</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $overview['packed'] }} / {{ $overview['packing_total'] }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('packed') }}</p>
                    </button>
                </section>

                @if ($overview['warnings'] !== [])
                    <section class="space-y-2">
                        @foreach ($overview['warnings'] as $warning)
                            <div class="flex flex-wrap items-center gap-2 rounded-xl p-3 text-sm ring-1 {{ $levels[$warning['level']] }}" @if ($warning['level'] !== 'hint') role="alert" @endif>
                                <span aria-hidden="true">{{ ['critical' => '⛔', 'warning' => '⚠️', 'hint' => '💡'][$warning['level']] }}</span>
                                <span class="min-w-0 flex-1">{{ $warning['text'] }}</span>
                                @if ($warning['url'])<a href="{{ $warning['url'] }}" wire:navigate class="text-xs font-medium underline">{{ __('Check now') }}</a>@endif
                            </div>
                        @endforeach
                    </section>
                @endif

                @if ($weather !== [])
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" aria-labelledby="trip-weather">
                        <h3 id="trip-weather" class="text-sm font-semibold text-gray-900 dark:text-gray-100">🌤️ {{ __('Weather forecast') }}@if ($trip->destination) · {{ $trip->destination }}@endif</h3>
                        <div class="mt-2 flex gap-2 overflow-x-auto pb-1">
                            @foreach ($weather as $date => $dayWeather)
                                <div class="w-16 shrink-0 rounded-xl bg-gray-50 p-2 text-center dark:bg-gray-900/40" title="{{ \App\Support\Weather::summary($dayWeather) }}">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('D j.') }}</p>
                                    <p class="text-xl" aria-hidden="true">{{ $dayWeather['icon'] }}</p>
                                    <p class="text-xs tabular-nums text-gray-900 dark:text-gray-100"><span class="font-semibold">{{ $dayWeather['max'] }}°</span> <span class="text-gray-500">{{ $dayWeather['min'] }}°</span></p>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                @if ($trip->destination)
                    <details class="group rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" @if ($showTips) open @endif x-data x-on:toggle="$el.open && ! $wire.showTips && $wire.openTips()">
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-2">
                            <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">💡 {{ __('Tips for :destination', ['destination' => $trip->destination]) }}</span>
                            <span class="text-gray-500 dark:text-gray-400 transition group-open:rotate-90" aria-hidden="true">›</span>
                        </summary>
                        @if ($tips === null)
                            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">⏳ {{ __('Loading tips …') }}</p>
                        @else
                            @if ($tips['summary'])
                                <div class="mt-3 flex gap-3">
                                    @if ($tips['summary']['image'])
                                        <img src="{{ $tips['summary']['image'] }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="h-20 w-20 shrink-0 rounded-xl object-cover" x-on:error="$el.remove()">
                                    @endif
                                    <div class="min-w-0 text-sm text-gray-700 dark:text-gray-300">
                                        <p class="line-clamp-5">{{ $tips['summary']['extract'] }}</p>
                                        <a href="{{ $tips['summary']['url'] }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('More on Wikipedia') }} ↗</a>
                                    </div>
                                </div>
                            @endif
                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                @foreach (['sights' => '🏛️ '.__('Worth seeing'), 'food' => '🍽️ '.__('Restaurants & cafés')] as $tipKey => $tipLabel)
                                    <div>
                                        <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $tipLabel }}</h4>
                                        @if ($tips[$tipKey]->isEmpty())
                                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $tips['loading'] ? __('The places of the trip area are loading …') : __('No places known yet – set the trip area on the map.') }}</p>
                                        @else
                                            <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                                                @foreach ($tips[$tipKey] as $tipPlace)
                                                    <li wire:key="tip-{{ $tipPlace->id }}" class="flex items-center gap-2 py-1.5 text-sm">
                                                        <span class="min-w-0 flex-1">
                                                            <span class="block truncate text-gray-900 dark:text-gray-100">{{ $tipPlace->name }}</span>
                                                            @if (($tipPlace->info['cuisine'] ?? null) || ($tipPlace->info['opening_hours'] ?? null))
                                                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ collect([($tipPlace->info['cuisine'] ?? null) ? ucfirst($tipPlace->info['cuisine']) : null, $tipPlace->info['opening_hours'] ?? null])->filter()->implode(' · ') }}</span>
                                                            @endif
                                                        </span>
                                                        <button type="button" wire:click="planDiscovered({{ $tipPlace->id }})" class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700" aria-label="{{ __('Add :title to the plan', ['title' => $tipPlace->name]) }}">＋ {{ __('Idea') }}</button>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" wire:click="$set('tab', 'discover')" class="mt-3 text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Discover all places') }} ›</button>
                        @endif
                    </details>
                @endif

                @if ($trip->currency)
                    <section class="flex flex-wrap items-center gap-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <span class="text-2xl" aria-hidden="true">💱</span>
                        @if ($tripRate)
                            <p class="text-sm text-gray-700 dark:text-gray-300">1 € = {{ number_format($tripRate, $tripRate >= 100 ? 0 : 2, ',', '.') }} {{ $trip->currency }}</p>
                            <label class="ms-auto flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="text" inputmode="decimal" wire:model.live.debounce.300ms="convertAmount" class="w-24 rounded-md border-gray-300 py-1 text-right text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Amount in :currency', ['currency' => $trip->currency]) }}"> {{ $trip->currency }}
                                <span class="tabular-nums font-medium">= {{ $euro(round(max(0, (float) str_replace(',', '.', \App\Support\Life\TripPlanner::number($convertAmount) ?: '0')) / $tripRate, 2)) }}</span>
                            </label>
                            <p class="w-full text-xs text-gray-500 dark:text-gray-400">{{ __('Reference rate of the European Central Bank.') }}</p>
                        @else
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('The exchange rate is not available right now.') }}</p>
                        @endif
                    </section>
                @endif

                <section class="flex flex-wrap items-center gap-2 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                    <span class="me-auto text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Take the trip with you') }}</span>
                    <a href="{{ route('trips.itinerary', $trip) }}" class="rounded-lg px-3 py-1.5 text-sm text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700" title="{{ __('Opens the travel plan as a page that also works without internet once it has been opened.') }}">📴 {{ __('Offline plan') }}</a>
                    <a href="{{ route('trips.itinerary', ['trip' => $trip, 'format' => 'pdf']) }}" class="rounded-lg px-3 py-1.5 text-sm text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700">📄 PDF</a>
                    <a href="{{ route('trips.calendar', $trip) }}" class="rounded-lg px-3 py-1.5 text-sm text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700" title="{{ __('Bookings and the itinerary as a calendar file (ICS)') }}">📅 {{ __('Calendar') }}</a>
                </section>

                @if ($trip->notes)
                    <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">📝 {{ __('Notes') }}</h3>
                        <p class="mt-2 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $trip->notes }}</p>
                    </section>
                @endif

                <livewire:sharing.panel type="trip" :id="$trip->id" :wire:key="'share-trip-'.$trip->id" />
                <section class="flex flex-wrap items-center gap-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                    <span class="text-2xl" aria-hidden="true">🧾</span>
                    <p class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Share costs on the trip: who paid what and who owes whom.') }}</p>
                    @forelse ($expenseGroups as $expenseGroup)
                        <a href="{{ route('splits.show', $expenseGroup) }}" wire:navigate class="rounded-lg bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">{{ $expenseGroup->icon }} {{ $expenseGroup->title }}</a>
                    @empty
                        <a href="{{ route('splits.index', ['trip' => $trip->id]) }}" wire:navigate class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-500">+ {{ __('Split costs') }}</a>
                    @endforelse
                </section>
                @if ($places->isNotEmpty())
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" aria-labelledby="trip-places">
                        <div class="flex items-center justify-between gap-3">
                            <h3 id="trip-places" class="font-semibold text-gray-900 dark:text-gray-100">📍 {{ __('Places for this trip') }}</h3>
                            <a href="{{ route('places.index') }}" wire:navigate class="text-sm text-indigo-600 underline dark:text-indigo-400">{{ __('All places') }}</a>
                        </div>
                        <ul class="mt-2 grid gap-1 sm:grid-cols-2">
                            @foreach ($places as $place)
                                <li wire:key="trip-place-{{ $place->id }}" class="flex items-center gap-2 text-sm">
                                    <span aria-hidden="true">{{ \App\Models\Place::categories()[$place->category]['icon'] ?? '📍' }}</span>
                                    <a href="{{ $place->mapsUrl() }}" target="_blank" rel="noopener noreferrer" @class(['min-w-0 flex-1 truncate hover:underline', 'text-gray-900 dark:text-gray-100' => ! $place->visited, 'text-gray-500 dark:text-gray-400' => $place->visited])>{{ $place->name }}</a>
                                    @if ($place->visited)
                                        <span class="text-xs text-emerald-600 dark:text-emerald-400">✓</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                <details class="group rounded-2xl bg-white shadow-xs dark:bg-gray-800">
                    <summary class="flex cursor-pointer list-none items-center justify-between p-5 font-semibold text-gray-900 dark:text-gray-100">✏️ {{ __('Edit trip') }} <span class="text-gray-500 dark:text-gray-400 transition group-open:rotate-90" aria-hidden="true">›</span></summary>
                    <div class="px-0 pb-0">
                <form wire:submit="saveDetails" class="grid gap-3 rounded-2xl bg-white p-5 shadow-xs sm:grid-cols-6 dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 sm:col-span-6 dark:text-gray-100">✏️ {{ __('Details') }}</h3>
                    <label class="text-sm text-gray-700 sm:col-span-3 dark:text-gray-300">{{ __('Title') }}<input type="text" wire:model="details.title" class="{{ $input }}"><x-input-error :messages="$errors->get('details.title')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-3 dark:text-gray-300">{{ __('Destination') }}<input type="text" wire:model="details.destination" class="{{ $input }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('From') }}<input type="date" wire:model="details.starts_on" class="{{ $input }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Until') }}<input type="date" wire:model="details.ends_on" class="{{ $input }}"><x-input-error :messages="$errors->get('details.ends_on')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{!! \App\Support\Unit::label(__('Budget (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="details.budget" class="{{ $input }}"></span><x-input-error :messages="$errors->get('details.budget')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-4 dark:text-gray-300">{{ __('Travellers') }}<input type="text" wire:model="details.travelers" class="{{ $input }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Local currency') }}
                        <select wire:model="details.currency" class="{{ $input }}">
                            <option value="">EUR</option>
                            @foreach ($currencies as $currency)
                                @continue($currency === 'EUR')
                                <option value="{{ $currency }}">{{ $currency }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm text-gray-700 sm:col-span-6 dark:text-gray-300">{{ __('Notes') }}<textarea wire:model="details.notes" rows="3" class="{{ $input }}" placeholder="{{ __('Address of the accommodation, emergency numbers, ideas …') }}"></textarea></label>
                    @if ($trip->created_by === auth()->id())
                        <label class="flex items-center gap-2 text-sm text-gray-700 sm:col-span-6 dark:text-gray-300"><input type="checkbox" wire:model="details.private" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Only visible to me') }}</label>
                    @endif
                    <div class="e11-actions flex flex-wrap gap-2 sm:col-span-6">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        @if ($trip->household_id === $householdId)
                            <button type="button" wire:click="deleteTrip" wire:confirm="{{ __('Delete this trip with all bookings and the packing list?') }}" class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-700">{{ __('Delete trip') }}</button>
                        @endif
                    </div>
                </form>
                    </div>
                </details>
            @elseif ($tab === 'plan')
                <form wire:submit="addIdea" class="flex flex-wrap gap-2">
                    <input type="text" wire:model="idea" class="block min-w-0 flex-1 basis-full rounded-xl sm:basis-0 border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" placeholder="{{ __('Add an idea – plan it on a day later …') }}" aria-label="{{ __('Add an idea') }}">
                    <x-secondary-button type="submit" class="flex-1 justify-center sm:flex-none">💡 {{ __('Add idea') }}</x-secondary-button>
                    <x-primary-button type="button" wire:click="openStop" class="flex-1 justify-center sm:flex-none">+ {{ __('Entry') }}</x-primary-button>
                </form>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-gray-500 dark:text-gray-400">{{ __('Getting around') }}</span>
                    <div class="inline-flex rounded-full bg-gray-100 p-0.5 dark:bg-gray-800" role="group" aria-label="{{ __('Getting around') }}">
                        @foreach ($travelModes as $modeKey => $mode)
                            <button type="button" wire:click="setTravelMode('{{ $modeKey }}')" @class(['rounded-full px-3 py-1 text-xs font-medium transition', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-white' => $travelMode === $modeKey, 'text-gray-600 hover:text-gray-900 dark:text-gray-400' => $travelMode !== $modeKey]) aria-pressed="{{ $travelMode === $modeKey ? 'true' : 'false' }}">{{ $mode['icon'] }} {{ $mode['label'] }}</button>
                        @endforeach
                    </div>
                    @if ($routes['pending'] !== [])
                        <span x-init="$wire.loadRoutes()" class="text-xs text-gray-500 dark:text-gray-400">⏳ {{ __('Calculating travel times …') }}</span>
                    @elseif ($routes['failed'] !== [])
                        <span class="text-xs text-amber-700 dark:text-amber-300">{{ __('Travel times are not available for every day right now.') }}</span>
                    @endif
                </div>

                <details class="group rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" @if ($pendingSuggestions->isNotEmpty()) open @endif>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-2">
                        <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">💬 {{ __('Feedback & suggestions') }}
                            @if ($pendingSuggestions->isNotEmpty())
                                <span class="ms-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">{{ trans_choice(':count suggestion to approve|:count suggestions to approve', $pendingSuggestions->count()) }}</span>
                            @elseif ($comments->isNotEmpty())
                                <span class="ms-1 text-xs font-normal text-gray-500 dark:text-gray-400">{{ $comments->count() }}</span>
                            @endif
                        </span>
                        <span class="text-gray-500 dark:text-gray-400 transition group-open:rotate-90" aria-hidden="true">›</span>
                    </summary>

                    @if ($pendingSuggestions->isNotEmpty())
                        <ul class="mt-3 space-y-2">
                            @foreach ($pendingSuggestions as $suggestion)
                                <li wire:key="suggestion-{{ $suggestion->id }}" class="rounded-xl bg-amber-50 p-3 text-sm dark:bg-amber-900/20">
                                    <p><span class="font-medium text-gray-900 dark:text-gray-100">💡 {{ $suggestion->title }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('from :name', ['name' => $suggestion->author_name]) }} · {{ $suggestion->created_at->diffForHumans() }}</span></p>
                                    @if ($suggestion->location)
                                        <p class="text-xs text-gray-600 dark:text-gray-300">📍 {{ $suggestion->location }}</p>
                                    @endif
                                    @if ($suggestion->body)
                                        <p class="mt-1 whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $suggestion->body }}</p>
                                    @endif
                                    <div class="mt-2 flex flex-wrap items-center gap-2">
                                        <select wire:model="suggestionDays.{{ $suggestion->id }}" class="rounded-lg border-gray-300 py-1 text-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" aria-label="{{ __('Day') }}">
                                            <option value="">💡 {{ __('As an idea') }}</option>
                                            @foreach ($itinerary['days'] as $day)
                                                <option value="{{ $day['date']->toDateString() }}" @selected($suggestion->day?->isSameDay($day['date']))>{{ __('Day :number', ['number' => $day['number']]) }} · {{ $day['date']->translatedFormat('D, j. M') }}</option>
                                            @endforeach
                                        </select>
                                        <button type="button" wire:click="approveSuggestion({{ $suggestion->id }})" class="rounded-lg bg-emerald-600 px-3 py-1 text-xs font-semibold text-white hover:bg-emerald-700">✓ {{ __('Approve') }}</button>
                                        <button type="button" wire:click="declineSuggestion({{ $suggestion->id }})" class="text-xs text-gray-600 underline dark:text-gray-300">{{ __('Decline') }}</button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <ul class="mt-3 space-y-2 text-sm">
                        @foreach ($comments as $comment)
                            <li wire:key="comment-{{ $comment->id }}" class="group/comment flex gap-2">
                                <span class="min-w-0 flex-1">
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $comment->author_name }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">@if ($comment->stop) · {{ __('about :entry', ['entry' => $comment->stop->title]) }}@endif · {{ $comment->created_at->diffForHumans() }}</span>
                                    <span class="block whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $comment->body }}</span>
                                </span>
                                <button type="button" wire:click="deleteFeedback({{ $comment->id }})" class="self-start text-xs text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Delete') }}">✕</button>
                            </li>
                        @endforeach
                    </ul>

                    <form wire:submit="postComment" class="mt-3 flex flex-wrap gap-2">
                        <select wire:model="feedbackStop" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" aria-label="{{ __('About') }}">
                            <option value="">{{ __('The trip in general') }}</option>
                            @foreach ($trip->stops as $stopOption)
                                <option value="{{ $stopOption->id }}">{{ $stopOption->title }}</option>
                            @endforeach
                        </select>
                        <input type="text" wire:model="feedbackText" class="min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" placeholder="{{ __('Write a comment …') }}" aria-label="{{ __('Comment') }}">
                        <x-secondary-button type="submit">{{ __('Send') }}</x-secondary-button>
                    </form>
                    <x-input-error :messages="$errors->get('feedbackText')" class="mt-1" />
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Participants comment and suggest via the trip folder or their personal link.') }}</p>
                </details>

                @php($kindCounts = $trip->stops->countBy('kind'))
                @if ($kindCounts->count() > 1 || $planKind)
                    <div class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1" role="tablist" aria-label="{{ __('Show by category') }}">
                        <button type="button" role="tab" wire:click="filterPlan" aria-selected="{{ $planKind === null ? 'true' : 'false' }}" @class(['shrink-0 rounded-full px-3 py-1.5 text-sm', 'bg-indigo-600 text-white' => $planKind === null, 'bg-white text-gray-700 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' => $planKind !== null])>{{ __('Everything') }}</button>
                        @foreach ($stopKinds as $kindKey => $kind)
                            @if ($kindCounts->has($kindKey))
                                <button type="button" role="tab" wire:click="filterPlan('{{ $kindKey }}')" aria-selected="{{ $planKind === $kindKey ? 'true' : 'false' }}" @class(['shrink-0 rounded-full px-3 py-1.5 text-sm', 'bg-indigo-600 text-white' => $planKind === $kindKey, 'bg-white text-gray-700 shadow-xs hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' => $planKind !== $kindKey])>{{ $kind['icon'] }} {{ $kind['label'] }} <span class="opacity-70">{{ $kindCounts[$kindKey] }}</span></button>
                            @endif
                        @endforeach
                    </div>
                @endif

                @if ($planKind)
                    @php($kindStops = $trip->stops->where('kind', $planKind)->sortBy(fn ($entry) => [$entry->done ? 1 : 0, $entry->day?->toDateString() ?? '9999', $entry->time ?? '', $entry->position])->values())
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $stopKinds[$planKind]['icon'] }} {{ $stopKinds[$planKind]['label'] }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ trans_choice(':count place|:count places', $kindStops->count()) }} · {{ __(':count visited', ['count' => $kindStops->where('done', true)->count()]) }}</p>
                        <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($kindStops as $entry)
                                <li wire:key="kind-stop-{{ $entry->id }}" class="flex items-center gap-3 py-2">
                                    <label class="flex items-center" title="{{ __('Visited') }}"><input type="checkbox" @checked($entry->done) wire:click="toggleStopDone({{ $entry->id }})" class="h-5 w-5 rounded-full border-gray-300 text-emerald-600 dark:border-gray-600" aria-label="{{ __('Mark :title as visited', ['title' => $entry->title]) }}"></label>
                                    <button type="button" wire:click="editStop({{ $entry->id }})" class="min-w-0 flex-1 text-left">
                                        <span @class(['block truncate text-sm font-medium', 'text-gray-500 line-through dark:text-gray-400' => $entry->done, 'text-gray-900 dark:text-gray-100' => ! $entry->done])>{{ $entry->title }}</span>
                                        @if ($entry->location)
                                            <span class="block truncate text-xs text-gray-500 dark:text-gray-400">📍 {{ $entry->location }}</span>
                                        @endif
                                    </button>
                                    <span @class(['shrink-0 rounded-full px-2 py-0.5 text-[0.6875rem] font-medium', 'bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300' => $entry->day, 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200' => ! $entry->day])>{{ $entry->day ? $entry->day->translatedFormat('D, j. M') : '💡 '.__('Idea') }}</span>
                                    @if ($entry->mapsUrl())
                                        <a href="{{ $entry->mapsUrl() }}" target="_blank" rel="noopener noreferrer" class="text-gray-500 dark:text-gray-400 hover:text-indigo-600" aria-label="{{ __('Show :title on map', ['title' => $entry->title]) }}">🗺️</a>
                                    @endif
                                </li>
                            @empty
                                <li class="py-3 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing here – try another category.') }}</li>
                            @endforelse
                        </ul>
                    </section>
                @else
                <section class="rounded-2xl bg-amber-50/70 p-4 ring-1 ring-amber-100 dark:bg-amber-900/10 dark:ring-amber-900/40">
                    <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-200">💡 {{ __('Ideas & wishlist') }}</h3>
                    <p class="text-xs text-amber-700 dark:text-amber-300">{{ __('Drag onto a day to plan') }} (⠿)</p>
                    <ul class="mt-2 min-h-10 space-y-2" x-sort="$item && $wire.moveStop($item, 'ideas', $position)" x-sort:group="trip-plan">
                        @forelse ($itinerary['ideas'] as $entry)
                            @include('livewire.trips.partials.stop', ['entry' => $entry, 'stopKinds' => $stopKinds, 'euro' => $euro, 'leg' => isset($legs[$entry->id]) ? $legText($legs[$entry->id]) : null])
                        @empty
                            <li x-sort:ignore class="rounded-xl border border-dashed border-amber-200 p-3 text-center text-xs text-amber-700 dark:border-amber-800 dark:text-amber-300">{{ __('Collect sights, restaurants and tips here.') }}</li>
                        @endforelse
                    </ul>
                </section>

                @foreach ($itinerary['days'] as $day)
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="day-{{ $day['date']->toDateString() }}">
                        <div class="flex items-center gap-3">
                            <span @class(['flex h-10 w-10 shrink-0 flex-col items-center justify-center rounded-xl text-white', 'ring-2 ring-offset-2 ring-indigo-400 dark:ring-offset-gray-800' => $day['date']->isToday()]) style="background-image: linear-gradient(135deg, {{ $scheme['from'] }}, {{ $scheme['to'] }})">
                                <span class="text-[0.625rem] uppercase leading-none opacity-90">{{ __('Day') }}</span>
                                <span class="text-base font-bold leading-none">{{ $day['number'] }}</span>
                            </span>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $day['date']->translatedFormat('l, j. F') }}@if ($dayWeather = $weather[$day['date']->toDateString()] ?? null) <span class="ms-1 whitespace-nowrap text-sm font-normal text-gray-500 dark:text-gray-400" title="{{ \App\Support\Weather::summary($dayWeather) }}">{{ $dayWeather['icon'] }} {{ $dayWeather['max'] }}°/{{ $dayWeather['min'] }}°@if ($dayWeather['rain'] >= 40) · 💧{{ $dayWeather['rain'] }} %@endif</span>@endif</h3>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $day['date']->isToday() ? __('Today').' · ' : '' }}{{ trans_choice(':count entry|:count entries', $day['stops']->count() + count($day['bookings'])) }}@if ($dayRoute = $routes['days'][$day['date']->toDateString()] ?? null) · {!! \App\Support\Symbols::html($legText($dayRoute)) !!}@endif</p>
                            </div>
                            @if ($day['route'])
                                <a href="{{ $day['route'] }}" target="_blank" rel="noopener noreferrer" class="rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200">🗺️ {{ __('Route') }}</a>
                            @endif
                            <button type="button" wire:click="openStop('{{ $day['date']->toDateString() }}')" class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-lg text-white hover:bg-indigo-500" aria-label="{{ __('Add entry to :day', ['day' => $dayLabel($day['date'], $day['number'])]) }}">+</button>
                        </div>

                        @if ($day['stops']->count() > 1)
                            <div class="mt-2 flex flex-wrap gap-2">
                                @if ($day['stops']->filter->hasPosition()->count() > 2)
                                    <button type="button" wire:click="optimizeDay('{{ $day['date']->toDateString() }}')" wire:loading.attr="disabled" class="rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200">🔀 {{ __('Shortest order') }}</button>
                                @endif
                                <button type="button" wire:click="scheduleDay('{{ $day['date']->toDateString() }}')" wire:loading.attr="disabled" class="rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200">🕘 {{ __('Plan times') }}</button>
                            </div>
                        @endif

                        @if ($day['bookings'] !== [])
                            <ul class="mt-3 space-y-2">
                                @foreach ($day['bookings'] as $event)
                                    <li wire:key="day-booking-{{ $event['booking']->id }}-{{ $event['time'] }}-{{ $loop->index }}">
                                        <button type="button" wire:click="showBooking({{ $event['booking']->id }})" class="flex w-full items-center gap-3 rounded-xl bg-indigo-50/70 p-2.5 text-left text-sm ring-1 ring-indigo-100 hover:ring-indigo-300 dark:bg-indigo-900/20 dark:ring-indigo-900/60">
                                            <span class="w-11 shrink-0 text-center text-xs font-semibold tabular-nums text-indigo-700 dark:text-indigo-300">{{ $event['time'] }}</span>
                                            <span class="text-lg" aria-hidden="true">{{ $kinds[$event['booking']->kind]['icon'] ?? '📌' }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $event['label'] }}</span>
                                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ collect([$event['label'] !== $event['booking']->title ? $event['booking']->title : null, $event['booking']->provider])->filter()->implode(' · ') ?: ($kinds[$event['booking']->kind]['label'] ?? '') }}</span>
                                            </span>
                                            <span class="rounded-full bg-white px-2 py-0.5 text-[0.625rem] font-medium text-indigo-700 dark:bg-gray-800 dark:text-indigo-300">🎫 {{ __('Booking') }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <ul class="mt-2 min-h-10 space-y-2" x-sort="$item && $wire.moveStop($item, '{{ $day['date']->toDateString() }}', $position)" x-sort:group="trip-plan">
                            @foreach ($day['stops'] as $entry)
                                @include('livewire.trips.partials.stop', ['entry' => $entry, 'stopKinds' => $stopKinds, 'euro' => $euro, 'leg' => isset($legs[$entry->id]) ? $legText($legs[$entry->id]) : null])
                            @endforeach
                            @if ($day['stops']->isEmpty() && $day['bookings'] === [])
                                <li x-sort:ignore class="rounded-xl border border-dashed border-gray-200 p-3 text-center text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">{{ __('Nothing planned yet – tap + or drag an idea here.') }}</li>
                            @endif
                        </ul>
                    </section>
                @endforeach
                @endif
            @elseif ($tab === 'discover')
                @php($discoverCategories = \App\Support\Life\TripDiscover::categories())
                <section class="space-y-4">
                    <div class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <div class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1" role="tablist" aria-label="{{ __('Categories') }}">
                            @foreach ($discoverCategories as $categoryKey => $category)
                                <button type="button" role="tab" wire:click="$set('discoverCategory', '{{ $categoryKey }}')" aria-selected="{{ $discoverCategory === $categoryKey ? 'true' : 'false' }}" @class(['shrink-0 rounded-full px-3 py-1.5 text-sm', 'bg-indigo-600 text-white' => $discoverCategory === $categoryKey, 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600' => $discoverCategory !== $categoryKey])>
                                    {{ $category['icon'] }} {{ $category['label'] }} <span class="opacity-70">{{ $discover['counts'][$categoryKey] }}</span>
                                </button>
                            @endforeach
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <input type="search" wire:model.live.debounce.300ms="discoverSearch" placeholder="{{ __('Search by name') }}" aria-label="{{ __('Search by name') }}" class="min-w-0 flex-1 rounded-full border-gray-300 px-4 py-1.5 text-sm dark:border-gray-700">
                            @if ($discover['visitedCount'] > 0)
                                <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300"><input type="checkbox" wire:model.live="showVisited" class="rounded-sm border-gray-300 text-indigo-600"> {{ trans_choice('Show :count visited|Show :count visited', $discover['visitedCount']) }}</label>
                            @endif
                        </div>
                    </div>

                    @if ($placesCount === 0)
                        <p class="rounded-2xl bg-white p-6 text-center text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ $placesLoading ? __('The places of the trip area are loading …') : __('Open the map once – the places of the trip area are loaded from there.') }}</p>
                    @elseif ($discover['places']->isEmpty())
                        <p class="rounded-2xl bg-white p-6 text-center text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('Nothing here – try another category.') }}</p>
                    @else
                        <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($discover['places'] as $place)
                                @php($image = \App\Support\Life\TripDiscover::imageUrl($place))
                                @php($links = \App\Support\Life\TripDiscover::links($place, $trip->destination))
                                @php($visited = \App\Support\Life\TripDiscover::isVisited($trip, $place))
                                <li wire:key="discover-{{ $place->id }}" @class(['flex flex-col overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800', 'opacity-60' => $visited])>
                                    <div class="relative aspect-[16/9] bg-gradient-to-br from-indigo-100 to-violet-100 dark:from-indigo-900/40 dark:to-violet-900/40">
                                        <span class="absolute inset-0 flex items-center justify-center text-4xl" aria-hidden="true">{{ $discoverCategories[\App\Support\Life\TripDiscover::categoryOf($place)]['icon'] }}</span>
                                        @if ($image)
                                            <img src="{{ $image }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="absolute inset-0 h-full w-full object-cover" x-data x-on:error="$el.remove()">
                                        @endif
                                        @if ($visited)
                                            <span class="absolute start-2 top-2 rounded-full bg-emerald-600 px-2 py-0.5 text-xs font-medium text-white">✓ {{ __('visited') }}</span>
                                        @endif
                                    </div>
                                    <div class="flex flex-1 flex-col gap-1 p-4">
                                        <h4 class="font-semibold text-gray-900 dark:text-gray-100">{{ $place->name }}</h4>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ collect([($place->info['cuisine'] ?? null) ? ucfirst($place->info['cuisine']) : null, $place->address])->filter()->implode(' · ') }}
                                        </p>
                                        @if ($place->info['opening_hours'] ?? null)
                                            <p class="text-xs text-gray-600 dark:text-gray-300">🕒 {{ $place->info['opening_hours'] }}</p>
                                        @endif
                                        <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs">
                                            @if ($links['menu'])<a href="{{ $links['menu'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">📜 {{ __('Menu') }}</a>@endif
                                            @if ($links['menu_search'])<a href="{{ $links['menu_search'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline dark:text-indigo-400">📜 {{ __('Find the menu') }}</a>@endif
                                            @if ($links['website'])<a href="{{ $links['website'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline dark:text-indigo-400">🌐 {{ __('Website') }}</a>@endif
                                            <a href="{{ $links['photos'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline dark:text-indigo-400">📷 {{ __('Photos & reviews') }}</a>
                                            @if ($place->info['phone'] ?? null)<a href="tel:{{ preg_replace('/[^+0-9]/', '', $place->info['phone']) }}" class="text-indigo-600 hover:underline dark:text-indigo-400">📞 {{ $place->info['phone'] }}</a>@endif
                                        </p>
                                        <div class="mt-auto flex flex-wrap gap-2 pt-3">
                                            <button type="button" wire:click="planDiscovered({{ $place->id }})" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">＋ {{ __('Add to plan') }}</button>
                                            <button type="button" wire:click="toggleVisited({{ $place->id }})" class="rounded-lg px-3 py-1.5 text-xs text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700">{{ $visited ? '↺ '.__('Not visited') : '✓ '.__('Visited') }}</button>
                                        </div>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                        @if ($discover['more'])
                            <div class="text-center"><x-secondary-button type="button" wire:click="$set('discoverLimit', {{ $discoverLimit + 24 }})">{{ __('Show more') }}</x-secondary-button></div>
                        @endif
                        <p class="text-center text-xs text-gray-500 dark:text-gray-400">{{ __('Places and details from OpenStreetMap, pictures from Wikipedia/Wikimedia. Menus, photos and reviews open on the website or in Google Maps.') }}</p>
                    @endif
                </section>
            @elseif ($tab === 'map')
                @php($mapTexts = ['edit' => __('Edit'), 'add' => __('Add to plan'), 'idea' => __('Idea – no day yet'), 'searching' => __('Looking up the place …'), 'pinned' => __('Pinned place'), 'zoomIn' => __('Nothing found here – zoom in to a town or district.'), 'fromPrevious' => __('from the place before'), 'website' => __('Website'), 'noLocation' => __('Your location is not available – allow location access for this site in the browser settings.'), 'tiles' => config('services.maps.tile_url') ?: (app()->getLocale() === 'de' ? 'https://tile.openstreetmap.de/{z}/{x}/{y}.png' : null), 'icons' => collect($stopKinds)->map(fn ($kind) => $kind['icon'])->all(), 'kinds' => collect($stopKinds)->except(['note', 'transport'])->map(fn ($kind) => $kind['label'])->all()])
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-gray-500 dark:text-gray-400">{{ __('Getting around') }}</span>
                    <div class="inline-flex rounded-full bg-gray-100 p-0.5 dark:bg-gray-800" role="group" aria-label="{{ __('Getting around') }}">
                        @foreach ($travelModes as $modeKey => $mode)
                            <button type="button" wire:click="setTravelMode('{{ $modeKey }}')" @class(['rounded-full px-3 py-1 text-xs font-medium transition', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-white' => $travelMode === $modeKey, 'text-gray-600 hover:text-gray-900 dark:text-gray-400' => $travelMode !== $modeKey]) aria-pressed="{{ $travelMode === $modeKey ? 'true' : 'false' }}">{{ $mode['icon'] }} {{ $mode['label'] }}</button>
                        @endforeach
                    </div>
                    @if ($routes['pending'] !== [])
                        <span x-init="$wire.loadRoutes()" class="text-xs text-gray-500 dark:text-gray-400">⏳ {{ __('Calculating travel times …') }}</span>
                    @elseif ($routes['failed'] !== [])
                        <span class="text-xs text-amber-700 dark:text-amber-300">{{ __('Travel times are not available for every day right now.') }}</span>
                    @endif
                </div>
                <section class="relative overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800" x-data="tripMap(@js($mapTexts), @js($mapCenter))" wire:key="trip-map-{{ $trip->id }}">
                    <div x-ref="data" class="hidden" data-groups="{{ json_encode($mapGroups) }}" data-area="{{ json_encode($trip->map_area) }}"></div>
                    <div class="relative z-[500] flex flex-wrap gap-2 p-3">
                        <div class="relative min-w-0 flex-1 basis-full sm:basis-0" x-on:click.outside="closeResults()">
                            <input type="search" x-model="query" x-on:input.debounce.250ms="search()" x-on:keydown.escape="closeResults()" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="chooseActive()" x-on:focus="query.trim().length > 1 && results.length === 0 && search()" placeholder="{{ __('Search a place, sight or restaurant …') }}" aria-label="{{ __('Search a place') }}" autocomplete="off" enterkeyhint="search" class="block w-full rounded-xl border-gray-300 pe-9 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                            <span x-show="searching" x-cloak class="absolute end-3 top-2.5 h-4 w-4 animate-spin rounded-full border-2 border-gray-300 border-t-indigo-600" aria-hidden="true"></span>
                            <div x-show="results.length > 0 || (searched && query.trim().length > 1)" x-cloak x-transition.opacity.duration.150ms class="absolute inset-x-0 top-full z-[1000] mt-1 max-h-80 overflow-y-auto rounded-xl bg-white py-1 shadow-lg ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                                <ul role="listbox">
                                    <template x-for="(place, index) in results" :key="index + ':' + place.lat + ',' + place.lng">
                                        <li role="option" x-bind:aria-selected="index === active">
                                            <button type="button" x-on:click="choose(place)" x-on:mouseenter="active = index" class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm" x-bind:class="index === active ? 'bg-indigo-50 dark:bg-gray-700' : ''">
                                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-gray-100 text-base dark:bg-gray-900" x-text="resultIcon(place)" aria-hidden="true"></span>
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate font-medium text-gray-900 dark:text-gray-100" x-text="place.name"></span>
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="place.address"></span>
                                                </span>
                                                <span x-show="place.kind === 'plan'" class="shrink-0 rounded-full bg-indigo-100 px-2 py-0.5 text-[0.625rem] font-medium text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300">{{ __('In the plan') }}</span>
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                                <p x-show="searched && ! searching && results.length === 0" class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing found. Try another spelling or tap the place on the map.') }}</p>
                            </div>
                        </div>
                        <button type="button" x-on:click="nearby()" x-bind:aria-pressed="showPois" class="flex-1 rounded-xl px-3 py-2 text-sm font-medium sm:flex-none" x-bind:class="showPois ? 'bg-indigo-600 text-white hover:bg-indigo-500' : 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-100'"><span x-show="! loadingNearby">📍 {{ __('Places nearby') }}</span><span x-show="loadingNearby" x-cloak>⏳ {{ __('Searching …') }}</span></button>
                        <button type="button" x-on:click="locate()" x-bind:disabled="locating" class="rounded-xl bg-gray-100 px-3 py-2 text-sm text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-100" title="{{ __('My location') }}" aria-label="{{ __('My location') }}"><span x-show="! locating">◎</span><span x-show="locating" x-cloak>⏳</span></button>
                        <button type="button" x-on:click="fitAll()" class="rounded-xl bg-gray-100 px-3 py-2 text-sm text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-100" title="{{ __('Show all') }}" aria-label="{{ __('Show all') }}">⤢</button>
                    </div>
                    <div x-show="showPois && poiKinds.length > 0" x-cloak class="relative z-[500] -mt-1 flex gap-1 overflow-x-auto px-3 pb-2" role="group" aria-label="{{ __('Show places nearby by type') }}">
                        <template x-for="kind in poiKinds" :key="kind.key">
                            <button type="button" x-on:click="togglePoiKind(kind.key)" x-bind:aria-pressed="! hiddenPoiKinds.includes(kind.key)" class="shrink-0 rounded-full px-3 py-1 text-xs font-medium" x-bind:class="hiddenPoiKinds.includes(kind.key) ? 'bg-gray-100 text-gray-500 line-through dark:bg-gray-700 dark:text-gray-500' : 'bg-indigo-50 text-indigo-800 ring-1 ring-indigo-200 dark:bg-indigo-900/40 dark:text-indigo-200 dark:ring-indigo-800'">
                                <span x-text="kind.icon + ' ' + kind.label + ' ' + kind.count"></span>
                            </button>
                        </template>
                    </div>
                    <div wire:ignore class="relative z-0">
                        <div x-ref="map" class="h-[58vh] min-h-80 w-full bg-gray-100 dark:bg-gray-900"></div>
                        <p x-show="wheelHint" x-cloak x-transition.opacity class="pointer-events-none absolute inset-x-0 top-3 z-[600] mx-auto w-fit rounded-full bg-gray-900/80 px-3 py-1.5 text-xs font-medium text-white">{{ __('Click into the map to zoom with the mouse wheel – or use + / −.') }}</p>
                        <p x-show="! ready" class="absolute inset-0 flex items-center justify-center px-6 text-center text-sm text-gray-500"><span x-show="! failed">{{ __('Loading map …') }}</span><span x-show="failed" x-cloak>{{ __('The map could not be loaded. Please reload the page.') }}</span></p>
                    </div>
                    <p class="px-3 pt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Tap the map or search to add a place to a day.') }}</p>
                    <div class="mx-3 mt-2 flex flex-wrap items-center gap-2 rounded-xl bg-indigo-50/70 px-3 py-2 text-xs text-indigo-900 dark:bg-indigo-900/20 dark:text-indigo-200" @if ($placesLoading) wire:poll.5s @endif>
                        <span class="min-w-0 flex-1">
                            @if ($placesLoading)
                                ⏳ {{ __('Loading the sights, restaurants and beaches of the trip area …') }}
                            @elseif ($trip->places_loaded_at)
                                📦 {{ trans_choice(':count place of the trip area is ready for the search.|:count places of the trip area are ready for the search.', $placesCount) }}
                            @else
                                {{ __('Set the trip area: move the map to the region and save it – its places are then loaded for a fast search.') }}
                            @endif
                        </span>
                        <button type="button" x-on:click="useAreaFromMap()" class="rounded-full bg-white px-2.5 py-1 font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:bg-gray-800 dark:text-indigo-300 dark:ring-indigo-800">⬚ {{ __('Use map area as trip area') }}</button>
                        @if ($trip->places_loaded_at && ! $placesLoading)
                            <button type="button" wire:click="reloadPlaces" class="rounded-full px-2 py-1 text-indigo-700 hover:bg-white dark:text-indigo-300 dark:hover:bg-gray-800" title="{{ __('Load again') }}" aria-label="{{ __('Load again') }}">↻</button>
                        @endif
                    </div>
                    <div class="p-3">
                        <h3 class="mb-1 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Day plan') }}</h3>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            <template x-for="group in groups" :key="group.key">
                                <li>
                                    <button type="button" x-on:click="toggle(group.key)" class="flex w-full items-center gap-3 py-2 text-left">
                                        <span class="h-5 w-5 shrink-0 rounded-full ring-2 ring-white dark:ring-gray-800" x-bind:style="'background:' + group.color" x-bind:class="hidden.includes(group.key) && 'opacity-30'"></span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-medium text-gray-900 dark:text-gray-100" x-text="group.label"></span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="group.pins.length + ' / ' + group.count + ' {{ __('on the map') }}' + (group.total ? ' · ' + group.total : '')"></span>
                                        </span>
                                        <span class="text-lg" x-bind:class="hidden.includes(group.key) ? 'text-gray-300 dark:text-gray-600' : 'text-emerald-500'" aria-hidden="true">✓</span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>
                </section>
                @if ($missingPositions > 0)
                    <section class="flex flex-wrap items-center gap-3 rounded-2xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-100 dark:bg-amber-900/20 dark:text-amber-200 dark:ring-amber-900/40">
                        <span class="min-w-0 flex-1">{{ trans_choice(':count entry has no place on the map yet.|:count entries have no place on the map yet.', $missingPositions) }}</span>
                        <button type="button" wire:click="locateMissing" wire:loading.attr="disabled" class="rounded-full bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-500"><span wire:loading.remove wire:target="locateMissing">📍 {{ __('Find on the map') }}</span><span wire:loading wire:target="locateMissing">⏳</span></button>
                    </section>
                @endif
                @php($mappedDays = collect($itinerary['days'])->filter(fn ($day) => $day['route'] !== null))
                @php($mappedIdeas = $itinerary['ideas']->filter(fn ($entry) => $entry->mapsUrl() !== null))
                @foreach ($mappedDays as $day)
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="map-day-{{ $day['number'] }}">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0"><h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $dayLabel($day['date'], $day['number']) }}</h3>@if ($dayRoute = $routes['days'][$day['date']->toDateString()] ?? null)<p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Whole route') }}: {!! \App\Support\Symbols::html($legText($dayRoute)) !!}</p>@endif</div>
                            <a href="{{ $day['route'] }}" target="_blank" rel="noopener noreferrer" class="rounded-full bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">🧭 {{ __('Open route') }}</a>
                        </div>
                        <ol class="mt-3 space-y-2">
                            @foreach ($day['stops']->filter(fn ($entry) => $entry->mapsUrl() && $entry->kind !== 'note')->values() as $index => $entry)
                                @if (isset($legs[$entry->id]))
                                    <li class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400" wire:key="map-leg-{{ $entry->id }}"><span class="flex w-7 justify-center" aria-hidden="true"><span class="h-4 border-l-2 border-dashed border-gray-300 dark:border-gray-600"></span></span>{!! \App\Support\Symbols::html($legText($legs[$entry->id])) !!}</li>
                                @endif
                                <li class="flex items-center gap-3 text-sm" wire:key="map-stop-{{ $entry->id }}">
                                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white" style="background-color: {{ $scheme['to'] }}">{{ $index + 1 }}</span>
                                    <span class="min-w-0 flex-1"><span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $stopKinds[$entry->kind]['icon'] ?? '' }} {{ $entry->title }}</span><span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $entry->location }}</span></span>
                                    <a href="{{ $entry->mapsUrl() }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 underline dark:text-indigo-400">{{ __('Map') }}</a>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endforeach
                @if ($mappedIdeas->isNotEmpty())
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">💡 {{ __('Ideas') }}</h3>
                        <ul class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($mappedIdeas as $entry)
                                <li wire:key="map-idea-{{ $entry->id }}"><a href="{{ $entry->mapsUrl() }}" target="_blank" rel="noopener noreferrer" class="flex items-center gap-2 rounded-xl bg-gray-50 p-2 text-sm hover:bg-gray-100 dark:bg-gray-900/40 dark:hover:bg-gray-700"><span aria-hidden="true">{{ $stopKinds[$entry->kind]['icon'] ?? '📍' }}</span><span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $entry->title }}</span><span class="truncate text-xs text-gray-500">{{ $entry->location }}</span></a></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if ($places->isNotEmpty())
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">📍 {{ __('Places for this trip') }}</h3>
                        <ul class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($places as $place)
                                <li wire:key="map-place-{{ $place->id }}"><a href="{{ $place->mapsUrl() }}" target="_blank" rel="noopener noreferrer" class="flex items-center gap-2 rounded-xl bg-gray-50 p-2 text-sm hover:bg-gray-100 dark:bg-gray-900/40 dark:hover:bg-gray-700"><span aria-hidden="true">{{ \App\Models\Place::categories()[$place->category]['icon'] ?? '📍' }}</span><span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $place->name }}</span></a></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @elseif ($tab === 'bookings')
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" x-data="{ paste: false }">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-2xl" aria-hidden="true">✉️</span>
                        <div class="min-w-0 flex-1">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Booking from a mail') }}</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Choose a saved confirmation mail (.eml) or paste its text – flights, trains, hotels and rental cars are recognised.') }}</p>
                        </div>
                        <label class="cursor-pointer rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-500">
                            <span wire:loading.remove wire:target="bookingMail">{{ __('Choose mail') }}</span><span wire:loading wire:target="bookingMail">⏳</span>
                            <input type="file" accept=".eml,message/rfc822,.txt,text/plain" wire:model="bookingMail" class="sr-only" x-on:change="$nextTick(() => setTimeout(() => $wire.readBookingMail(), 50))">
                        </label>
                        <button type="button" x-on:click="paste = ! paste" class="rounded-lg px-3 py-1.5 text-sm text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700">{{ __('Paste text') }}</button>
                    </div>
                    <x-input-error :messages="$errors->get('bookingMail')" />
                    <form x-show="paste" x-cloak wire:submit="readBookingMail" class="mt-3 space-y-2">
                        <textarea wire:model="bookingMailText" rows="5" class="{{ $input }}" placeholder="{{ __('Paste the confirmation mail here') }}"></textarea>
                        <x-secondary-button type="submit">{{ __('Read booking') }}</x-secondary-button>
                    </form>
                    @foreach ($inboundDrafts as $inboundMail)
                        <div wire:key="inbound-{{ $inboundMail->id }}" class="mt-3 rounded-xl bg-indigo-50/60 p-3 ring-1 ring-indigo-100 dark:bg-indigo-900/20 dark:ring-indigo-900">
                            <p class="text-xs text-gray-600 dark:text-gray-300">📬 {{ __('Received by mail') }} · {{ $inboundMail->created_at->translatedFormat('j. M, H:i') }} · {{ $inboundMail->subject }}</p>
                            @foreach ($inboundMail->drafts as $index => $draft)
                                <div wire:key="inbound-{{ $inboundMail->id }}-draft-{{ $index }}" class="mt-2 flex flex-wrap items-center gap-3 text-sm">
                                    <span class="text-xl" aria-hidden="true">{{ $kinds[$draft['kind']]['icon'] ?? '📌' }}</span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $draft['title'] }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ collect([$draft['starts_at'] ? \Illuminate\Support\Carbon::parse($draft['starts_at'])->translatedFormat('D, j. M Y H:i') : null, $draft['provider'], $draft['reference'] ? __('Code :code', ['code' => $draft['reference']]) : null, $draft['amount'] !== '' ? $draft['amount'].' '.$draft['currency'] : null])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <button type="button" wire:click="takeInboundDraft({{ $inboundMail->id }}, {{ $index }})" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">{{ __('Add') }}</button>
                                    <button type="button" wire:click="dropInboundDraft({{ $inboundMail->id }}, {{ $index }})" class="rounded-lg px-2 py-1.5 text-xs text-gray-500 hover:text-red-600" aria-label="{{ __('Discard') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                    @if ($mailDrafts !== [])
                        <ul class="mt-3 divide-y divide-gray-100 rounded-xl ring-1 ring-indigo-100 dark:divide-gray-700 dark:ring-indigo-900">
                            @foreach ($mailDrafts as $index => $draft)
                                <li wire:key="mail-draft-{{ $index }}" class="flex flex-wrap items-center gap-3 p-3 text-sm">
                                    <span class="text-xl" aria-hidden="true">{{ $kinds[$draft['kind']]['icon'] ?? '📌' }}</span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $draft['title'] }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ collect([$draft['starts_at'] ? \Illuminate\Support\Carbon::parse($draft['starts_at'])->translatedFormat('D, j. M Y H:i') : null, $draft['provider'], $draft['reference'] ? __('Code :code', ['code' => $draft['reference']]) : null, $draft['amount'] !== '' ? $draft['amount'].' '.$draft['currency'] : null])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <button type="button" wire:click="takeMailDraft({{ $index }})" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-500">{{ __('Add') }}</button>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Please check the data – you can edit the booking afterwards.') }}</p>
                    @endif
                </section>

                <form wire:submit="saveBooking" class="grid gap-3 rounded-2xl bg-white p-5 shadow-xs sm:grid-cols-6 dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 sm:col-span-6 dark:text-gray-100">{{ $editingBookingId ? __('Edit booking') : __('New booking') }}</h3>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Type') }}
                        <select wire:model="booking.kind" class="{{ $input }}">
                            @foreach ($kinds as $key => $kind)
                                <option value="{{ $key }}">{{ $kind['icon'] }} {{ $kind['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm text-gray-700 sm:col-span-4 dark:text-gray-300">{{ __('Title') }}<input type="text" wire:model="booking.title" class="{{ $input }}" placeholder="{{ __('e.g. FRA → PMI LH1234') }}"><x-input-error :messages="$errors->get('booking.title')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-3 dark:text-gray-300">{{ __('Start / check-in') }}<input type="datetime-local" wire:model="booking.starts_at" class="{{ $input }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-3 dark:text-gray-300">{{ __('End / check-out') }}<input type="datetime-local" wire:model="booking.ends_at" class="{{ $input }}"><x-input-error :messages="$errors->get('booking.ends_at')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Provider') }}<input type="text" wire:model="booking.provider" class="{{ $input }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Booking code') }}<input type="text" wire:model="booking.reference" class="{{ $input }}" autocomplete="off"></label>
                    <div class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">
                        <label for="booking-cost">{{ __('Cost') }}</label>
                        <div class="flex gap-1">
                            <input id="booking-cost" type="text" inputmode="decimal" wire:model="booking.cost" class="mt-1 block min-w-0 flex-1 rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <select wire:model="booking.currency" class="mt-1 block w-[5.5rem] shrink-0 rounded-md border-gray-300 ps-2 pe-7 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300" aria-label="{{ __('Currency') }}">
                                @foreach ($currencies as $currency)
                                    <option value="{{ $currency }}">{{ $currency }}</option>
                                @endforeach
                            </select>
                        </div>
                        <x-input-error :messages="$errors->get('booking.cost')" />
                    </div>
                    <label class="text-sm text-gray-700 sm:col-span-6 dark:text-gray-300">{{ __('Notes') }}<input type="text" wire:model="booking.notes" class="{{ $input }}"></label>
                    <label class="flex items-center gap-2 text-sm text-gray-700 sm:col-span-6 dark:text-gray-300"><input type="checkbox" wire:model="booking.paid" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Already paid') }}</label>
                    <div class="e11-actions flex gap-2 sm:col-span-6">
                        <x-primary-button>{{ $editingBookingId ? __('Save') : __('Add') }}</x-primary-button>
                        @if ($editingBookingId)
                            <x-secondary-button type="button" wire:click="cancelBooking">{{ __('Cancel') }}</x-secondary-button>
                            <button type="button" wire:click="deleteBooking({{ $editingBookingId }})" class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-700">{{ __('Delete') }}</button>
                        @endif
                    </div>
                </form>

                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    @if ($trip->bookings->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No bookings yet. Flights, trains and check-ins with a time appear in the calendar and are reminded the day before.') }}</p>
                    @else
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($trip->bookings as $entry)
                                <li wire:key="booking-{{ $entry->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-sm">
                                    <span class="text-xl" aria-hidden="true">{{ $kinds[$entry->kind]['icon'] ?? '📌' }}</span>
                                    <button type="button" wire:click="editBooking({{ $entry->id }})" class="min-w-0 flex-1 text-left">
                                        <span class="block font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $entry->title }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ collect([$entry->starts_at?->translatedFormat('D, j. M H:i'), $entry->provider, $entry->reference ? __('Code :code', ['code' => $entry->reference]) : null])->filter()->implode(' · ') }}</span>
                                    </button>
                                    @if ($entry->cost !== null)
                                        <span class="text-right tabular-nums text-gray-700 dark:text-gray-300">
                                            @if ($entry->currency && $entry->foreign_amount !== null)
                                                {{ number_format($entry->foreign_amount, 2, ',', '.') }} {{ $entry->currency }}
                                                <span class="block text-xs text-gray-500 dark:text-gray-400">≈ {{ $euro($entry->cost) }}</span>
                                            @else
                                                {{ $euro($entry->cost) }}
                                            @endif
                                        </span>
                                        <button type="button" wire:click="togglePaid({{ $entry->id }})" @class(['rounded-full px-2 py-0.5 text-xs', 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' => $entry->paid, 'bg-amber-50 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' => ! $entry->paid])>{{ $entry->paid ? __('paid') : __('open') }}</button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">📎 {{ __('Tickets & documents') }}</h3>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Booking confirmations, boarding passes and visas – stored encrypted.') }}</p>
                    <div class="mt-3"><livewire:documents-panel type="trip" :id="$trip->id" :wire:key="'documents-trip-'.$trip->id" /></div>
                </section>
            @elseif ($tab === 'costs')
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Costs of the trip') }}</p>
                    <p class="mt-1 text-3xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($overview['costs']) }}</p>
                    @if ($overview['budget_percent'] !== null)
                        <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ (int) $overview['budget_percent'] }}" aria-valuemin="0" aria-valuemax="100"><div @class(['h-full rounded-full', 'bg-emerald-500' => $overview['budget_percent'] < 90, 'bg-amber-500' => $overview['budget_percent'] >= 90 && $overview['budget_percent'] <= 100, 'bg-red-500' => $overview['budget_percent'] > 100]) style="width: {{ min(100, $overview['budget_percent']) }}%"></div></div>
                        <p @class(['mt-1 text-sm', 'text-red-600 dark:text-red-400' => $overview['budget_left'] < 0, 'text-gray-500 dark:text-gray-400' => $overview['budget_left'] >= 0])>{{ $overview['budget_left'] >= 0 ? __(':amount of the budget left', ['amount' => $euro($overview['budget_left'])]) : __(':amount over budget', ['amount' => $euro(-$overview['budget_left'])]) }}</p>
                    @else
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Set a budget under Overview → Edit trip to see how much is left.') }}</p>
                    @endif
                    @if ($overview['open'] > 0)
                        <p class="mt-1 text-sm text-amber-700 dark:text-amber-300">{{ __(':amount still to pay', ['amount' => $euro($overview['open'])]) }}</p>
                    @endif
                </section>

                @if ($overview['by_kind'] !== [])
                    <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Costs by type') }}</h3>
                        <ul class="mt-3 space-y-2 text-sm">
                            @foreach ($overview['by_kind'] as $kind => $amount)
                                <li>
                                    <div class="flex justify-between gap-2"><span class="text-gray-700 dark:text-gray-200">{{ $kind === 'plan' ? '🗓️ '.__('Itinerary (on site)') : ($kinds[$kind]['icon'] ?? '').' '.($kinds[$kind]['label'] ?? $kind) }}</span><span class="tabular-nums text-gray-600 dark:text-gray-300">{{ $euro($amount) }}</span></div>
                                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700"><div class="h-full rounded-full" style="width: {{ $overview['costs'] > 0 ? round($amount / $overview['costs'] * 100) : 0 }}%; background-color: {{ $scheme['to'] }}"></div></div>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                <section class="flex flex-wrap items-center gap-3 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                    <span class="text-2xl" aria-hidden="true">🧾</span>
                    <p class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Share costs on the trip: who paid what and who owes whom.') }}</p>
                    @forelse ($expenseGroups as $expenseGroup)
                        <a href="{{ route('splits.show', $expenseGroup) }}" wire:navigate class="rounded-lg bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/40 dark:text-indigo-200">{{ $expenseGroup->icon }} {{ $expenseGroup->title }}</a>
                    @empty
                        <a href="{{ route('splits.index', ['trip' => $trip->id]) }}" wire:navigate class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-500">+ {{ __('Split costs') }}</a>
                    @endforelse
                </section>
            @else
                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex rounded-full bg-gray-100 p-0.5 dark:bg-gray-800" role="group" aria-label="{{ __('Packing list') }}">
                        <button type="button" wire:click="$set('packingList', 'shared')" @class(['rounded-full px-3 py-1 text-sm font-medium transition', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-white' => $packingList === 'shared', 'text-gray-600 hover:text-gray-900 dark:text-gray-400' => $packingList !== 'shared']) aria-pressed="{{ $packingList === 'shared' ? 'true' : 'false' }}">👥 {{ __('Together') }}</button>
                        <button type="button" wire:click="$set('packingList', 'mine')" @class(['rounded-full px-3 py-1 text-sm font-medium transition', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-white' => $packingList === 'mine', 'text-gray-600 hover:text-gray-900 dark:text-gray-400' => $packingList !== 'mine']) aria-pressed="{{ $packingList === 'mine' ? 'true' : 'false' }}">🔒 {{ __('My list') }}@if ($myPackingCount) <span class="text-xs text-gray-500">{{ $myPackingCount }}</span>@endif</button>
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $packingList === 'mine' ? __('Only you can see your personal list.') : __('Everyone on the trip sees and ticks off this list.') }}</p>
                </div>
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <form wire:submit="addItem" class="flex flex-wrap items-end gap-2">
                        <label class="min-w-0 flex-1 basis-full text-sm text-gray-700 sm:basis-0 dark:text-gray-300">{{ __('Item') }}<input type="text" wire:model="item.label" class="{{ $input }}" placeholder="{{ __('e.g. Snorkel') }}"><x-input-error :messages="$errors->get('item.label')" /></label>
                        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Category') }}
                            <select wire:model="item.category" class="{{ $input }}">
                                @foreach ($categories as $key => $category)
                                    <option value="{{ $key }}">{{ $category['icon'] }} {{ $category['label'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="w-20 text-sm text-gray-700 dark:text-gray-300">{{ __('Qty') }}<input type="number" min="1" max="99" wire:model="item.quantity" class="{{ $input }}"><x-input-error :messages="$errors->get('item.quantity')" /></label>
                        <label class="w-28 text-sm text-gray-700 dark:text-gray-300">{{ __('For') }}<input type="text" wire:model="item.person" list="trip-people" class="{{ $input }}" placeholder="{{ __('everyone') }}"></label>
                        <x-primary-button>{{ __('Add') }}</x-primary-button>
                    </form>
                    <datalist id="trip-people">@foreach ($people as $person)<option value="{{ $person }}">@endforeach</datalist>

                    <form wire:submit="applyTemplate" class="mt-3 flex flex-wrap items-end gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Add template') }}
                            <select wire:model="template" class="{{ $input }}">
                                <optgroup label="{{ __('Templates') }}">
                                    @foreach ($templates as $key => $packingTemplate)
                                        <option value="{{ $key }}">{{ $packingTemplate['icon'] }} {{ $packingTemplate['label'] }}</option>
                                    @endforeach
                                </optgroup>
                                @if ($ownTemplates->isNotEmpty())
                                    <optgroup label="{{ __('Your templates') }}">
                                        @foreach ($ownTemplates as $ownTemplate)
                                            <option value="own-{{ $ownTemplate->id }}">{{ $ownTemplate->icon ?: '📋' }} {{ $ownTemplate->name }}@if ($ownTemplate->isPrivate()) 🔒@endif</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </select>
                        </label>
                        <label class="w-32 text-sm text-gray-700 dark:text-gray-300">{{ __('For') }}<input type="text" wire:model="templatePerson" list="trip-people" class="{{ $input }}" placeholder="{{ __('everyone') }}"></label>
                        <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
                        @if ($packingItems->where('packed', true)->isNotEmpty())
                            <button type="button" wire:click="unpackAll" class="ms-auto rounded-lg px-3 py-2 text-xs text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">↺ {{ __('Unpack all') }}</button>
                        @endif
                    </form>
                    <p class="mt-2 flex flex-wrap items-center gap-x-2 text-xs text-gray-500 dark:text-gray-400">
                        <span>{{ __('Quantities (e.g. T-shirts) are scaled to the :days days of this trip.', ['days' => \App\Support\Life\TripPlanner::tripDays($trip)]) }}</span>
                        <a href="{{ route('trips.packing-templates') }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Edit packing templates') }}</a>
                    </p>

                    @if ($packingItems->isNotEmpty())
                        <details class="mt-3 border-t border-gray-100 pt-3 dark:border-gray-700">
                            <summary class="cursor-pointer text-sm text-indigo-600 dark:text-indigo-400">💾 {{ __('Save this list as a template') }}</summary>
                            <form wire:submit="saveTemplate" class="mt-2 flex flex-wrap items-end gap-2">
                                <label class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Name') }}<input type="text" wire:model="templateName" class="{{ $input }}" placeholder="{{ __('e.g. Camping weekend') }}"><x-input-error :messages="$errors->get('templateName')" /></label>
                                <label class="flex items-center gap-2 py-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="templatePrivate" class="rounded-sm border-gray-300 text-indigo-600"> 🔒 {{ __('Only for me') }}</label>
                                <x-secondary-button type="submit">{{ __('Save') }}</x-secondary-button>
                            </form>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Your templates also appear for tasks (checklists) and for new pages.') }}</p>
                        </details>
                    @endif
                </section>

                @if ($packingItems->isEmpty())
                    <p class="rounded-2xl bg-white p-5 text-sm text-gray-500 shadow-xs dark:bg-gray-800 dark:text-gray-400">{{ __('The packing list is empty – add a template to start.') }}</p>
                @else
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach ($packingItems->groupBy('category')->sortBy(fn ($items, $key) => array_search($key, array_keys($categories))) as $key => $items)
                            <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800" wire:key="category-{{ $key }}">
                                <h3 class="flex items-center justify-between text-sm font-semibold text-gray-900 dark:text-gray-100"><span>{{ $categories[$key]['icon'] ?? '' }} {{ $categories[$key]['label'] ?? $key }}</span><span class="text-xs font-normal text-gray-500">{{ $items->where('packed', true)->count() }}/{{ $items->count() }}</span></h3>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($items as $entry)
                                        <li wire:key="pack-{{ $entry->id }}" class="group flex items-center gap-2 text-sm">
                                            @if ($entry->quantity > 1)
                                                <div class="flex min-w-0 flex-1 items-center gap-2 py-1 pointer-coarse:py-2">
                                                    <span @class(['min-w-0 flex-1 truncate', 'text-gray-500 line-through dark:text-gray-400' => $entry->packed, 'text-gray-900 dark:text-gray-100' => ! $entry->packed])>{{ $entry->label }}</span>
                                                    @if ($entry->person)<span class="shrink-0 rounded-full bg-indigo-50 px-2 text-xs text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200">{{ $entry->person }}</span>@endif
                                                    <div class="flex shrink-0 items-center gap-1" role="group" aria-label="{{ __('Packed of :item', ['item' => $entry->label]) }}">
                                                        <button type="button" wire:click="adjustPacked({{ $entry->id }}, -1)" @disabled($entry->packed_count <= 0) class="flex h-6 w-6 items-center justify-center rounded-full text-gray-600 ring-1 ring-gray-300 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700" aria-label="{{ __('One fewer') }}">−</button>
                                                        <span class="w-10 text-center text-xs tabular-nums {{ $entry->packed ? 'font-semibold text-emerald-600 dark:text-emerald-400' : 'text-gray-600 dark:text-gray-300' }}">{{ $entry->packed_count }}/{{ $entry->quantity }}</span>
                                                        <button type="button" wire:click="adjustPacked({{ $entry->id }}, 1)" @disabled($entry->packed_count >= $entry->quantity) class="flex h-6 w-6 items-center justify-center rounded-full text-gray-600 ring-1 ring-gray-300 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700" aria-label="{{ __('One more') }}">＋</button>
                                                    </div>
                                                </div>
                                            @else
                                                <label class="flex min-w-0 flex-1 items-center gap-2 py-1 pointer-coarse:py-2">
                                                    <input type="checkbox" @checked($entry->packed) wire:click="togglePacked({{ $entry->id }})" class="rounded-sm border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900">
                                                    <span @class(['min-w-0 truncate', 'text-gray-500 line-through dark:text-gray-400' => $entry->packed, 'text-gray-900 dark:text-gray-100' => ! $entry->packed])>{{ $entry->label }}</span>
                                                    @if ($entry->person)<span class="shrink-0 rounded-full bg-indigo-50 px-2 text-xs text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200">{{ $entry->person }}</span>@endif
                                                </label>
                                            @endif
                                            <button type="button" wire:click="deleteItem({{ $entry->id }})" class="rounded-sm p-1 text-gray-500 dark:text-gray-400 opacity-0 hover:text-red-600 group-hover:opacity-100 focus:opacity-100 pointer-coarse:opacity-100" aria-label="{{ __('Remove :item', ['item' => $entry->label]) }}">✕</button>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                    </div>
                @endif
            @endif
        </div>
    </div>

    @if ($stopSheet)
        <x-sheet close="closeStop" :label="$editingStopId ? __('Edit entry') : __('New entry')" size="md" wire:key="trip-stop-sheet-{{ $editingStopId ?? 'new' }}">
            <x-slot:header>
                <span class="truncate">{{ $editingStopId ? __('Edit entry') : __('New entry') }}</span>
            </x-slot:header>
            <form wire:submit="saveStop" id="trip-stop-form" class="space-y-4">
                <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('Type') }}">
                    @foreach ($stopKinds as $key => $stopKind)
                        <button type="button" role="radio" aria-checked="{{ $stop['kind'] === $key ? 'true' : 'false' }}" wire:click="$set('stop.kind', '{{ $key }}')" @class(['rounded-full px-3 py-1 text-sm', 'bg-indigo-600 text-white' => $stop['kind'] === $key, 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200' => $stop['kind'] !== $key])>{{ $stopKind['icon'] }} {{ $stopKind['label'] }}</button>
                    @endforeach
                </div>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Title') }}<input type="text" wire:model="stop.title" class="{{ $input }}" placeholder="{{ __('e.g. Sagrada Família') }}" autofocus><x-input-error :messages="$errors->get('stop.title')" /></label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Day') }}
                    <select wire:model="stop.day" class="{{ $input }}">
                        <option value="">💡 {{ __('Idea – no day yet') }}</option>
                        @foreach ($itinerary['days'] as $day)
                            <option value="{{ $day['date']->toDateString() }}">{{ $dayLabel($day['date'], $day['number']) }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('From') }}<input type="time" wire:model="stop.time" class="{{ $input }}"><x-input-error :messages="$errors->get('stop.time')" /></label>
                    <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Until') }}<input type="time" wire:model="stop.end_time" class="{{ $input }}"></label>
                </div>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Place / address') }}<input type="text" wire:model="stop.location" class="{{ $input }}" placeholder="{{ __('e.g. Carrer de Mallorca 401, Barcelona') }}"></label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Getting there') }}
                    <select wire:model="stop.travel_mode" class="{{ $input }}">
                        <option value="">{{ __('As set for the trip (:mode)', ['mode' => $travelModes[$travelMode]['label'] ?? '']) }}</option>
                        @foreach ($travelModes as $modeKey => $mode)
                            <option value="{{ $modeKey }}">{{ $mode['icon'] }} {{ $mode['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{!! \App\Support\Unit::label(__('Cost (€)')) !!}<span class="e11-unit" data-unit="€"><input type="text" inputmode="decimal" wire:model="stop.cost" class="{{ $input }}"></span><x-input-error :messages="$errors->get('stop.cost')" /></label>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Notes') }}<textarea wire:model="stop.notes" rows="3" class="{{ $input }}" placeholder="{{ __('Opening hours, tickets, tips …') }}"></textarea></label>
            </form>
            <x-slot:footer>
                <x-primary-button form="trip-stop-form">{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="closeStop">{{ __('Cancel') }}</x-secondary-button>
                @if ($editingStopId)
                    <button type="button" wire:click="deleteStop({{ $editingStopId }})" class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-700">{{ __('Delete') }}</button>
                @endif
            </x-slot:footer>
        </x-sheet>
    @endif
</div>
