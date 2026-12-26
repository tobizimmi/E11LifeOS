<?php

namespace App\Http\Controllers\Api\V1;

use App\Jobs\LoadTripPlaces;
use App\Models\ChecklistTemplate;
use App\Models\Item;
use App\Models\Trip;
use App\Models\TripStop;
use App\Support\Life\ExchangeRates;
use App\Support\Life\TripCovers;
use App\Support\Life\TripPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mobile API for trips: create, edit and delete a trip, its colour and cover photo, ready-made packing lists, un-pack all
 * and tick off stops.
 */
class TripExtrasController extends ApiController
{
    public function templates(): JsonResponse
    {
        $household = $this->user()->currentHousehold() ?? abort(404);
        $own = ChecklistTemplate::query()->visibleTo($this->user(), $household->id)->orderBy('name')->get()
            ->map(fn (ChecklistTemplate $template): array => ['key' => 'own-'.$template->id, 'label' => $template->name, 'icon' => $template->icon ?: '📋', 'count' => count($template->packingPlan()), 'own' => true])->all();
        $builtIn = collect(TripPlanner::templates())->map(fn (array $template, string $key): array => ['key' => $key, 'label' => $template['label'], 'icon' => $template['icon'], 'count' => count($template['items']), 'own' => false])->values()->all();

        return $this->ok([...$builtIn, ...$own]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + ['template' => ['nullable', 'string', 'max:40']]);
        $template = ! empty($data['template']) ? $this->templateItems($data['template']) : null;
        $household = $this->user()->currentHousehold() ?? abort(404);

        $trip = Trip::create($this->attributes($data) + [
            'household_id' => $household->id,
            'created_by' => $this->user()->id,
            'visibility' => ! empty($data['private']) ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
        ]);

        if ($trip->destination) {
            LoadTripPlaces::start($trip);
        }

        if ($template !== null) {
            TripPlanner::applyTemplate($trip, 'basics');
            $this->addTemplate($trip, $data['template'], $template);
        }

        return $this->ok(['id' => $trip->id], 201);
    }

    public function update(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate($this->rules());
        $newDestination = ($data['destination'] ?? null) !== $model->destination;

        // Fields the app did not send (budget, travelers, notes) stay as they are.
        $attributes = array_intersect_key($this->attributes($data), array_flip(array_merge(['title', 'destination', 'starts_on', 'ends_on'], array_keys(array_intersect_key($data, array_flip(['budget', 'travelers', 'notes']))))));
        $attributes += array_key_exists('currency', $data) ? ['currency' => in_array($data['currency'], [null, 'EUR'], true) ? null : $data['currency']] : [];
        $model->update($attributes + ($model->created_by === $this->user()->id && array_key_exists('private', $data) ? ['visibility' => $data['private'] ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED] : []));

        if ($newDestination) {
            $model->forceFill(['map_area' => null, 'places_loaded_at' => null])->save();
            LoadTripPlaces::start($model);
        }

        return $this->ok(['id' => $model->id]);
    }

    /**
     * What the edit form needs and the list does not carry.
     */
    public function details(int $trip): JsonResponse
    {
        return $this->look($this->find($trip));
    }

    public function setColor(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['color' => ['required', Rule::in(array_keys(Trip::colorSchemes()))]]);
        $model->update(['color' => $data['color']]);

