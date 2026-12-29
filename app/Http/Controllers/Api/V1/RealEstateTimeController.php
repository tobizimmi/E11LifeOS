<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use App\Models\RealEstateTimeEntry;
use App\Support\RealEstate\HelperTime;
use App\Support\RealEstate\RentalPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API for the helpers' hours of a property: entries to check, helpers with rate and PIN,
 * and the link to the public time clock.
 */
class RealEstateTimeController extends ApiController
{
    public function show(Request $request, int $estate): JsonResponse
    {
        return $this->ok($this->payload($request, $this->find($estate)));
    }

    public function storeEntry(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        HelperTime::save($property, HelperTime::fromForm($this->entryData($request, $property)), $this->user());

        return $this->ok($this->payload($request, $property), 201);
    }

    public function updateEntry(Request $request, int $estate, int $entry): JsonResponse
    {
        $property = $this->find($estate);
        $model = $this->entry($property, $entry);
        HelperTime::save($property, HelperTime::fromForm($this->entryData($request, $property) + $model->only(['break_minutes', 'budget_item_id', 'donated', 'note'])), $this->user(), $model);

        return $this->ok($this->payload($request, $property));
    }

    public function decideEntry(Request $request, int $estate, int $entry): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(['status' => ['required', Rule::in(RealEstateTimeEntry::STATUSES)]]);
        HelperTime::decide([$this->entry($property, $entry)], $data['status'], $this->user());

