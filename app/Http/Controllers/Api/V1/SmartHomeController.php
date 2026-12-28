<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\HouseholdMode;
use App\Models\SmartHomeDashboard;
use App\Models\SmartHomeEntity;
use App\Support\Automation\AutomationEngine;
use App\Support\SmartHome\DeviceButtons;
use App\Support\SmartHome\DeviceHealth;
use App\Support\SmartHome\DeviceStory;
use App\Support\SmartHome\EnergyRecorder;
use App\Support\SmartHome\EntityControl;
use App\Support\SmartHome\HomeSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mobile API for the smart home: devices with their state (favourites first), household modes,
 * the dashboards and the energy flow; switching devices and modes.
 */
class SmartHomeController extends ApiController
{
    public function index(): JsonResponse
    {
        $user = $this->user();
        $household = $this->household();

        $entities = SmartHomeEntity::where('household_id', $household->id)->orderByDesc('favorite')->orderBy('position')->orderBy('name')->get();
        $home = HomeSummary::of($entities->toBase());

        return $this->ok([
            'may_control' => EntityControl::mayControl($user, $household->id),
            'home' => ['headline' => $home['headline'], 'sentence' => $home['sentence'], 'tone' => $home['tone'], 'lights' => $home['lights']->pluck('id')->all()],
            'devices' => $entities->map(fn (SmartHomeEntity $entity) => $this->device($entity))->values(),
            'attention' => DeviceHealth::findings($household->id)->map(fn (array $finding) => ['entity_id' => $finding['entity_id'], 'name' => $finding['name'], 'kind' => $finding['kind'], 'text' => DeviceHealth::text($finding)])->all(),
            'muted' => DeviceHealth::mutedCount($household->id),
            'modes' => HouseholdMode::forHousehold($household->id)->map(fn (HouseholdMode $mode) => ['key' => $mode->key, 'name' => $mode->name, 'icon' => $mode->icon, 'active' => (bool) $mode->active])->values(),
            'dashboards' => SmartHomeDashboard::query()->visibleTo($user, $household->id)->with('cards')->orderBy('position')->get()
                ->map(fn (SmartHomeDashboard $dashboard) => [
                    'id' => $dashboard->id,
                    'name' => $dashboard->name,
                    'icon' => $dashboard->icon,
                    'cards' => $dashboard->cards->map(fn ($card) => $card->only(['kind', 'smart_home_entity_id', 'display', 'size', 'title', 'options']))->values(),
                ])->values(),
            'energy' => EnergyRecorder::latest($household->id) ?: null,
        ]);
    }

    /**
     * Lights, switches and scenes that can stand in a page.
     */
    public function buttons(): JsonResponse
    {
        return $this->ok(DeviceButtons::choices($this->user(), $this->household()->id)->map(fn (SmartHomeEntity $entity): array => ['id' => $entity->id, 'name' => $entity->name, 'area' => $entity->area, 'icon' => $entity->icon(), 'runnable' => $entity->isRunnable(), 'on' => $entity->isOn(), 'state' => $entity->displayState()])->all());
    }

    /**
     * Tap on a device: switch, open/close, start a scene. Critical devices need "confirmed": true.
     */
    public function press(Request $request, int $entity): JsonResponse
    {
        $device = SmartHomeEntity::where('household_id', $this->household()->id)->with('connection')->findOrFail($entity);
        $error = EntityControl::attempt(fn () => EntityControl::press($this->user(), $device, $request->boolean('confirmed')));
        abort_if($error !== null, 502, $error);

        return $this->ok($this->device($device->fresh()));
    }

    /**
     * "Why is it like this?": who or what switched the device, and what did not run.
     */
    public function story(int $entity): JsonResponse
    {
        $story = DeviceStory::for(SmartHomeEntity::where('household_id', $this->household()->id)->findOrFail($entity));

        return $this->ok(['since' => $story['since']?->toIso8601String(), 'blocked' => array_map(fn (array $row) => ['at' => $row['at']->toIso8601String()] + $row, $story['blocked'])] + $story);
    }

    /**
     * No more reports about a device; without one all of them count again. Only for the owner.
     */
    public function mute(Request $request): JsonResponse
    {
        $household = $this->household();
        abort_unless((bool) $household->members()->where('user_id', $this->user()->id)->first()?->isOwner(), 403, __('Only the owner can change this.'));
        $entityId = $request->validate(['entity_id' => ['present', 'nullable', 'string', 'max:255']])['entity_id'];
        $entityId !== null ? DeviceHealth::mute($household->id, $entityId) : DeviceHealth::unmute($household->id);

        return $this->index();
    }

    public function mode(Request $request, string $key, AutomationEngine $engine): JsonResponse
    {
        $household = $this->household();
        $mode = HouseholdMode::forHousehold($household->id)->firstWhere('key', $key) ?? abort(404);
        $active = $request->has('active') ? $request->boolean('active') : ! $mode->active;
        $engine->setMode($household->id, $key, $active);

        return $this->ok(['key' => $key, 'active' => $active]);
    }

    /**
     * The app's geofence reports "home" or "away"; automations with "coming and going" or
     * "who is at home" take it into account (also without Home Assistant).
     */
    public function presence(Request $request): JsonResponse
    {
        $data = $request->validate(['state' => ['required', 'in:home,away']]);
        $this->user()->forceFill(['presence' => $data['state'], 'presence_at' => now()])->save();

        return $this->ok(['state' => $data['state']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function device(SmartHomeEntity $entity): array
    {
        return [
            'id' => $entity->id,
            'entity_id' => $entity->entity_id,
            'name' => $entity->name,
            'area' => $entity->area,
            'icon' => $entity->icon(),
            'state' => $entity->state,
            'display_state' => $entity->displayState(),
            'unit' => $entity->unit,
            'on' => $entity->isOn(),
            'favorite' => (bool) $entity->favorite,
            'switchable' => $entity->isSwitchable() || $entity->isRunnable(),
            'critical' => EntityControl::isCritical($entity),
            'camera' => $entity->domain() === 'camera',
        ];
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
