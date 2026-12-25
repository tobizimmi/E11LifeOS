<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateOwner;
use App\Models\RealEstateTaxYear;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUnitUse;
use App\Support\PdfTheme;
use Illuminate\Validation\Rule;

/**
 * Everything the tax page of a property shows in a year (web, app and the fill-in help), and the tax
 * fields of its invoices and flats.
 */
class EstateTaxPage
{
    /**
     * @return array<string, mixed>
     */
    public static function for(RealEstate $realEstate, int $year): array
    {
        $tax = RealEstateTax::forYear($realEstate, $year);
        $realEstate->loadMissing(['owners', 'tenants']);
        $closed = $realEstate->taxYears->firstWhere('year', $year);
        $isClosed = $closed?->frozen_on !== null;
        $result = $tax['rental']['result'] ?? null;

        return [
            'year' => $year,
            'years' => self::years($realEstate),
            'tax_rate' => $realEstate->tax_rate,
            'let_percent' => $tax['rental_share'],
            'effect' => $tax['effect'],
            'rental' => $tax['rental'],
            'owner' => $tax['owner'],
            'warnings' => $tax['warnings'],
            'details' => $tax['rental'] ? AnlageV::details($realEstate, $year) : [],
            'lines' => AnlageV::lines($realEstate, $tax),
            'forecast' => EstateTaxYear::forecast($realEstate, $tax),
            'depreciation' => $tax['depreciation'],
            'assets' => $tax['assets'],
            'fifteen' => $tax['fifteen'],
            'owners' => $result === null ? [] : array_values($realEstate->owners->map(fn (RealEstateOwner $owner) => ['name' => $owner->name, 'share' => $owner->share, 'result' => round($result * $owner->share / 100, 2)])->all()),
            'sale' => EstateSale::for($realEstate),
            'closed_on' => $closed?->frozen_on?->toDateString(),
            'changes' => $isClosed ? AnlageV::changes($realEstate, $tax, $closed) : [],
            'entries' => array_map(fn (string $key) => $closed?->entry($key) ?: null, array_combine(array_keys(RealEstateTaxYear::entryLabels()), array_keys(RealEstateTaxYear::entryLabels()))),
            'profile' => TaxProfile::toArray($realEstate),
            'units' => array_values($realEstate->units->map(fn (RealEstateUnit $unit) => [
                'id' => $unit->id, 'name' => $unit->name, 'kind' => $unit->kind, 'area' => $unit->area, 'let_percent' => (int) round(LetShare::ofUnit($unit, $year) * 100),
                'use' => ($use = $unit->useIn($year)) ? ['kind' => $use->kind, 'months' => $use->months, 'let_days' => $use->let_days, 'own_days' => $use->own_days, 'income' => $use->income] : null,
            ])->all()),
            'invoices' => array_values($realEstate->invoices->map(fn (RealEstateInvoice $invoice) => self::invoice($invoice->setRelation('realEstate', $realEstate)))->all()),
        ];
    }

    /**
     * From the purchase to next year; closed and planned years stay reachable.
     *
     * @return list<int>
     */
    public static function years(RealEstate $realEstate): array
    {
        $now = (int) today()->year;

        return range(min($realEstate->purchase_date->year ?? $now, $now), $now + 1);
    }

    /**
     * @return array<string, mixed>
     */
    public static function invoice(RealEstateInvoice $invoice): array
    {
        $treatment = RealEstateTax::treatment($invoice);

        // § 35a and § 35c are for the own home; in a let property the same work is maintenance.
        if ($invoice->realEstate->usage === RealEstate::RENTAL && in_array($treatment, ['craftsman', 'energy'], true)) {
            $treatment = 'maintenance';
        }

        return [
            'id' => $invoice->id, 'vendor' => $invoice->vendor, 'notes' => $invoice->notes, 'amount' => $invoice->amount,
            'invoice_date' => $invoice->invoice_date?->toDateString(), 'paid_on' => $invoice->paid_on?->toDateString(),
            'tax_treatment' => $invoice->tax_treatment, 'treatment' => $treatment, 'treatment_label' => self::treatmentLabel($treatment),
            'work_done_on' => $invoice->work_done_on?->toDateString(), 'spread_years' => $invoice->spread_years, 'useful_life' => $invoice->useful_life, 'unit_id' => $invoice->unit_id,
        ];
    }

    private static function treatmentLabel(string $treatment): string
    {
        return RealEstateInvoice::taxTreatmentLabels()[$treatment] ?? $treatment;
    }

