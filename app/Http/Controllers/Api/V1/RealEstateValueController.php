<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Models\RealEstateUnit;
use App\Models\RealEstateValuation;
use App\Support\RealEstate\EarningsValue;
use App\Support\RealEstate\EstateBankFolder;
use App\Support\RealEstate\EstateExpose;
use App\Support\RealEstate\EstateOutlook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Value, exposé and the folder for the bank for the mobile app.
 */
class RealEstateValueController extends ApiController
{
    // ── Value ────────────────────────────────────────────────────────────

    public function value(int $estate): JsonResponse
    {
        return $this->ok($this->valuePayload($this->find($estate)));
    }

    /**
     * Saves the entries for the value from the rent.
     */
    public function saveEarnings(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        EarningsValue::save($property, $request->validate(EarningsValue::rules()));

        return $this->ok($this->valuePayload($property->fresh() ?? $property));
    }

    public function storeValuation(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->valuations()->create($request->validate([
            'valued_on' => ['required', 'date', 'before_or_equal:'.today()->addYear()->toDateString()],
            'value' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'source' => ['required', Rule::in(RealEstateValuation::SOURCES)],
            'notes' => ['nullable', 'string', 'max:255'],
        ]));

        return $this->ok($this->valuePayload($property), 201);
    }

    public function destroyValuation(int $estate, int $valuation): JsonResponse
    {
        $property = $this->find($estate);
        $property->valuations()->findOrFail($valuation)->delete();

        return $this->ok($this->valuePayload($property));
    }

    /**
     * @return array<string, mixed>
     */
    private function valuePayload(RealEstate $property): array
    {
        $in = EarningsValue::inputs($property);
        $start = EstateOutlook::starting($property);

        return [
            'value' => $start['value'], 'value_source' => $start['value_source'], 'purchase_price' => $property->purchase_price, 'purchase_date' => $property->purchase_date?->toDateString(),
            'debt' => round((float) $property->loans->sum(fn ($loan): float => $loan->balance()), 2), 'sources' => RealEstateValuation::sourceLabels(),
            'valuations' => $property->valuations()->reorder()->orderByDesc('valued_on')->orderByDesc('id')->get()->map(fn (RealEstateValuation $valuation): array => ['id' => $valuation->id, 'valued_on' => $valuation->valued_on->toDateString(), 'value' => $valuation->value, 'source' => $valuation->source, 'notes' => $valuation->notes])->all(),
            'earnings' => ['inputs' => $in, 'result' => EarningsValue::of($property, $in), 'points' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'max' => EarningsValue::MAX_POINTS[$key]], array_keys(EarningsValue::pointLabels()), EarningsValue::pointLabels())],
        ];
    }

    // ── Exposé ───────────────────────────────────────────────────────────

    public function expose(int $estate, string $purpose): JsonResponse
    {
        abort_unless(in_array($purpose, EstateExpose::PURPOSES, true), 404);

        return $this->ok($this->exposePayload($this->find($estate), $purpose));
    }

    public function saveExpose(Request $request, int $estate, string $purpose): JsonResponse
    {
        abort_unless(in_array($purpose, EstateExpose::PURPOSES, true), 404);
        $property = $this->find($estate);
        EstateExpose::save($property, $purpose, $request->validate(EstateExpose::rules($property)));

        return $this->ok($this->exposePayload($property, $purpose));
    }

    /**
     * @return array<string, mixed>
     */
    private function exposePayload(RealEstate $property, string $purpose): array
    {
        $in = EstateExpose::inputs($property, $purpose, $this->user());

        return [
            'inputs' => $in, 'missing' => EstateExpose::missing($property, $purpose, $in), 'purposes' => EstateExpose::purposeLabels(), 'energy_types' => EstateExpose::energyLabels(), 'energy_classes' => EstateExpose::ENERGY_CLASSES,
            'units' => $property->units->map(fn (RealEstateUnit $unit): array => ['id' => $unit->id, 'name' => $unit->name])->values()->all(), 'max_photos' => EstateExpose::MAX_PHOTOS,
            'photos' => EstateExpose::choices($property, $in['photos'])->map(fn (RealEstatePhoto $photo): array => ['id' => $photo->id, 'place' => $photo->place()])->all(),
        ];
    }

    // ── Bank ─────────────────────────────────────────────────────────────

    public function bank(): JsonResponse
    {
        $data = EstateBankFolder::data($this->user(), $this->user()->currentHousehold()->id ?? abort(404));

        return $this->ok(['total' => $data['total'], 'rows' => $data['rows'], 'checklist' => EstateBankFolder::checklist()]);
    }

    private function find(int $id): RealEstate
    {
        return RealEstate::query()->visibleTo($this->user(), $this->user()->currentHousehold()->id ?? abort(404))->find($id) ?? abort(404);
    }
}
