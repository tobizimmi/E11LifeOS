<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Models\RealEstateInvoice;
use App\Support\RealEstate\AnnexV;
use App\Support\RealEstate\AnnexVDetails;
use App\Support\RealEstate\BuildingDepreciation;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\FifteenPercentLimit;
use App\Support\RealEstate\FiledYear;
use App\Support\RealEstate\PropertyTaxInput;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\SaleGain;
use App\Support\RealEstate\TaxCase;
use App\Support\RealEstate\TaxCatalogue;
use App\Support\RealEstate\TaxEntries;
use App\Support\Tax\TaxFillIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The tax of a property for the mobile app; changes answer with the recalculated page.
 */
class RealEstateTaxController extends ApiController
{
    public function show(Request $request, int $estate): JsonResponse
    {
        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    public function setEntry(Request $request, int $estate): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'value' => ['present', 'nullable', 'string', 'max:30']]);
        $year = $this->year($request);

        if (! TaxEntries::set($this->find($estate), $year, $data['key'], (string) $data['value'])) {
            throw ValidationException::withMessages(['value' => __('Please enter an amount.')]);
        }

        return $this->ok($this->page($this->find($estate), $year));
    }

    /**
     * Inherited, gifted or sold.
     */
    public function special(Request $request, int $estate): JsonResponse
    {
        TaxCase::save($this->find($estate), $request->validate(TaxCase::rules(), attributes: TaxCase::attributes()));

        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    /**
     * The figure of another tax program for a line.
     */
    public function compare(Request $request, int $estate): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'value' => ['present', 'nullable', 'string', 'max:30']]);
        $year = $this->year($request);

        if (! AnnexVDetails::compare($this->find($estate), $year, $data['key'], (string) $data['value'])) {
            throw ValidationException::withMessages(['value' => __('Please enter an amount.')]);
        }

        return $this->ok($this->page($this->find($estate), $year));
    }

    // ── All properties ───────────────────────────────────────────────────

    public function taxYear(Request $request): JsonResponse
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return $this->ok(EstateTaxYear::all($this->user(), $household->id, $this->year($request)) + ['assumed' => $this->user()->estate_prepayment['income'] ?? null, 'years' => range((int) now()->year - 5, (int) now()->year + 1)]);
    }

    public function prepayment(Request $request): JsonResponse
    {
        $data = $request->validate(['income' => ['present', 'nullable', 'numeric', 'between:-100000000,100000000']]);
        EstateTaxYear::savePrepayment($this->user(), $data['income'] === null ? null : (float) $data['income']);

        return $this->taxYear($request);
    }

    public function depreciation(Request $request, int $estate): JsonResponse
    {
        $this->find($estate)->update($request->validate(PropertyTaxInput::depreciationRules()));

        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    public function storeAsset(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        PropertyTaxInput::saveAsset($property, $request->validate(PropertyTaxInput::assetRules($property)), $this->user()->id);

        return $this->ok($this->page($this->find($estate), $this->year($request)), 201);
    }

    public function updateAsset(Request $request, int $estate, int $asset): JsonResponse
    {
        $property = $this->find($estate);
        PropertyTaxInput::saveAsset($property, $request->validate(PropertyTaxInput::assetRules($property)), $this->user()->id, $asset);

        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    public function destroyAsset(int $estate, int $asset): JsonResponse
    {
        return $this->deleted($this->find($estate)->assets()->findOrFail($asset));
    }

    public function keep(Request $request, int $estate): JsonResponse
    {
        FiledYear::keep($this->find($estate), $this->year($request));

        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    public function release(Request $request, int $estate): JsonResponse
    {
        FiledYear::release($this->find($estate), $this->year($request));

        return $this->ok($this->page($this->find($estate), $this->year($request)));
    }

    private function find(int $id): RealEstate
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return RealEstate::query()->visibleTo($this->user(), $household->id)->find($id) ?? abort(404);
    }

    private function year(Request $request): int
    {
        $year = $request->integer('year');

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }

    /**
     * @return array<string, mixed>
     */
    private function page(RealEstate $property, int $year): array
    {
        $tax = RealEstateTax::forYear($property, $year);
        $limit = FifteenPercentLimit::of($property);
        $entries = TaxEntries::of($property, $year);

        return [
            'year' => $year,
            'years' => range(min($property->purchase_date->year ?? (int) now()->year, (int) now()->year), (int) now()->year + 3),
            'rental_share' => $tax['rental_share'],
            'tax_rate' => $property->tax_rate,
            'warnings' => $tax['warnings'],
            'rental' => $tax['rental'] === null ? null : ['result' => $tax['rental']['result'], 'effect' => $tax['rental']['effect'], 'rent' => $tax['rental']['rent']],
            'owner' => $tax['owner'],
            'lines' => $tax['rental'] === null ? [] : array_map(fn (array $row): array => $row + ['text' => TaxFillIn::text($row['value'], $row['type'])], AnnexV::filled($property, $year, $tax['rental'])),
            'details' => $tax['rental'] === null ? [] : array_map(fn (array $row): array => $row + ['differs' => AnnexVDetails::differs($row['difference'])], AnnexVDetails::of($property, $year, $tax['rental'])),
            'outlook' => $year === (int) now()->year ? EstateTaxYear::forecast($property) : null,
            'special' => TaxCase::of($property)->toArray(),
            'kinds' => TaxCase::kindLabels(),
            'sale' => SaleGain::of($property),
            'limit' => $limit === null ? null : ['ends_on' => $limit['ends_on']->toDateString()] + $limit,
            'entries' => collect(TaxEntries::all())->map(fn (array $field, string $key): array => ['key' => $key, 'value' => $entries[$key] ?? null] + $field)->values()->all(),
            'depreciation' => [
                'depreciation_method' => $property->depreciation_method, 'depreciation_rate' => $property->depreciation_rate, 'special_depreciation_base' => $property->special_depreciation_base,
                'rate' => BuildingDepreciation::rate($property), 'methods' => collect(BuildingDepreciation::labels())->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values()->all(),
            ],
            'assets' => $property->assets->map(fn (RealEstateAsset $asset): array => [
                'id' => $asset->id, 'kind' => $asset->kind, 'label' => $asset->label, 'acquired_on' => $asset->acquired_on->toDateString(), 'cost' => $asset->cost, 'useful_years' => $asset->useful_years,
                'ends_on' => $asset->ends_on?->toDateString(), 'invoice_id' => $asset->invoice_id, 'in_purchase_price' => $asset->in_purchase_price, 'low_value' => $asset->isLowValue(), 'amount' => $asset->depreciationIn($year),
            ])->values()->all(),
            'invoices' => $property->invoices->sortByDesc('invoice_date')->map(fn (RealEstateInvoice $invoice): array => ['id' => $invoice->id, 'vendor' => $invoice->vendor, 'amount' => $invoice->amount, 'date' => $invoice->invoice_date->toDateString()])->values()->all(),
            'filed' => $tax['rental'] === null ? null : FiledYear::compare($property, $year, $tax['rental']),
            'catalogue' => collect(TaxCatalogue::groups())->map(fn (array $group, string $key): array => ['key' => $key] + $group + ['rows' => TaxCatalogue::grouped()[$key]])->values()->all(),
            'forecast' => $tax['rental'] === null ? [] : RealEstateTax::forecast($property),
        ];
    }
}
