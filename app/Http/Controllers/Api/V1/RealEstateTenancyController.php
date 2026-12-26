<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstateHandover;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Support\RealEstate\LeaseTexts;
use App\Support\RealEstate\RentalPdf;
use App\Support\RealEstate\RentHistory;
use App\Support\RealEstate\RentIncrease;
use App\Support\RealEstate\Tenancy;
use App\Support\RealEstate\Units;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Mobile API for letting, part three: the flats with their co-owners, the file of a tenant (rent
 * changes, notice, deposit, history) and the texts of the lease.
 */
class RealEstateTenancyController extends ApiController
{
    // ── Flats and co-owners ──────────────────────────────────────────────

    public function units(int $estate): JsonResponse
    {
        return $this->ok($this->unitsPayload($this->find($estate)));
    }

    public function storeUnit(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(Units::rules($property->id));
        $property->units()->create($data + ['position' => (int) $property->units()->max('position') + 1]);

        return $this->ok($this->unitsPayload($property), 201);
    }

    public function updateUnit(Request $request, int $estate, int $unit): JsonResponse
    {
        $property = $this->find($estate);
        $this->unit($property, $unit)->update($request->validate(Units::rules($property->id, $unit)));

        return $this->ok($this->unitsPayload($property));
    }

    public function destroyUnit(int $estate, int $unit): JsonResponse
    {
        $property = $this->find($estate);
        $model = $this->unit($property, $unit);
        abort_if($model->tenants()->exists(), 422, __('This flat has tenants. Rename it or move the tenants first.'));

        return $this->deleted($model);
    }

    public function saveOwners(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate([
            'owners' => ['present', 'array', 'max:20'],
            'owners.*.name' => ['required', 'string', 'max:255'],
            'owners.*.address' => ['nullable', 'string', 'max:255'],
            'owners.*.share' => ['required', 'numeric', 'gt:0', 'max:100'],
        ]);
        abort_unless(Units::sharesAddUp($data['owners']), 422, __('The shares have to add up to 100 %.'));
        Units::saveOwners($property, $data['owners']);

        return $this->ok($this->unitsPayload($property));
    }

    public function tightMarket(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $property->update($request->validate(['tight_market' => ['required', 'boolean']]));

        return $this->ok($this->unitsPayload($property));
    }

    // ── Tenant file ──────────────────────────────────────────────────────