        return $this->ok($this->payload($request, $property));
    }

    /**
     * Approves everything that waits, except unusually long entries.
     */
    public function approveAll(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $entries = RealEstateTimeEntry::where('real_estate_id', $property->id)->where('status', RealEstateTimeEntry::PENDING)->whereNotNull('ended_at')->get()
            ->reject(fn (RealEstateTimeEntry $entry) => $entry->isLong());
        HelperTime::decide($entries, RealEstateTimeEntry::APPROVED, $this->user());

        return $this->ok($this->payload($request, $property));
    }

    public function destroyEntry(int $estate, int $entry): JsonResponse
    {
        $model = $this->entry($this->find($estate), $entry);
        $helper = $model->helper;
        $month = $model->started_at->format('Y-m');
        HelperTime::release($model);
        $response = $this->deleted($model);

        if ($helper) {
            HelperTime::syncInvoices($helper, $month);
        }

        return $response;
    }

    public function bookMissing(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        HelperTime::bookMissing($property);

        return $this->ok($this->payload($request, $property));
    }

    public function storeHelper(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $this->helperData($request, $property);
        $helper = HelperTime::addHelper($property, ['name' => trim($data['name']), 'hourly_rate' => (float) ($data['hourly_rate'] ?? 0), 'budget_item_id' => $data['budget_item_id'] ?? null], $this->user());

        return $this->ok($this->payload($request, $property) + ['created' => ['id' => $helper->id, 'pin' => $helper->pin]], 201);
    }

    public function updateHelper(Request $request, int $estate, int $helper): JsonResponse
    {
        $property = $this->find($estate);
        $data = $this->helperData($request, $property);
        HelperTime::updateHelper($this->helper($property, $helper), $this->onlySent($request, ['name' => trim($data['name']), 'hourly_rate' => (float) ($data['hourly_rate'] ?? 0), 'budget_item_id' => $data['budget_item_id'] ?? null, 'active' => $data['active'] ?? true]));

        return $this->ok($this->payload($request, $property));
    }

    public function pin(int $estate, int $helper): JsonResponse
    {
        return $this->ok(['pin' => $this->helper($this->find($estate), $helper)->pin]);
    }

    public function renewPin(int $estate, int $helper): JsonResponse
    {
        $property = $this->find($estate);
        $model = $this->helper($property, $helper);
        $model->update(['pin' => HelperTime::newPin($property)]);

        return $this->ok(['pin' => $model->pin]);
    }

    public function destroyHelper(int $estate, int $helper): JsonResponse
    {
        $model = $this->helper($this->find($estate), $helper);
        abort_if($model->entries()->exists(), 422, __('Helpers with hours cannot be deleted. Switch them off instead.'));

        return $this->deleted($model);
    }

    /**
     * Switches the time clock on or off, renews its link or changes its options.
     */
    public function clock(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate([
            'open' => ['sometimes', 'boolean'],
            'renew' => ['sometimes', 'boolean'],
            'registration' => ['sometimes', 'boolean'],
            'ranking' => ['sometimes', 'boolean'],
        ]);
        $token = $property->getAttribute('clock_token');

        if (isset($data['open'])) {
            $token = $data['open'] ? ($token ?? Str::random(32)) : null;
        }

        if (! empty($data['renew']) && $token !== null) {
            $token = Str::random(32);
        }

        $property->update([
            'clock_token' => $token,
            'clock_registration' => $data['registration'] ?? $property->clock_registration,
            'clock_ranking' => $data['ranking'] ?? $property->clock_ranking,
        ]);

        return $this->ok($this->payload($request, $property->refresh()));
    }

    public function poster(int $estate): Response
    {
        $property = $this->find($estate);

        return response(RentalPdf::clockPoster($property), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="stempeluhr-'.Str::slug($property->name).'.pdf"']);
    }

    /**
     * @return array<string, mixed>
     */
    private function entryData(Request $request, RealEstate $property): array
    {
        return $request->validate([
            'helper_id' => ['required', Rule::exists('real_estate_helpers', 'id')->where('real_estate_id', $property->id)],
            'date' => ['required', 'date'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:'.HelperTime::MAX_BREAK],
            'budget_item_id' => ['nullable', Rule::exists('real_estate_budget_items', 'id')->where('real_estate_id', $property->id)],
            'donated' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function helperData(Request $request, RealEstate $property): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'budget_item_id' => ['nullable', Rule::exists('real_estate_budget_items', 'id')->where('real_estate_id', $property->id)],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, RealEstate $property): array
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : null;
        $overview = HelperTime::overview($property, $month);
        $token = $property->getAttribute('clock_token');
        $helpers = [];

        foreach ($overview['helpers'] as $row) {
            /** @var RealEstateHelper $helper */
            $helper = $row['helper'];
            $helpers[] = [
                'id' => $helper->id,
                'name' => $helper->name,
                'hourly_rate' => $helper->hourly_rate,
                'budget_item_id' => $helper->budget_item_id,
                'active' => $helper->active,
                'confirmed' => $helper->confirmed,
                'entries' => $row['entries'],
                'minutes' => $row['minutes'],
                'cost' => $row['cost'],
            ];
        }

        $items = [];

        foreach ($property->budgetItems()->get() as $item) {
            $items[] = ['id' => $item->getKey(), 'title' => $item->getAttribute('title')];
        }

        return [
            'month' => $month,
            'months' => $overview['months'],
            'totals' => $overview['totals'],
            'unbooked' => $overview['unbooked'],
            'running' => $overview['running']->map(fn (RealEstateTimeEntry $entry) => $this->entryRow($entry))->all(),
            'pending' => $overview['pending']->map(fn (RealEstateTimeEntry $entry) => $this->entryRow($entry))->all(),
            'entries' => $overview['entries']->take(300)->map(fn (RealEstateTimeEntry $entry) => $this->entryRow($entry))->all(),
            'helpers' => $helpers,
            'items' => $items,
            'clock' => [
                'url' => is_string($token) && $token !== '' ? route('real-estate.clock', ['token' => $token]) : null,
                'registration' => $property->clock_registration,
                'ranking' => $property->clock_ranking,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryRow(RealEstateTimeEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'helper_id' => $entry->helper_id,
            'helper' => $entry->helper?->name,
            'date' => $entry->started_at->toDateString(),
            'start' => $entry->started_at->format('H:i'),
            'end' => $entry->ended_at?->format('H:i'),
            'started_at' => $this->moment($entry->started_at),
            'break_minutes' => $entry->break_minutes,
            'minutes' => $entry->minutes,
            'worth' => $entry->worth(),
            'donated' => $entry->donated,
            'status' => $entry->status,
            'long' => $entry->isLong(),
            'locked' => $entry->isLocked(),
            'budget_item_id' => $entry->budget_item_id,
            'item' => $entry->budgetItem?->title,
            'note' => $entry->note,
        ];
    }

    private function find(int $id): RealEstate
    {
        /** @var Household $household */
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return RealEstate::query()->visibleTo($this->user(), $household->id)->find($id) ?? abort(404);
    }

    private function entry(RealEstate $property, int $id): RealEstateTimeEntry
    {
        return RealEstateTimeEntry::where('real_estate_id', $property->id)->find($id) ?? abort(404);
    }

    private function helper(RealEstate $property, int $id): RealEstateHelper
    {
        return RealEstateHelper::where('real_estate_id', $property->id)->find($id) ?? abort(404);
    }
}