        return $this->look($model);
    }

    public function storeCover(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $request->validate(['file' => ['required', 'image', 'max:15360']]);
        $old = $model->cover_path;
        $model->update(['cover_path' => TripCovers::store($request->file('file'), $model->household_id)]);
        TripCovers::delete($old);

        return $this->look($model);
    }

    public function destroyCover(int $trip): JsonResponse
    {
        $model = $this->find($trip);
        TripCovers::delete($model->cover_path);
        $model->update(['cover_path' => null]);

        return $this->look($model);
    }

    private function look(Trip $trip): JsonResponse
    {
        return $this->ok([
            'budget' => $trip->budget,
            'currency' => $trip->currency ?: 'EUR',
            'currencies' => ExchangeRates::COMMON,
            'travelers' => $trip->travelers,
            'notes' => $trip->notes,
            'private' => $trip->visibility === Item::VISIBILITY_PRIVATE,
            'own' => $trip->created_by === $this->user()->id,
            'color' => $trip->color,
            'colors' => collect(Trip::colorSchemes())->map(fn (array $scheme, string $key) => ['key' => $key] + $scheme)->values()->all(),
        ] + $trip->look());
    }

    public function destroy(int $trip): JsonResponse
    {
        $model = $this->find($trip);
        abort_unless($model->created_by === $this->user()->id || $this->user()->isAdmin(), 403);
        $model->delete();

        return $this->ok();
    }

    public function applyTemplate(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['template' => ['required', 'string', 'max:40'], 'person' => ['nullable', 'string', 'max:60'], 'personal' => ['sometimes', 'boolean']]);
        $added = $this->addTemplate($model, $data['template'], $this->templateItems($data['template']), $data['person'] ?? null, ($data['personal'] ?? false) ? $this->user()->id : null);

        return $this->ok(['added' => $added]);
    }

    /**
     * Saves the shared or the personal packing list as an own template.
     */
    public function saveTemplate(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'private' => ['sometimes', 'boolean'], 'personal' => ['sometimes', 'boolean']]);
        $template = TripPlanner::saveAsTemplate($model, $this->user(), $data['name'], (bool) ($data['private'] ?? false), (bool) ($data['personal'] ?? false));

        return $this->ok(['id' => $template->id, 'key' => 'own-'.$template->id], 201);
    }

    /**
     * The items of a built-in template ("beach") or an own one ("own-12").
     *
     * @return list<array{0: string, 1: string, 2?: int, 3?: bool}>
     */
    private function templateItems(string $key): array
    {
        if (preg_match('/^own-(\d+)$/', $key, $matches)) {
            $household = $this->user()->currentHousehold() ?? abort(404);

            return ChecklistTemplate::query()->visibleTo($this->user(), $household->id)->findOrFail((int) $matches[1])->packingPlan();
        }

        return TripPlanner::templates()[$key]['items'] ?? throw ValidationException::withMessages(['template' => __('validation.in', ['attribute' => 'template'])]);
    }

    /**
     * @param  list<array{0: string, 1: string, 2?: int, 3?: bool}>  $items
     */
    private function addTemplate(Trip $trip, string $key, array $items, ?string $person = null, ?int $ownerId = null): int
    {
        return str_starts_with($key, 'own-')
            ? TripPlanner::addItems($trip, $items, $person, $ownerId)
            : TripPlanner::applyTemplate($trip, $key, $person, $ownerId);
    }

    /**
     * Everything the member sees goes back to "not packed": the shared list and their own one.
     */
    public function unpackAll(int $trip): JsonResponse
    {
        $this->find($trip)->packingItems()->visibleTo($this->user())->update(['packed' => false, 'packed_count' => 0]);

        return $this->ok();
    }

    public function stopDone(int $stop): JsonResponse
    {
        $model = TripStop::findOrFail($stop);
        $this->find($model->trip_id);
        $model->update(['done' => ! $model->done]);

        return $this->ok(['id' => $model->id, 'done' => (bool) $model->done]);
    }

    private function find(int $id): Trip
    {
        $household = $this->user()->currentHousehold() ?? abort(404);

        return Trip::query()->visibleTo($this->user(), $household->id)->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'destination' => ['nullable', 'string', 'max:150'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'travelers' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'private' => ['nullable', 'boolean'],
            'currency' => ['sometimes', 'nullable', Rule::in(ExchangeRates::COMMON)],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return [
            'title' => $data['title'],
            'destination' => ($data['destination'] ?? null) ?: null,
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'],
            'budget' => $data['budget'] ?? null,
            'travelers' => ($data['travelers'] ?? null) ?: null,
            'notes' => ($data['notes'] ?? null) ?: null,
        ];
    }
}
