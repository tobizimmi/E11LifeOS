<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\KioskImage;
use App\Models\ShoppingListEntry;
use App\Models\SmartHomeDashboard;
use App\Support\Kiosk\FamilyScreen;
use App\Support\Security\ApiTaskLens;
use App\Support\SmartCapture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
            'settings' => $settings,
            'images' => FamilyScreen::images($household->id)->map(fn (KioskImage $image): int => $image->id)->all(),
            'boards' => FamilyScreen::boards($user, $household->id)->map(fn (SmartHomeDashboard $board): array => ['id' => $board->id, 'name' => $board->name, 'icon' => $board->icon])->all(),
            'choices' => [
                'panels' => collect(FamilyScreen::panels())->map(fn (array $panel, string $key): array => ['key' => $key] + $panel)->values()->all(),
                'seconds' => FamilyScreen::SECONDS,
                'dims' => FamilyScreen::DIMS,
                'rotates' => FamilyScreen::ROTATES,
            ],
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        FamilyScreen::save($this->household(), $request->validate([
            'panels' => ['sometimes', 'array'],
            'panels.*' => [Rule::in(FamilyScreen::PANELS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'photos' => ['sometimes', 'boolean'],
            'seconds' => ['sometimes', Rule::in(FamilyScreen::SECONDS)],
            'dim' => ['sometimes', Rule::in(FamilyScreen::DIMS)],
            'nav' => ['sometimes', 'boolean'],
            'party' => ['sometimes', 'boolean'],
            'rotate' => ['sometimes', Rule::in(FamilyScreen::ROTATES)],
            'rotation' => ['sometimes', 'array', 'max:30'],
            'rotation.*' => ['string', 'regex:'.FamilyScreen::VIEW],
        ]));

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

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
