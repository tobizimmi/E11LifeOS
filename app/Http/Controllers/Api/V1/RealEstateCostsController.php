<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstateCost;
use App\Models\RealEstateMaintenance;
use App\Models\RealEstateMeter;
use App\Models\RealEstateMeterReading;
use App\Models\RealEstateRepair;
use App\Models\RealEstateUnit;
use App\Support\RealEstate\BuildingParts;
use App\Support\RealEstate\Metering;
use App\Support\RealEstate\RunningCosts;
use App\Support\RealEstate\Upkeep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mobile API for what a property costs after the purchase: running costs, repairs, maintenance and
 * meters. Every change answers with the whole page.
 */
class RealEstateCostsController extends ApiController
{
    public function index(int $estate): JsonResponse
    {
        return $this->page($this->find($estate));
    }

    // ── Running costs ────────────────────────────────────────────────────

    public function storeCost(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        RunningCosts::save($property, $request->validate(RunningCosts::rules()), $this->user()->id);

        return $this->page($property, 201);
    }

    public function updateCost(Request $request, int $estate, int $cost): JsonResponse
    {
        $property = $this->find($estate);
        RunningCosts::save($property, $request->validate(RunningCosts::rules()), $this->user()->id, $this->cost($property, $cost));

        return $this->page($property);
    }

    public function destroyCost(int $estate, int $cost): JsonResponse
    {
        return $this->deleted($this->cost($this->find($estate), $cost));
    }

    /**
     * What happens with a cost now that the property is let: "own", "recoverable" or "ends".
     */
    public function decide(Request $request, int $estate, int $cost): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(['decision' => ['required', Rule::in(['own', 'recoverable', 'ends'])]]);
        RunningCosts::decide($this->cost($property, $cost), $data['decision']);

