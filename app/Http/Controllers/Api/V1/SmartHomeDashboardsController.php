<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\HouseholdMember;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeDashboard;
use App\Models\SmartHomeDashboardCard;
use App\Models\SmartHomeEntity;
use App\Support\Security\ApiTaskLens;
use App\Support\SmartHome\EnergyRecorder;
use App\Support\SmartHome\EntityControl;
use App\Support\SmartHome\EntityStates;
use App\Support\TodayView;
use App\Support\Weather;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Smart home dashboards for the app: open one with live values, create, rename and delete them, and
 * arrange the cards (devices, headings, energy flow, an area at once, widgets).
 */
class SmartHomeDashboardsController extends ApiController
{
    public function show(int $dashboard): JsonResponse
    {
        $model = $this->visible($dashboard);
        $user = $this->user();
        $household = $user->currentHousehold() ?? abort(404);
        $cards = $model->cards()->with('entity')->get();
        $has = fn (string $kind): bool => $cards->contains('kind', $kind);
        $weather = $has('weather') && $user->weather_latitude !== null ? Weather::stored($user->weather_latitude, $user->weather_longitude) : null;
        $agenda = $has('agenda') ? TodayView::for($user, $household->id, hiddenTaskIds: ApiTaskLens::workTaskIds($household->id))['events'] : [];

        return $this->ok([
            'id' => $model->id,
            'name' => $model->name,
            'icon' => $model->icon,
            'personal' => (bool) $model->personal,
            'editable' => $this->mayEdit($model),
            'may_control' => EntityControl::mayControl($this->user(), $household->id),
            'energy' => EnergyRecorder::latest($household->id) ?: null,
            'cards' => $cards->map(fn (SmartHomeDashboardCard $card): array => [
                'id' => $card->id,
                'kind' => $card->kind,
                'display' => $card->display,
                'size' => $card->size,
                'title' => $card->title,
                'options' => (object) array_filter($card->options ?? [], fn (mixed $value): bool => $value !== null),
                // Conditions ("only when …"): the app hides the card unless the dashboard is being edited.
                'visible' => $card->isVisible(fn (string $entityId): ?string => EntityStates::get($household->id, $entityId)),
                'history' => $card->entity && $card->display === 'history' ? $card->history($household->id) : null,
                'displays' => $card->entity ? SmartHomeDashboardCard::displaysFor($card->entity) : [],
                'device' => $card->entity ? $this->device($card->entity) : null,
            ])->all(),
            'weather' => $weather,
            'agenda' => array_map(fn (array $event): array => ['time' => $event['time'], 'title' => $event['title'], 'past' => $event['past']], array_slice($agenda, 0, 6)),
            'scenes' => $has('scenes') ? SmartHomeEntity::scenes($household->id)->map(fn (SmartHomeEntity $scene): array => $this->device($scene))->all() : [],
            'history_hours' => SmartHomeDashboardCard::HISTORY_HOURS,
            'has_energy' => SmartHomeConnection::where('household_id', $household->id)->where('type', SmartHomeConnection::EVCC)->exists(),
            'on_overview' => (int) ($user->nav_preferences['board'] ?? 0) === $model->id,
            'sizes' => collect(SmartHomeDashboardCard::sizeLabels())->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values()->all(),
            'display_labels' => SmartHomeDashboardCard::displayLabels(),
            'devices' => SmartHomeEntity::where('household_id', $household->id)->orderBy('position')->orderBy('name')->get(['id', 'entity_id', 'name', 'area'])->map(fn (SmartHomeEntity $entity): array => ['id' => $entity->id, 'entity_id' => $entity->entity_id, 'name' => $entity->name, 'area' => $entity->area])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $household = $this->user()->currentHousehold() ?? abort(404);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:60'], 'icon' => ['nullable', 'string', 'max:16']]);

        $dashboard = SmartHomeDashboard::create([
            'household_id' => $household->id,
            'created_by' => $this->user()->id,
            'name' => trim((string) ($data['name'] ?? '')) ?: __('New dashboard'),
            'icon' => trim((string) ($data['icon'] ?? '')) ?: '🧩',
            'position' => (int) SmartHomeDashboard::where('household_id', $household->id)->max('position') + 1,
        ]);

        return $this->ok(['id' => $dashboard->id], 201);
    }

    public function update(Request $request, int $dashboard): JsonResponse
    {
        $model = $this->editable($dashboard);
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'icon' => ['nullable', 'string', 'max:16'], 'personal' => ['sometimes', 'boolean']]);

        $model->update([
            'name' => trim($data['name']),
            'icon' => $request->has('icon') ? (trim((string) $data['icon']) ?: null) : $model->icon,
            // Only the creator can make a dashboard personal – otherwise it would vanish for them.
            'personal' => isset($data['personal']) && $model->created_by === $this->user()->id ? (bool) $data['personal'] : $model->personal,
        ]);

        return $this->ok();
    }

