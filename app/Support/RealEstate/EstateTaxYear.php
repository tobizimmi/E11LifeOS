<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateOwner;
use App\Models\RealEstateTaxNotice;
use App\Models\RealEstateTaxYear;
use App\Models\User;
use App\Support\Life\PublicHolidays;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A tax year of all let properties: the result of each Anlage V, the forecast until the end of the
 * year, prepayments, the check of the assessment, and closing a year once the return is handed in.
 */
class EstateTaxYear
{
    // ── One property ─────────────────────────────────────────────────────

    /**
     * The result until 31 December: rent still to come from the leases and invoices still to be paid.
     *
     * @param  array<string, mixed>  $tax
     * @return ?array{result: float, effect: float, rent_open: float, invoices_open: float}
     */
    public static function forecast(RealEstate $realEstate, array $tax): ?array
    {
        if ($tax['rental'] === null || $tax['year'] !== (int) today()->year) {
            return null;
        }

        $open = $tax['income_planned'] ? 0.0 : RentIncome::open($realEstate, $tax['year']);
        $shares = LetShare::for($realEstate, $tax['year']);
        $classified = RealEstateTax::classify($realEstate, RealEstateTax::buildingCost($realEstate));
        $invoices = round((float) $classified['maintenance']->concat($classified['immediate'])->concat($classified['low_value'])->concat($classified['financing'])->concat($classified['other'])
            ->reject(fn (RealEstateInvoice $invoice) => $invoice->isPaid())
            ->filter(fn (RealEstateInvoice $invoice) => ($invoice->due_on ?? $invoice->invoice_date)->year <= $tax['year'])
            ->sum(fn (RealEstateInvoice $invoice) => $invoice->amount / max(1, (int) $invoice->spread_years) * $shares->ofInvoice($invoice)), 2);
        $result = round($tax['rental']['result'] + $open - $invoices, 2);

        return ['result' => $result, 'effect' => round(-$result * $realEstate->tax_rate / 100, 2), 'rent_open' => $open, 'invoices_open' => $invoices];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function entryRules(string $prefix = ''): array
    {
        $rules = [];

        foreach (array_keys(RealEstateTaxYear::entryLabels()) as $key) {
            $rules[$prefix.$key] = ['nullable', 'numeric', $key === 'settlement' ? 'min:-100000000' : 'min:0', 'max:100000000'];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $data  validated; what is left out stays as it is
     */
    public static function saveEntries(RealEstate $realEstate, int $year, array $data): void
    {
        $row = self::row($realEstate, $year);
        $entries = array_merge($row->entries ?? [], array_intersect_key($data, RealEstateTaxYear::entryLabels()));
        $row->entries = array_filter(array_map(fn (mixed $value) => round((float) $value, 2), $entries), fn (float $value) => $value !== 0.0) ?: null;
        $row->save();
        $realEstate->unsetRelation('taxYears');
    }

    /**
     * Keeps the figures as they were handed in; later changes are shown against them.
     */
    public static function close(RealEstate $realEstate, int $year): void
    {
        $row = self::row($realEstate, $year);
        $row->fill(['frozen' => AnlageV::snapshot($realEstate, RealEstateTax::forYear($realEstate, $year)), 'frozen_on' => today()])->save();
        $realEstate->unsetRelation('taxYears');
    }

    public static function reopen(RealEstate $realEstate, int $year): void
    {
        self::row($realEstate, $year)->fill(['frozen' => null, 'frozen_on' => null])->save();
        $realEstate->unsetRelation('taxYears');
    }

    private static function row(RealEstate $realEstate, int $year): RealEstateTaxYear
    {
        return RealEstateTaxYear::firstOrNew(['real_estate_id' => $realEstate->id, 'year' => $year]);
    }

    // ── All properties ───────────────────────────────────────────────────

    /**
     * @return array{rows: list<array{property: RealEstate, result: float, effect: float, forecast: ?float, closed_on: ?Carbon, changed: bool, warnings: int, owners: list<array{name: string, share: float, result: float}>}>, total: float, effect: float, forecast: ?float, filed: float, sales: list<array{property: RealEstate, sale: array<string, mixed>}>, owners: array<string, float>}
     */
    public static function overview(User $user, int $householdId, int $year): array
    {
        $rows = [];
        $sales = [];
        $owners = [];
        $filed = 0.0;

        foreach (self::properties($user, $householdId) as $property) {
            $tax = RealEstateTax::forYear($property, $year);
            $sale = $property->sold_on?->year === $year ? EstateSale::for($property) : null;

            if ($sale !== null) {
                $sales[] = ['property' => $property, 'sale' => $sale];
            }

            if ($tax['rental'] === null || (AnlageV::lines($property, $tax) === [])) {
                continue;
            }

            $closed = $property->taxYears->firstWhere('year', $year);
            $isClosed = $closed?->frozen_on !== null;
            $result = $tax['rental']['result'];
            $filed += $isClosed ? (float) ($closed->frozen['result'] ?? $result) : $result;
            $parts = array_values($property->owners->map(fn (RealEstateOwner $owner) => ['name' => $owner->name, 'share' => $owner->share, 'result' => round($result * $owner->share / 100, 2)])->all());

            foreach ($parts as $part) {
                $owners[$part['name']] = round(($owners[$part['name']] ?? 0) + $part['result'], 2);
            }

            $rows[] = [
                'property' => $property, 'result' => $result, 'effect' => $tax['rental']['effect'], 'forecast' => self::forecast($property, $tax)['result'] ?? null,
                'closed_on' => $closed?->frozen_on, 'changed' => $isClosed && AnlageV::changes($property, $tax, $closed) !== [], 'warnings' => count($tax['warnings']), 'owners' => $parts,
            ];
        }

        $isCurrent = $year === (int) today()->year;

        return [
            'rows' => $rows,
            'total' => round(array_sum(array_column($rows, 'result')), 2),
            'effect' => round(array_sum(array_column($rows, 'effect')), 2),
            'forecast' => $isCurrent && $rows !== [] ? round(array_sum(array_column($rows, 'forecast')), 2) : null,
            'filed' => round($filed, 2),
            'sales' => $sales,
            'owners' => $owners,
        ];
    }

    /**
     * Properties that are owned and at least partly let.
     *
     * @return Collection<int, RealEstate>
     */
    private static function properties(User $user, int $householdId): Collection
    {
        return RealEstateLink::properties($user, $householdId)->whereIn('status', ['purchased', 'renovation', 'done'])
            ->load(['invoices.budgetItem', 'invoices.maintenance', 'loans.extras', 'loans.corrections', 'subsidies', 'costs', 'units.uses', 'owners', 'tenants', 'taxYears'])->values();
    }

    public static function notice(User $user, int $householdId, int $year): RealEstateTaxNotice
    {
        return RealEstateTaxNotice::firstOrNew(['user_id' => $user->id, 'household_id' => $householdId, 'year' => $year]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function noticeRules(string $prefix = ''): array
    {
        $amount = ['nullable', 'numeric', 'min:-100000000', 'max:100000000'];

        return [
            $prefix.'prepayment' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            $prefix.'prepayment_income' => $amount,
            $prefix.'notice_on' => ['nullable', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            $prefix.'notice_income' => $amount,
            $prefix.'objection_on' => ['nullable', 'date', 'after_or_equal:'.$prefix.'notice_on', 'before:2100-01-01'],
            $prefix.'under_review' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Compares the prepayments with the forecast. Losses of a property bought in the year do not count
     * for them yet (§ 37 (3) EStG).
     *
     * @param  array<string, mixed>  $overview
     * @return ?array{dates: list<string>, next: ?string, yearly: float, assumed: ?float, expected: float, difference: ?float, tax: ?float, ignored: float, advice: ?string}
     */
    public static function prepayments(RealEstateTaxNotice $notice, array $overview): ?array
    {
        if ($notice->prepayment === null && $notice->prepayment_income === null) {
            return null;
        }

        $ignored = 0.0;
        $expected = 0.0;
        $weighted = 0.0;

        foreach ($overview['rows'] as $row) {
            $result = $row['forecast'] ?? $row['result'];

            if ($result < 0 && $row['property']->purchase_date?->year === $notice->year) {
                $ignored += $result;

                continue;
            }

            $expected += $result;
            $weighted += $row['property']->tax_rate;
        }

        $counted = count(array_filter($overview['rows'], fn (array $row) => ! (($row['forecast'] ?? $row['result']) < 0 && $row['property']->purchase_date?->year === $notice->year)));
        $rate = ($counted > 0 ? $weighted / $counted : (float) collect($overview['rows'])->avg(fn (array $row) => $row['property']->tax_rate)) / 100;
        $dates = self::prepaymentDates($notice->year);
        $difference = $notice->prepayment_income === null ? null : round($expected - $notice->prepayment_income, 2);
        $tax = $difference === null ? null : round($difference * $rate, 2);

        return [
            'dates' => $dates,
            'next' => collect($dates)->first(fn (string $day) => $day >= today()->toDateString()),
            'yearly' => round((float) $notice->prepayment * 4, 2),
            'assumed' => $notice->prepayment_income,
            'expected' => round($expected, 2),
            'difference' => $difference,
            'tax' => $tax,
            'ignored' => round($ignored, 2),
            // Small differences are not worth a letter.
            'advice' => $tax === null || abs($tax) < 100 ? null : ($tax < 0 ? 'lower' : 'save'),
        ];
    }

    /**
     * Compares the assessment with what was handed in, and until when an objection is possible.
     *
     * @return ?array{announced_on: string, objection_until: string, days_left: int, filed: float, assessed: ?float, difference: ?float, matches: ?bool, objected: bool, under_review: bool}
     */
    public static function assessment(RealEstateTaxNotice $notice, float $filed, string $state = ''): ?array
    {
        if ($notice->notice_on === null) {
            return null;
        }

        $announced = self::announcedOn($notice->notice_on, $state);
        $until = Carbon::parse(self::objectionUntil($notice, $state));
        $difference = $notice->notice_income === null ? null : round($notice->notice_income - $filed, 2);

        return [
            'announced_on' => $announced->toDateString(),
            'objection_until' => $until->toDateString(),
            'days_left' => (int) today()->diffInDays($until),
            'filed' => $filed,
            'assessed' => $notice->notice_income,
            'difference' => $difference,
            // The form has whole euros.
            'matches' => $difference === null ? null : abs($difference) < 1,
            'objected' => $notice->objection_on !== null,
            'under_review' => $notice->under_review,
        ];
    }

    /**
     * @return list<string>
     */
    public static function prepaymentDates(int $year): array
    {
        return array_map(fn (string $day) => $year.'-'.$day, ['03-10', '06-10', '09-10', '12-10']);
    }

    /**
     * One month after the letter counts as received.
     */
    public static function objectionUntil(RealEstateTaxNotice $notice, string $state = ''): string
    {
        return self::workday(self::announcedOn($notice->notice_on ?? today(), $state)->copy()->addMonthNoOverflow(), $state)->toDateString();
    }

    /**
     * Since 2025 a letter counts as received on the fourth day, before on the third (§ 122 (2) AO).
     */
    private static function announcedOn(Carbon $written, string $state): Carbon
    {
        return self::workday($written->copy()->addDays($written->year >= 2025 ? 4 : 3), $state);
    }

    /**
     * A deadline on a weekend or holiday ends on the next working day (§ 108 (3) AO).
     */
    private static function workday(Carbon $day, string $state): Carbon
    {
        while ($day->isWeekend() || isset(PublicHolidays::for($day->year, $state)[$day->toDateString()])) {
            $day->addDay();
        }

        return $day;
    }
}
