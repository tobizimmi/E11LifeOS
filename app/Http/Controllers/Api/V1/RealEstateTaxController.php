<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateUnit;
use App\Support\RealEstate\EstateTaxPage;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\InvoiceKinds;
use App\Support\RealEstate\TaxProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Mobile API for the tax of a property: Anlage V line by line, invoices and special cases, closing a
 * year, and the tax year of all properties. Changes answer with the page they belong to.
 */
class RealEstateTaxController extends ApiController
{
    // ── One property ─────────────────────────────────────────────────────

    public function show(int $estate, int $year): JsonResponse
    {
        return $this->page($this->find($estate), $year);
    }

    public function profile(Request $request, int $estate, int $year): JsonResponse
    {
        $property = $this->find($estate);
        TaxProfile::save($property, $request->validate(TaxProfile::rules(), attributes: TaxProfile::attributeNames()));

        return $this->page($this->find($estate), $year);
    }

    public function entries(Request $request, int $estate, int $year): JsonResponse
    {
        $property = $this->find($estate);
        EstateTaxYear::saveEntries($property, $year, $request->validate(EstateTaxYear::entryRules()));

        return $this->page($property, $year);
    }

    /**
     * How a flat was used in the year; without a kind it was simply let.
     */
    public function unitUse(Request $request, int $estate, int $year, int $unit): JsonResponse
    {
        $property = $this->find($estate);
        EstateTaxPage::saveUse(RealEstateUnit::where('real_estate_id', $property->id)->find($unit) ?? abort(404), $year, $request->validate(EstateTaxPage::useRules()));

        return $this->page($property, $year);
    }

    public function invoice(Request $request, int $estate, int $year, int $invoice): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(EstateTaxPage::invoiceRules($property));
        EstateTaxPage::saveInvoice(RealEstateInvoice::where('real_estate_id', $property->id)->find($invoice) ?? abort(404), $data);

        return $this->page($property, $year);
    }

    /**
     * Treatment and useful life for "What is it?".
     */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'string', 'max:30'], 'amount' => ['nullable', 'numeric']]);

        return $this->ok(InvoiceKinds::suggest($data['kind'], (float) ($data['amount'] ?? 0)));
    }

    public function close(int $estate, int $year): JsonResponse
    {
        $property = $this->find($estate);
        abort_if($year > (int) today()->year, 422, __('A year can only be closed once it has begun.'));
        EstateTaxYear::close($property, $year);

        return $this->page($property, $year);
    }

    public function reopen(int $estate, int $year): JsonResponse
    {
        $property = $this->find($estate);
        EstateTaxYear::reopen($property, $year);

        return $this->page($property, $year);
    }

    public function pdf(int $estate, int $year): Response
    {
        return response(EstateTaxPage::pdf($this->find($estate), $year), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="anlage-v-'.$year.'.pdf"']);
    }

    // ── All properties ───────────────────────────────────────────────────

    public function year(int $year): JsonResponse
    {
        return $this->yearPage($year);
    }

    public function notice(Request $request, int $year): JsonResponse
    {
        $data = $request->validate(EstateTaxYear::noticeRules());
        $notice = EstateTaxYear::notice($this->user(), $this->household()->id, $year);
        $notice->fill($data)->save();

        return $this->yearPage($year);
    }

    private function yearPage(int $year): JsonResponse
    {
        $household = $this->household();
        $overview = EstateTaxYear::overview($this->user(), $household->id, $year);
        $notice = EstateTaxYear::notice($this->user(), $household->id, $year);

        return $this->ok([
            'year' => $year,
            'total' => $overview['total'],
            'effect' => $overview['effect'],
            'forecast' => $overview['forecast'],
            'properties' => array_map(fn (array $row) => [
                'id' => $row['property']->id, 'name' => $row['property']->name, 'result' => $row['result'], 'effect' => $row['effect'], 'forecast' => $row['forecast'],
                'closed_on' => $row['closed_on']?->toDateString(), 'changed' => $row['changed'], 'warnings' => $row['warnings'],
            ], $overview['rows']),
            'owners' => array_map(fn (string $name, float $result) => ['name' => $name, 'result' => $result], array_keys($overview['owners']), $overview['owners']),
            'sales' => array_map(fn (array $row) => ['id' => $row['property']->id, 'name' => $row['property']->name] + $row['sale'], $overview['sales']),
            'notice' => [
                'prepayment' => $notice->prepayment, 'prepayment_income' => $notice->prepayment_income, 'notice_on' => $notice->notice_on?->toDateString(),
                'notice_income' => $notice->notice_income, 'objection_on' => $notice->objection_on?->toDateString(), 'under_review' => $notice->under_review,
            ],
            'prepayments' => EstateTaxYear::prepayments($notice, $overview),
            'assessment' => EstateTaxYear::assessment($notice, $overview['filed'], $this->state($overview)),
        ]);
    }

    /**
     * Holidays differ by state; the tax office is usually where the properties are.
     *
     * @param  array<string, mixed>  $overview
     */
    private function state(array $overview): string
    {
        return (string) ($overview['rows'][0]['property']->state ?? '');
    }

    private function page(RealEstate $property, int $year): JsonResponse
    {
        return $this->ok(['id' => $property->id, 'name' => $property->name, 'options' => EstateTaxPage::options()] + EstateTaxPage::for($property, $year));
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    private function find(int $id): RealEstate
    {
        return RealEstate::query()->visibleTo($this->user(), $this->household()->id)->find($id) ?? abort(404);
    }
}
