<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\KioskImage;
use App\Models\ShoppingListEntry;
use App\Models\SmartHomeDashboard;
use App\Models\SmartHomeEntity;
use App\Support\Kiosk\FamilyScreen;
use App\Support\Kiosk\KioskLock;
use App\Support\Kiosk\Presence;
use App\Support\Security\ApiTaskLens;
use App\Support\SmartCapture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The family screen for the app: the day, the shopping list and what the household chose beside them, its
 * photos, and adding appointments and shopping by voice.
 */
class KioskController extends ApiController
{
    public function show(): JsonResponse
    {
        $user = $this->user();
        $household = $user->currentHousehold();
        $today = today();

        if (! $household) {
            return $this->ok(['date' => $today->toDateString(), 'agenda' => [], 'shopping' => []]);
        }

        $settings = FamilyScreen::settings($household);

        return $this->ok([
            'date' => $today->toDateString(),
            'agenda' => $this->events($household, 0, 0),
            'week' => $this->events($household, 0, 6),
            'shopping' => FamilyScreen::shopping($household->id)->map(fn (ShoppingListEntry $entry): array => [
                'id' => $entry->id,
                'label' => $entry->label,
                'quantity' => $entry->quantity,
            ])->all(),
            'extras' => (object) FamilyScreen::extras($user, $household),
            'celebration' => FamilyScreen::celebration($user, $household),
            'sky' => FamilyScreen::sky($user),
            'settings' => $settings,
            'images' => FamilyScreen::images($household->id)->map(fn (KioskImage $image): int => $image->id)->all(),
            'boards' => FamilyScreen::boards($user, $household->id)->map(fn (SmartHomeDashboard $board): array => ['id' => $board->id, 'name' => $board->name, 'icon' => $board->icon])->all(),
            'presence' => $this->somebody($household),
            'has_code' => KioskLock::hasCode($household),
            'choices' => [
                'panels' => collect(FamilyScreen::panels())->map(fn (array $panel, string $key): array => ['key' => $key] + $panel)->values()->all(),
                'seconds' => FamilyScreen::SECONDS,
                'dims' => FamilyScreen::DIMS,
                'rotates' => FamilyScreen::ROTATES,
                'effects' => FamilyScreen::EFFECTS,
                'pauses' => FamilyScreen::PAUSES,
                'awakes' => FamilyScreen::AWAKES,
                'holds' => Presence::HOLDS,
                'relocks' => KioskLock::RELOCKS,
                'max_groups' => Presence::MAX_GROUPS,
                'max_rules' => Presence::MAX_RULES,
                'devices' => Presence::devices($user, $household->id)->map(fn (Collection $entities, string $kind): array => [
                    'kind' => $kind,
                    'devices' => $entities->map(fn (SmartHomeEntity $entity): array => ['id' => $entity->id, 'name' => $entity->name, 'state' => $entity->displayState()] + Presence::states($entity))->values()->all(),
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * Asked every few seconds while devices decide whether the screen is on.
     */
    public function presence(): JsonResponse
    {
        return $this->ok($this->somebody($this->household()));
    }

    /**
     * Whether the code of the household or the password opens the locked screen; the app keeps the lock itself.
     */
    public function unlock(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'password' => ['nullable', 'string', 'max:255']]);
        $refusal = KioskLock::refuses($this->user(), $data['code'] ?? null, $data['password'] ?? null);
        abort_if($refusal !== null, $refusal['status'] ?? 422, $refusal['message'] ?? '');

        return $this->ok(null);
    }

    /**
     * Sets the code for the lock, or removes it.
     */
    public function setCode(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['present', 'nullable', 'string', 'regex:'.KioskLock::CODE]], ['code.regex' => __('The code needs four to eight digits.')]);
        KioskLock::setCode($this->household(), $data['code']);

        return $this->ok(['has_code' => $data['code'] !== null]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        // Only what was sent is changed.
        $rules = array_map(fn (array $rule): array => ['sometimes', ...$rule], FamilyScreen::rules());
        unset($rules['panels.*'], $rules['rotation.*']);
        FamilyScreen::save($this->household(), $request->validate($rules + ['panels.*' => FamilyScreen::rules()['panels.*'], 'rotation.*' => FamilyScreen::rules()['rotation.*']]));

        return $this->ok(FamilyScreen::settings($this->household()));
    }

    /**
     * What was understood, before anything is saved.
     */
    public function hear(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);

        return $this->ok(FamilyScreen::hear($this->user(), $this->household()->id, $data['text']));
    }

    public function addEvent(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $added = FamilyScreen::addEvent($this->user(), $this->household()->id, $data['text'], $data['date'] ?? null);
        abort_if($added === null, 422, __('Please say what and on which day.'));

        return $this->ok($added, 201);
    }

    public function addShopping(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);
        $added = FamilyScreen::addShopping($this->user(), $this->household()->id, $data['text']);
        abort_if($added === null, 422, __('Nothing was understood.'));

        return $this->ok($added, 201);
    }

    public function undo(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['item', 'shopping'])], 'ids' => ['present', 'array', 'max:50'], 'ids.*' => ['integer']]);
        SmartCapture::undo($this->user(), $this->household()->id, ['kind' => $data['kind'], 'ids' => array_values($data['ids'])]);

        return $this->ok(null);
    }

    public function storeImage(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'image', 'max:15360']]);
        $image = KioskImage::store($request->file('file'), $this->household()->id, $this->user()->id);

        return $this->ok(['id' => $image->id], 201);
    }

    public function destroyImage(int $image): JsonResponse
    {
        (KioskImage::where('household_id', $this->household()->id)->find($image) ?? abort(404))->delete();

        return $this->ok(null);
    }

    /**
     * @return list<array{date: string, day: string, time: ?string, title: string, overdue: bool}>
     */
    private function events(Household $household, int $from, int $until): array
    {
        return array_values(collect(ApiTaskLens::withoutWorkEvents(FamilyScreen::agenda($this->user(), $household->id, today()->addDays($from), today()->addDays($until)), $household->id))
            ->map(fn (array $event): array => [
                'date' => (string) $event['date'],
                'day' => FamilyScreen::day(Carbon::parse($event['date'])),
                'time' => $event['time'] ?? null,
                'title' => (string) $event['title'],
                'overdue' => (bool) $event['overdue'],
            ])->all());
    }

    /**
     * @return array{steered: bool, there: bool}
     */
    private function somebody(Household $household): array
    {
        return ['steered' => Presence::isSteered($household), 'there' => Presence::isSomebodyThere($this->user(), $household)];
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