    /**
     * Shows the dashboard on the member's overview or removes it there.
     */
    public function overview(Request $request, int $dashboard): JsonResponse
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $model = $this->visible($dashboard);
        $user = $this->user();
        $current = (int) ($user->nav_preferences['board'] ?? 0);

        if ($on) {
            $user->nav_preferences = array_merge($user->nav_preferences ?? [], ['board' => $model->id]);

            // A member with an own card order gets the card added.
            if (is_array($user->dashboard_widgets) && ! in_array('smart_home_board', $user->dashboard_widgets, true)) {
                $user->dashboard_widgets = [...$user->dashboard_widgets, 'smart_home_board'];
            }
        } elseif ($current === $model->id) {
            $user->nav_preferences = array_merge($user->nav_preferences ?? [], ['board' => null]);
        }

        $user->save();

        return $this->ok();
    }

    /**
     * The current picture of a camera, fetched by the server so the token stays there.
     */
    public function camera(int $entity): Response
    {
        $household = $this->user()->currentHousehold() ?? abort(404);
        $camera = SmartHomeEntity::where('household_id', $household->id)->with('connection')->findOrFail($entity);
        abort_unless($camera->domain() === 'camera', 404);

        try {
            $image = $camera->connection->homeAssistant()->cameraImage($camera->entity_id);
        } catch (Throwable) {
            abort(502, __('Camera not reachable'));
        }

        return response($image, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(int $dashboard): JsonResponse
    {
        $this->editable($dashboard)->delete();

        return $this->ok();
    }

    /**
     * Adds a card: a device (`entity_id`), all devices of an area (`area`, "-" for none), a heading (`title`),
     * the energy flow (`kind: energy`) or a widget (`kind: weather|agenda|scenes`).
     */
    public function addCard(Request $request, int $dashboard): JsonResponse
    {
        $model = $this->editable($dashboard);
        $household = $this->user()->currentHousehold() ?? abort(404);
        $data = $request->validate([
            'entity_id' => ['nullable', 'integer'],
            'area' => ['nullable', 'string', 'max:100'],
            'title' => ['nullable', 'string', 'max:80'],
            'kind' => ['nullable', 'in:energy,weather,agenda,scenes'],
        ]);

        if (! empty($data['entity_id'])) {
            $entity = SmartHomeEntity::where('household_id', $household->id)->findOrFail($data['entity_id']);
            $this->append($model, ['smart_home_entity_id' => $entity->id, 'display' => SmartHomeDashboardCard::defaultDisplay($entity)]);
        } elseif (isset($data['area'])) {
            $area = $data['area'];
            $entities = SmartHomeEntity::where('household_id', $household->id)
                ->where(fn ($query) => $area === '-' ? $query->whereNull('area')->orWhere('area', '') : $query->where('area', $area))
                ->orderBy('position')->orderBy('name')->get();
            abort_if($entities->isEmpty(), 422, __('No devices in this area.'));
            $this->append($model, ['kind' => 'heading', 'title' => $area === '-' ? __('Other') : $area, 'size' => 'full']);

            foreach ($entities as $entity) {
                $this->append($model, ['smart_home_entity_id' => $entity->id, 'display' => SmartHomeDashboardCard::defaultDisplay($entity)]);
            }
        } elseif (! empty($data['title'])) {
            $this->append($model, ['kind' => 'heading', 'title' => trim($data['title']), 'size' => 'full']);
        } elseif (! empty($data['kind'])) {
            $this->append($model, ['kind' => $data['kind'], 'display' => 'value', 'size' => $data['kind'] === 'scenes' ? 'full' : 'medium']);
        } else {
            abort(422);
        }

        return $this->ok(null, 201);
    }

    public function updateCard(Request $request, int $card): JsonResponse
    {
        $model = $this->card($card);
        $data = $request->validate([
            'display' => ['sometimes', 'string'],
            'size' => ['sometimes', Rule::in(SmartHomeDashboardCard::SIZES)],
            'title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'options' => ['sometimes', 'array:min,max,hours,when_entity,when_state'],
            'options.min' => ['nullable', 'numeric'],
            'options.max' => ['nullable', 'numeric'],
            'options.hours' => ['nullable', Rule::in(SmartHomeDashboardCard::HISTORY_HOURS)],
            'options.when_entity' => ['nullable', 'string', 'max:120'],
            'options.when_state' => ['nullable', 'string', 'max:120'],
        ]);

        if (isset($data['options'])) {
            $data['options'] = array_merge($model->options ?? [], $data['options']);
        }

        if (isset($data['display'])) {
            abort_unless($model->entity && in_array($data['display'], SmartHomeDashboardCard::displaysFor($model->entity), true), 422);
        }

        if (array_key_exists('title', $data)) {
            $data['title'] = mb_substr(trim((string) $data['title']), 0, 80) ?: null;
        }

        $model->update($data);

        return $this->ok();
    }

    public function removeCard(int $card): JsonResponse
    {
        $this->card($card)->delete();

        return $this->ok();
    }

    /**
     * Puts the card at a new position (0 = first) and renumbers the others.
     */
    public function moveCard(Request $request, int $card): JsonResponse
    {
        $model = $this->card($card);
        $data = $request->validate(['position' => ['required', 'integer', 'min:0']]);
        $ids = SmartHomeDashboard::findOrFail($model->smart_home_dashboard_id)->cards()->pluck('id')->reject(fn (int $other): bool => $other === $model->id)->values()->all();
        array_splice($ids, min($data['position'], count($ids)), 0, [$model->id]);

        DB::transaction(function () use ($ids): void {
            foreach ($ids as $index => $cardId) {
                SmartHomeDashboardCard::whereKey($cardId)->update(['position' => $index]);
            }
        });

        return $this->ok();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function append(SmartHomeDashboard $dashboard, array $attributes): void
    {
        $dashboard->cards()->create($attributes + ['kind' => 'entity', 'display' => 'tile', 'size' => 'small', 'position' => (int) $dashboard->cards()->max('position') + 1]);
    }

    private function visible(int $id): SmartHomeDashboard
    {
        $household = $this->user()->currentHousehold() ?? abort(404);

        return SmartHomeDashboard::query()->visibleTo($this->user(), $household->id)->findOrFail($id);
    }

    private function editable(int $id): SmartHomeDashboard
    {
        $dashboard = $this->visible($id);
        abort_unless($this->mayEdit($dashboard), 403);

        return $dashboard;
    }

    private function card(int $id): SmartHomeDashboardCard
    {
        $card = SmartHomeDashboardCard::with('entity')->findOrFail($id);
        $this->editable($card->smart_home_dashboard_id);

        return $card;
    }

    private function mayEdit(SmartHomeDashboard $dashboard): bool
    {
        $household = $this->user()->currentHousehold();
        $isOwner = $household && (bool) HouseholdMember::where('household_id', $household->id)->where('user_id', $this->user()->id)->first()?->isOwner();

        return $dashboard->isEditableBy($this->user(), $isOwner);
    }

    /**
     * @return array<string, mixed>
     */
    private function device(SmartHomeEntity $entity): array
    {
        return [
            'id' => $entity->id,
            'name' => $entity->name,
            'area' => $entity->area,
            'icon' => $entity->icon(),
            'state' => $entity->state,
            'display_state' => $entity->displayState(),
            'unit' => $entity->unit,
            'on' => $entity->isOn(),
            'switchable' => $entity->isSwitchable() || $entity->isRunnable(),
            'critical' => EntityControl::isCritical($entity),
            'runnable' => $entity->isRunnable(),
            'slider' => $entity->slider(),
            'current' => $entity->domain() === 'climate' && isset($entity->ha_attributes['current_temperature']) ? number_format((float) $entity->ha_attributes['current_temperature'], 1, ',', '.').' °C' : null,
            'camera' => $entity->domain() === 'camera',
        ];
    }
}