        return $this->page($property);
    }

    /**
     * Turns the flat monthly amount of the property into a cost.
     */
    public function adopt(int $estate): JsonResponse
    {
        $property = $this->find($estate);
        RunningCosts::adoptFlatAmount($property, $this->user()->id);

        return $this->page($property, 201);
    }

    // ── Repairs ──────────────────────────────────────────────────────────

    public function storeRepair(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->repairs()->create($request->validate(Upkeep::repairRules($property->id)) + ['created_by' => $this->user()->id]);

        return $this->page($property, 201);
    }

    public function updateRepair(Request $request, int $estate, int $repair): JsonResponse
    {
        $property = $this->find($estate);
        $model = $this->repair($property, $repair);
        $data = $request->validate(Upkeep::repairRules($property->id));
        // A fixed repair is opened again on purpose only.
        $model->update($model->status === RealEstateRepair::DONE ? collect($data)->except('status')->all() : $data);

        return $this->page($property);
    }

    public function finishRepair(Request $request, int $estate, int $repair): JsonResponse
    {
        $property = $this->find($estate);
        Upkeep::finishRepair($this->repair($property, $repair), $request->validate(Upkeep::doneRules()), $this->user()->id);

        return $this->page($property);
    }

    public function reopenRepair(int $estate, int $repair): JsonResponse
    {
        $property = $this->find($estate);
        $this->repair($property, $repair)->update(['status' => RealEstateRepair::ORDERED, 'done_on' => null]);

        return $this->page($property);
    }

    public function destroyRepair(int $estate, int $repair): JsonResponse
    {
        return $this->deleted($this->repair($this->find($estate), $repair));
    }

    // ── Maintenance ──────────────────────────────────────────────────────

    public function storeMaintenance(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->maintenances()->create($request->validate(Upkeep::maintenanceRules($property->id)) + ['created_by' => $this->user()->id]);

        return $this->page($property, 201);
    }

    public function updateMaintenance(Request $request, int $estate, int $maintenance): JsonResponse
    {
        $property = $this->find($estate);
        $this->maintenance($property, $maintenance)->update($request->validate(Upkeep::maintenanceRules($property->id)));

        return $this->page($property);
    }

    public function finishMaintenance(Request $request, int $estate, int $maintenance): JsonResponse
    {
        $property = $this->find($estate);
        Upkeep::finishMaintenance($this->maintenance($property, $maintenance), $request->validate(Upkeep::doneRules()), $this->user()->id);

        return $this->page($property);
    }

    public function destroyMaintenance(int $estate, int $maintenance): JsonResponse
    {
        return $this->deleted($this->maintenance($this->find($estate), $maintenance));
    }

    // ── Meters ───────────────────────────────────────────────────────────

    public function storeMeter(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->meters()->create($request->validate(Metering::rules($property->id)));

        return $this->page($property, 201);
    }

    public function updateMeter(Request $request, int $estate, int $meter): JsonResponse
    {
        $property = $this->find($estate);
        $this->meter($property, $meter)->update($request->validate(Metering::rules($property->id)));

        return $this->page($property);
    }

    public function destroyMeter(int $estate, int $meter): JsonResponse
    {
        return $this->deleted($this->meter($this->find($estate), $meter));
    }

    public function storeReading(Request $request, int $estate, int $meter): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(['read_on' => ['required', 'date', 'before_or_equal:today'], 'value' => ['required', 'numeric', 'min:0', 'max:9999999999']]);
        Metering::read($this->meter($property, $meter), $data['read_on'], (float) $data['value']);

        return $this->page($property, 201);
    }

    public function destroyReading(int $estate, int $meter, int $reading): JsonResponse
    {
        $row = RealEstateMeterReading::where('meter_id', $this->meter($this->find($estate), $meter)->id)->find($reading) ?? abort(404);

        return $this->deleted($row);
    }

    // ── Building parts ───────────────────────────────────────────────────

    public function storePart(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->parts()->create($request->validate(BuildingParts::rules()));

        return $this->page($property, 201);
    }

    public function updatePart(Request $request, int $estate, int $part): JsonResponse
    {
        $property = $this->find($estate);
        $property->parts()->findOrFail($part)->update($request->validate(BuildingParts::rules()));

        return $this->page($property);
    }

    public function destroyPart(int $estate, int $part): JsonResponse
    {
        $property = $this->find($estate);
        $property->parts()->findOrFail($part)->delete();

        return $this->page($property);
    }

    // ── Payload ──────────────────────────────────────────────────────────

    private function page(RealEstate $property, int $status = 200): JsonResponse
    {
        $property->unsetRelations();
        $year = (int) request()->query('year', (string) today()->year);
        $year = $year >= 2000 && $year <= 2100 ? $year : (int) today()->year;
        $unit = fn (?RealEstateUnit $unit): ?array => $unit ? ['id' => $unit->id, 'name' => $unit->name] : null;

        return $this->ok([
            'summary' => RunningCosts::summary($property, $year),
            'flat_amount' => $property->costs->isEmpty() ? (float) $property->monthly_costs : 0.0,
            'let' => $property->isLet(),
            'let_on' => RunningCosts::firstLetOn($property)?->toDateString(),
            'costs' => $property->costs->map(fn (RealEstateCost $cost) => [
                'id' => $cost->id, 'type' => $cost->type, 'label' => $cost->label, 'amount' => $cost->amount, 'frequency' => $cost->frequency,
                'starts_on' => $cost->starts_on?->toDateString(), 'ends_on' => $cost->ends_on?->toDateString(),
                'recoverable' => $cost->recoverable, 'recoverable_from' => $cost->recoverable_from?->toDateString(), 'notes' => $cost->notes,
                'active' => $cost->isActiveOn(today()), 'recoverable_now' => $cost->isRecoverableOn(today()),
            ])->values(),
            'to_check' => RunningCosts::toCheck($property)->pluck('id'),
            'repairs' => $property->repairs()->with(['unit', 'invoice'])->limit(200)->get()->map(fn (RealEstateRepair $repair) => [
                'id' => $repair->id, 'title' => $repair->title, 'description' => $repair->description, 'status' => $repair->status, 'unit' => $unit($repair->unit), 'contractor' => $repair->contractor,
                'reported_on' => $repair->reported_on->toDateString(), 'done_on' => $repair->done_on?->toDateString(),
                'invoice' => $repair->invoice ? ['id' => $repair->invoice->id, 'amount' => $repair->invoice->amount, 'paid' => $repair->invoice->isPaid()] : null,
            ]),
            'maintenance' => $property->maintenances()->with('unit')->get()->map(fn (RealEstateMaintenance $row) => [
                'id' => $row->id, 'title' => $row->title, 'interval_months' => $row->interval_months, 'due_on' => $row->due_on->toDateString(), 'due' => $row->isDue(),
                'unit' => $unit($row->unit), 'contractor' => $row->contractor, 'notes' => $row->notes, 'done_dates' => $row->done_dates ?? [],
            ]),
            'suggestions' => Upkeep::suggestions($property),
            'parts' => BuildingParts::overview($property),
            'common_parts' => array_values(BuildingParts::common()),
            'meters' => array_map(fn (array $row) => [
                'id' => $row['meter']->id, 'name' => $row['meter']->name, 'kind' => $row['meter']->kind, 'number' => $row['meter']->number, 'measure' => $row['meter']->measure(), 'unit' => $unit($row['meter']->unit),
                'used' => $row['used'], 'used_since' => $row['since']?->read_on->toDateString(),
                'readings' => $row['meter']->readings->reverse()->values()->map(fn (RealEstateMeterReading $reading) => ['id' => $reading->id, 'read_on' => $reading->read_on->toDateString(), 'value' => $reading->value]),
            ], Metering::overview($property)),
            'units' => $property->units()->get()->map($unit),
            'types' => RealEstateCost::typeLabels(),
            'own_types' => RealEstateCost::OWN_TYPES,
            'frequencies' => RealEstateCost::frequencyLabels(),
            'meter_kinds' => RealEstateMeter::kindLabels(),
            'repair_states' => RealEstateRepair::statusLabels(),
        ], $status);
    }

    private function find(int $id): RealEstate
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return RealEstate::query()->visibleTo($this->user(), $household->id)->find($id) ?? abort(404);
    }

    private function cost(RealEstate $property, int $id): RealEstateCost
    {
        return $property->costs()->find($id) ?? abort(404);
    }

    private function repair(RealEstate $property, int $id): RealEstateRepair
    {
        return $property->repairs()->find($id) ?? abort(404);
    }

    private function maintenance(RealEstate $property, int $id): RealEstateMaintenance
    {
        return $property->maintenances()->find($id) ?? abort(404);
    }

    private function meter(RealEstate $property, int $id): RealEstateMeter
    {
        return $property->meters()->find($id) ?? abort(404);
    }
}