    public function file(int $estate, int $tenant): JsonResponse
    {
        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function previewChange(Request $request, int $estate, int $tenant): JsonResponse
    {
        $model = $this->tenant($estate, $tenant);
        $result = RentIncrease::calculate($model, $request->validate(RentIncrease::rules()));

        return $this->ok([
            'effective_on' => $result['effective_on']->toDateString(),
            'consent_until' => $result['consent_until']?->toDateString(),
            'lawsuit_until' => $result['lawsuit_until']?->toDateString(),
        ] + collect($result)->except('details')->all());
    }

    public function storeChange(Request $request, int $estate, int $tenant): JsonResponse
    {
        $model = $this->tenant($estate, $tenant);
        RentIncrease::save($model, $request->validate(RentIncrease::rules()));

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)), 201);
    }

    public function answerChange(Request $request, int $estate, int $tenant, int $change): JsonResponse
    {
        $data = $request->validate(['accepted' => ['required', 'boolean'], 'cold_rent' => ['nullable', 'numeric', 'min:0', 'max:1000000']]);
        RentIncrease::answer($this->change($this->tenant($estate, $tenant), $change), (bool) $data['accepted'], isset($data['cold_rent']) ? (float) $data['cold_rent'] : null);

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function destroyChange(int $estate, int $tenant, int $change): JsonResponse
    {
        RentHistory::remove($this->change($this->tenant($estate, $tenant), $change));

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function changePdf(int $estate, int $tenant, int $change): Response
    {
        $model = $this->change($this->tenant($estate, $tenant), $change);

        return $this->pdf(RentalPdf::rentChange($model), 'miete-'.$model->effective_on->format('Y-m-d').'-'.Str::slug($model->tenant->name).'.pdf');
    }

    /**
     * When the lease would end by law.
     */
    public function previewNotice(Request $request, int $estate, int $tenant): JsonResponse
    {
        $model = $this->tenant($estate, $tenant);
        $data = $request->validate(Tenancy::noticeRules($model));

        return $this->ok(['move_out_on' => $data['by'] === 'agreement' ? null : Tenancy::noticeEnd($model, Carbon::parse($data['received_on']), $data['by'])->toDateString()]);
    }

    public function saveNotice(Request $request, int $estate, int $tenant): JsonResponse
    {
        $model = $this->tenant($estate, $tenant);
        Tenancy::giveNotice($model, $request->validate(Tenancy::noticeRules($model)));

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function withdrawNotice(int $estate, int $tenant): JsonResponse
    {
        Tenancy::withdrawNotice($this->tenant($estate, $tenant));

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function noticePdf(int $estate, int $tenant): Response
    {
        $model = $this->tenant($estate, $tenant);

        return $this->pdf(RentalPdf::noticeConfirmation($model), 'kuendigung-'.Str::slug($model->name).'.pdf');
    }

    public function saveDeposit(Request $request, int $estate, int $tenant): JsonResponse
    {
        Tenancy::settleDeposit($this->tenant($estate, $tenant), $request->validate(Tenancy::depositRules()));

        return $this->ok($this->filePayload($this->tenant($estate, $tenant)));
    }

    public function depositPdf(int $estate, int $tenant): Response
    {
        $model = $this->tenant($estate, $tenant);

        return $this->pdf(RentalPdf::deposit($model), 'kaution-'.Str::slug($model->name).'.pdf');
    }

    public function housingConfirmation(int $estate, int $tenant): Response
    {
        $model = $this->tenant($estate, $tenant);

        return $this->pdf(RentalPdf::housingConfirmation($model), 'wohnungsgeberbestaetigung-'.Str::slug($model->name).'.pdf');
    }

    // ── Lease texts ──────────────────────────────────────────────────────

    public function leaseTexts(int $estate): JsonResponse
    {
        return $this->ok($this->leasePayload($this->find($estate)));
    }

    public function saveLeaseTexts(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        LeaseTexts::save($property, $request->validate(LeaseTexts::rules()));

        return $this->ok($this->leasePayload($property));
    }

    public function resetLeaseTexts(int $estate): JsonResponse
    {
        $property = $this->find($estate);
        LeaseTexts::reset($property);

        return $this->ok($this->leasePayload($property));
    }

    /**
     * @return array<string, mixed>
     */
    private function leasePayload(RealEstate $property): array
    {
        $labels = LeaseTexts::placeholders();

        return LeaseTexts::for($property) + [
            'customised' => LeaseTexts::isCustomised($property),
            'templates' => array_values(LeaseTexts::annexTemplates()),
            'placeholders' => array_map(fn (string $key) => ['key' => $key, 'label' => $labels[$key]], array_keys($labels)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unitsPayload(RealEstate $property): array
    {
        $overview = Units::overview($property);
        $person = fn (?RealEstateTenant $tenant) => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name, 'move_in_on' => $tenant->move_in_on->toDateString(), 'move_out_on' => $tenant->move_out_on?->toDateString()] : null;

        return [
            'units' => array_map(fn (array $row) => $row['unit']->only(['id', 'name', 'kind', 'floor', 'area', 'rooms', 'target_rent', 'notes']) + [
                'tenant' => $person($row['tenant']),
                'next' => $person($row['next']),
                'rent' => $row['rent'],
                'per_area' => $row['per_area'],
                'vacant_since' => $row['vacant_since']?->toDateString(),
                'status' => $row['status'],
            ], $overview['units']),
            'rent' => $overview['rent'],
            'vacant' => $overview['vacant'],
            'lettable' => $overview['lettable'],
            'without_unit' => $overview['without_unit'],
            'kinds' => RealEstateUnit::kindLabels(),
            'owners' => array_map(fn (array $row) => $row['owner']->only(['id', 'name', 'address', 'share']) + ['received' => $row['received']], Units::rentPerOwner($property, (int) today()->year)),
            'tight_market' => (bool) $property->tight_market,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function filePayload(RealEstateTenant $tenant): array
    {
        $rent = $tenant->rentOn(today()->max($tenant->move_in_on));
        $settlement = $tenant->depositSettlement;
        $next = Tenancy::nextTenant($tenant);

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'unit' => $tenant->unit,
            'unit_id' => $tenant->unit_id,
            'email' => $tenant->email,
            'phone' => $tenant->phone,
            'area' => $tenant->area ?: $tenant->rentedUnit?->area,
            'move_in_on' => $tenant->move_in_on->toDateString(),
            'move_out_on' => $tenant->move_out_on?->toDateString(),
            'cold_rent' => $rent['cold'],
            'advance' => $rent['advance'],
            'monthly_total' => round($rent['cold'] + $rent['advance'], 2),
            'deposit' => $tenant->deposit,
            'deposit_paid_on' => $tenant->deposit_paid_on?->toDateString(),
            'rent_adjustment' => $tenant->rent_adjustment,
            'local_rent' => $tenant->realEstate->local_rent,
            'arrears' => Tenancy::arrears($tenant),
            'notice' => $tenant->notice_received_on ? ['received_on' => $tenant->notice_received_on->toDateString(), 'by' => $tenant->notice_by, 'pdf' => $tenant->notice_by !== 'landlord' && $tenant->move_out_on !== null] : null,
            'new_address' => $tenant->new_address,
            'changes' => array_values($tenant->rentChanges->reverse()->map(fn (RealEstateRentChange $change) => [
                'id' => $change->id,
                'kind' => $change->kind,
                'status' => $change->status,
                'effective_on' => $change->effective_on->toDateString(),
                'consent_until' => $change->consent_until?->toDateString(),
                'lawsuit_until' => $change->lawsuit_until?->toDateString(),
                'old_cold_rent' => $change->old_cold_rent,
                'new_cold_rent' => $change->new_cold_rent,
                'old_advance' => $change->old_advance,
                'new_advance' => $change->new_advance,
                'pdf' => $change->kind !== RealEstateRentChange::INDEX,
            ])->all()),
            'settlement' => $settlement ? [
                'settled_on' => $settlement->settled_on->toDateString(),
                'deposit' => $settlement->deposit,
                'interest' => $settlement->interest,
                'retained' => $settlement->retained,
                'deductions' => $settlement->deductions ?? [],
                'paid_out_on' => $settlement->paid_out_on?->toDateString(),
                'notes' => $settlement->notes,
                'payout' => $settlement->payout(),
            ] : null,
            'checklist' => Tenancy::checklist($tenant),
            'timeline' => Tenancy::timeline($tenant),
            'handovers' => array_values($tenant->handovers->map(fn (RealEstateHandover $handover) => ['id' => $handover->id, 'kind' => $handover->kind, 'date' => Carbon::parse((string) $handover->handed_over_on)->toDateString()])->all()),
            'next_tenant' => $next ? ['id' => $next->id, 'name' => $next->name] : null,
            'kinds' => collect(RealEstateRentChange::kindLabels())->only(RentIncrease::kinds())->all(),
            'kind_labels' => RealEstateRentChange::kindLabels(),
            'status_labels' => RealEstateRentChange::statusLabels(),
            'reasons' => RentIncrease::reasonLabels(),
            'notice_by' => RealEstateTenant::noticeByLabels(),
        ];
    }

    private function pdf(string $content, string $name): Response
    {
        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'"']);
    }

    private function find(int $id): RealEstate
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return RealEstate::query()->visibleTo($this->user(), $household->id)->find($id) ?? abort(404);
    }

    private function unit(RealEstate $property, int $id): RealEstateUnit
    {
        return $property->units()->find($id) ?? abort(404);
    }

    private function tenant(int $estate, int $id): RealEstateTenant
    {
        return RealEstateTenant::where('real_estate_id', $this->find($estate)->id)->with(['realEstate.owners', 'rentChanges', 'depositSettlement', 'rentedUnit', 'handovers'])->find($id) ?? abort(404);
    }

    private function change(RealEstateTenant $tenant, int $id): RealEstateRentChange
    {
        return $tenant->rentChanges()->find($id) ?? abort(404);
    }
}
