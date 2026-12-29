<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Trip;
use App\Models\TripBooking;
use App\Models\TripPackingItem;
use App\Models\TripPlace;
use App\Models\TripStop;
use App\Support\Life\PlaceFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API for trips: the list and a trip's itinerary, places, packing list and bookings for
 * offline viewing, plus editing the itinerary, packing list and bookings on the road.
 */
class TripController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok(
            Trip::query()->visibleTo($this->user(), $this->household()->id)
                ->orderByRaw('starts_on IS NULL')->orderBy('starts_on')->get()
                ->map(fn (Trip $trip) => $this->tripData($trip))->all()
        );
    }

    public function show(Trip $trip): JsonResponse
    {
        $this->authorizeTrip($trip);
        $trip->load(['stops', 'places', 'bookings']);

        return $this->ok($this->tripData($trip) + [
            'notes' => $trip->notes,
            'stops' => $trip->stops->map(fn (TripStop $stop) => $this->stopData($stop))->all(),
            'places' => $trip->places->map(fn (TripPlace $place) => [
                'id' => $place->id,
                'name' => PlaceFinder::readable((string) $place->name),
                'kind' => $place->kind,
                'category' => $place->category,
                'address' => $place->address ? PlaceFinder::readable($place->address) : null,
                'lat' => $place->lat,
                'lng' => $place->lng,
            ])->all(),
            'packing' => $trip->packingItems()->visibleTo($this->user())->get()->map(fn (TripPackingItem $item) => $this->packingData($item))->all(),
            'bookings' => $trip->bookings->map(fn (TripBooking $booking) => $this->bookingData($booking))->all(),
        ]);
    }

    // --- Itinerary stops -----------------------------------------------------

    public function storeStop(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($trip);
        $stop = $trip->stops()->create($this->validateStop($request) + ['created_by' => $this->user()->id]);

        return $this->ok($this->stopData($stop), 201);
    }

    public function updateStop(Request $request, TripStop $stop): JsonResponse
    {
        $this->authorizeTripId((int) $stop->trip_id);
        $stop->update($this->validateStop($request, required: false));

        return $this->ok($this->stopData($stop->fresh()));
    }

    public function destroyStop(TripStop $stop): JsonResponse
    {
        $this->authorizeTripId((int) $stop->trip_id);

        return $this->deleted($stop, ['id' => $stop->id]);
    }

    // --- Packing list --------------------------------------------------------

    public function storePacking(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($trip);
        $data = $this->validatePacking($request);
        $item = $trip->packingItems()->create(array_diff_key($data, ['packed' => true, 'packed_count' => true, 'personal' => true]) + [
            'owner_id' => ($data['personal'] ?? true) ? $this->user()->id : null,
            'position' => (int) $trip->packingItems()->max('position') + 1,
        ])->refresh();
        $this->pack($item, $data);

        return $this->ok($this->packingData($item), 201);
    }

    public function updatePacking(Request $request, TripPackingItem $packingItem): JsonResponse
    {
        $this->authorizePacking($packingItem);
        $data = $this->validatePacking($request, required: false);
        $packingItem->update(array_diff_key($data, ['packed' => true, 'packed_count' => true, 'personal' => true]));
        $this->pack($packingItem, $data);

        return $this->ok($this->packingData($packingItem));
    }

    public function destroyPacking(TripPackingItem $packingItem): JsonResponse
    {
        $this->authorizePacking($packingItem);

        return $this->deleted($packingItem, ['id' => $packingItem->id]);
    }

    /**
     * Personal lists of other members stay private to them.
     */
    private function authorizePacking(TripPackingItem $item): void
    {
        $this->authorizeTripId((int) $item->trip_id);
        abort_unless($item->owner_id === null || $item->owner_id === $this->user()->id, 404);
    }

    /**
     * Keeps the packed flag and the number of packed pieces in step: a number wins over the flag,
     * and a flag that did not change leaves a partly packed item alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function pack(TripPackingItem $item, array $data): void
    {
        $quantity = max(1, $item->quantity);

        if (isset($data['packed_count'])) {
            $item->setPackedCount((int) $data['packed_count']);
        } elseif (isset($data['packed']) && (bool) $data['packed'] !== $item->packed) {
            $item->setPackedCount($data['packed'] ? $quantity : 0);
        } elseif (isset($data['quantity'])) {
            $item->setPackedCount($item->packed_count);
        }
    }

    // --- Bookings ------------------------------------------------------------

    public function storeBooking(Request $request, Trip $trip): JsonResponse
    {
        $this->authorizeTrip($trip);
        $booking = $trip->bookings()->create($this->validateBooking($request) + ['kind' => 'other']);

        return $this->ok($this->bookingData($booking), 201);
    }

    public function updateBooking(Request $request, TripBooking $booking): JsonResponse
    {
        $this->authorizeTripId((int) $booking->trip_id);
        $booking->update($this->validateBooking($request, required: false));

        return $this->ok($this->bookingData($booking->fresh()));
    }

    public function destroyBooking(TripBooking $booking): JsonResponse
    {
        $this->authorizeTripId((int) $booking->trip_id);

        return $this->deleted($booking, ['id' => $booking->id]);
    }

    // --- Validation ----------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validateStop(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'title' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'day' => ['nullable', 'date'],
            'time' => ['nullable', 'string', 'max:10'],
            'end_time' => ['nullable', 'string', 'max:10'],
            'kind' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'done' => ['sometimes', 'boolean'],
        ]);

        return $this->withoutEmpty($data, 'kind');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePacking(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'label' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:60'],
            'person' => ['nullable', 'string', 'max:60'],
            'packed' => ['sometimes', 'boolean'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'packed_count' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'personal' => ['sometimes', 'boolean'],
        ]);

        return $this->withoutEmpty($data, 'category');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBooking(Request $request, bool $required = true): array
    {
        $data = $request->validate([
            'title' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'kind' => ['nullable', 'string', 'max:40'],
            'provider' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'paid' => ['sometimes', 'boolean'],
        ]);

        return $this->withoutEmpty($data, 'kind');
    }

    /**
     * The app sends empty fields as null; a column with a default must then be left out.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutEmpty(array $data, string $key): array
    {
        if (array_key_exists($key, $data) && $data[$key] === null) {
            unset($data[$key]);
        }

        return $data;
    }

    // --- Serializers ---------------------------------------------------------

    /**
     * @return array{id: int, title: string, destination: ?string, starts_on: string, ends_on: string, color: ?string, travelers: ?int, color_from: string, color_to: string, cover: ?string}
     */
    private function tripData(Trip $trip): array
    {
        return [
            'id' => $trip->id,
            'title' => $trip->title,
            'destination' => $trip->destination,
            'starts_on' => $trip->starts_on->toDateString(),
            'ends_on' => $trip->ends_on->toDateString(),
            'color' => $trip->color,
            'travelers' => $trip->travelers !== null ? (int) $trip->travelers : null,
        ] + $trip->look();
    }

    /**
     * @return array{id: int, day: ?string, time: ?string, end_time: ?string, kind: ?string, title: string, location: ?string, notes: ?string, done: bool}
     */
    private function stopData(TripStop $stop): array
    {
        return [
            'id' => $stop->id,
            'day' => $stop->day?->toDateString(),
            'time' => $stop->time,
            'end_time' => $stop->end_time,
            'kind' => $stop->kind,
            'title' => PlaceFinder::readable((string) $stop->title),
            'location' => $stop->location ? PlaceFinder::readable($stop->location) : null,
            'notes' => $stop->notes,
            'done' => (bool) $stop->done,
        ];
    }

    /**
     * @return array{id: int, label: string, category: ?string, person: ?string, packed: bool, quantity: int, packed_count: int, personal: bool}
     */
    private function packingData(TripPackingItem $item): array
    {
        return [
            'id' => $item->id,
            'label' => $item->label,
            'category' => $item->category,
            'person' => $item->person,
            'packed' => (bool) $item->packed,
            'quantity' => max(1, $item->quantity),
            'packed_count' => $item->packed_count,
            'personal' => $item->owner_id !== null,
        ];
    }

    /**
     * @return array{id: int, kind: ?string, title: ?string, provider: ?string, starts_at: ?string, ends_at: ?string, reference: ?string, paid: bool}
     */
    private function bookingData(TripBooking $booking): array
    {
        return [
            'id' => $booking->id,
            'kind' => $booking->kind,
            'title' => $booking->title,
            'provider' => $booking->provider,
            'starts_at' => $booking->starts_at?->toIso8601String(),
            'ends_at' => $booking->ends_at?->toIso8601String(),
            'reference' => $booking->reference,
            'notes' => $booking->notes,
            'paid' => (bool) $booking->paid,
        ];
    }

    // --- Authorization -------------------------------------------------------

    private function authorizeTrip(Trip $trip): void
    {
        $this->authorizeTripId($trip->id);
    }

    private function authorizeTripId(int $tripId): void
    {
        abort_unless(
            Trip::query()->visibleTo($this->user(), $this->household()->id)->whereKey($tripId)->exists(),
            404
        );
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