    /**
     * Choices for the forms.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        $list = fn (array $labels): array => array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label], array_keys($labels), $labels);

        return [
            'treatments' => $list(RealEstateInvoice::taxTreatmentLabels()),
            'kinds' => array_map(fn (string $key, array $row) => ['key' => $key] + $row, array_keys(InvoiceKinds::all()), InvoiceKinds::all()),
            'uses' => $list(RealEstateUnitUse::kindLabels()),
            'entries' => $list(RealEstateTaxYear::entryLabels()),
            'acquired_by' => $list(self::acquisitionLabels()),
            'monuments' => $list(self::monumentLabels()),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function acquisitionLabels(): array
    {
        return [TaxProfile::PURCHASE => __('Purchase'), TaxProfile::INHERITANCE => __('Inheritance'), TaxProfile::GIFT => __('Gift')];
    }

    /**
     * @return array<string, string>
     */
    public static function monumentLabels(): array
    {
        return [TaxProfile::MONUMENT => __('Listed building (§ 7i)'), TaxProfile::REDEVELOPMENT => __('Redevelopment area (§ 7h)')];
    }

    // ── Invoices and flats ───────────────────────────────────────────────

    /**
     * @return array<string, list<mixed>>
     */
    public static function invoiceRules(RealEstate $realEstate, string $prefix = ''): array
    {
        return [
            $prefix.'tax_treatment' => ['required', Rule::in(RealEstateInvoice::TAX_TREATMENTS)],
            $prefix.'work_done_on' => ['nullable', 'date', 'after:1950-01-01', 'before:2100-01-01'],
            $prefix.'spread_years' => ['nullable', 'integer', 'min:2', 'max:5'],
            $prefix.'useful_life' => ['nullable', 'integer', 'min:1', 'max:50'],
            $prefix.'unit_id' => ['nullable', Rule::in($realEstate->units()->pluck('id')->all())],
        ];
    }

    /**
     * Fields that do not belong to the treatment are emptied, so they have no hidden effect.
     *
     * @param  array<string, mixed>  $data  validated
     */
    public static function saveInvoice(RealEstateInvoice $invoice, array $data): void
    {
        $invoice->fill(array_map(fn (mixed $value) => $value === '' ? null : $value, $data));
        $treatment = RealEstateTax::treatment($invoice);

        if (! in_array($treatment, ['maintenance', 'craftsman', 'energy'], true)) {
            $invoice->spread_years = null;
        }

        if ($treatment !== 'asset') {
            $invoice->useful_life = null;
        }

        $invoice->save();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function useRules(string $prefix = ''): array
    {
        $days = ['nullable', 'integer', 'min:0', 'max:366'];

        return [
            $prefix.'kind' => ['nullable', Rule::in(RealEstateUnitUse::KINDS)],
            $prefix.'months' => ['nullable', 'integer', 'min:1', 'max:12'],
            $prefix.'let_days' => $days,
            $prefix.'own_days' => $days,
            $prefix.'income' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /**
     * Without a kind the flat was simply let and nothing is kept.
     *
     * @param  array<string, mixed>  $data  validated
     */
    public static function saveUse(RealEstateUnit $unit, int $year, array $data): void
    {
        $data = array_map(fn (mixed $value) => $value === '' ? null : $value, $data);

        if (empty($data['kind'])) {
            $unit->uses()->where('year', $year)->delete();
        } else {
            $isHoliday = $data['kind'] === RealEstateUnitUse::HOLIDAY;
            RealEstateUnitUse::updateOrCreate(['unit_id' => $unit->id, 'year' => $year], [
                'kind' => $data['kind'], 'months' => $isHoliday ? null : ($data['months'] ?? null),
                'let_days' => $isHoliday ? ($data['let_days'] ?? null) : null, 'own_days' => $isHoliday ? ($data['own_days'] ?? null) : null, 'income' => $isHoliday ? ($data['income'] ?? null) : null,
            ]);
        }

        $unit->unsetRelation('uses');
    }

    // ── Fill-in help ─────────────────────────────────────────────────────

    /**
     * Anlage V field by field, to type it into ELSTER or a tax program.
     */
    public static function pdf(RealEstate $realEstate, int $year): string
    {
        $page = self::for($realEstate, $year);
        abort_if($page['rental'] === null, 404);

        return PdfTheme::render(view('real-estate.pdf.tax', ['realEstate' => $realEstate, 'page' => $page])->render(), footer: false);
    }
}
