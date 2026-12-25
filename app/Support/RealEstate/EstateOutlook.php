<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateDraw;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateScenario;
use App\Models\RealEstateSubsidy;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * The life of a property in numbers: what it brought since the purchase, from when it can be sold
 * tax-free and how the next ten years develop under different assumptions.
 */
class EstateOutlook
{
    public const YEARS = 10;

    public const FIELDS = ['follow_up_rate', 'vacancy_rate', 'rent_increase', 'cost_increase', 'value_increase', 'upkeep_per_sqm'];

    public const PRESETS = ['base', 'optimistic', 'pessimistic'];

    /**
     * @return array<string, string>
     */
    public static function presetLabels(): array
    {
        return ['base' => __('Expected'), 'optimistic' => __('Optimistic'), 'pessimistic' => __('Cautious')];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'follow_up_rate' => ['nullable', 'numeric', 'min:0', 'max:20'],
            $prefix.'vacancy_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            $prefix.'rent_increase' => ['required', 'numeric', 'min:-10', 'max:20'],
            $prefix.'cost_increase' => ['required', 'numeric', 'min:-10', 'max:20'],
            $prefix.'value_increase' => ['required', 'numeric', 'min:-20', 'max:20'],
            $prefix.'upkeep_per_sqm' => ['required', 'numeric', 'min:0', 'max:500'],
        ];
    }

    /**
     * @return array{follow_up_rate: ?float, vacancy_rate: float, rent_increase: float, cost_increase: float, value_increase: float, upkeep_per_sqm: float}
     */
    public static function preset(RealEstate $realEstate, string $name = 'base'): array
    {
        $loans = $realEstate->loans->filter(fn (RealEstateLoan $loan) => $loan->amount > 0);
        $expected = $loans->isNotEmpty() ? $loans->sum(fn (RealEstateLoan $loan) => $loan->amount * ($loan->follow_up_rate ?? $loan->interest_rate)) / $loans->sum('amount') : null;

        return match ($name) {
            'optimistic' => ['follow_up_rate' => $expected !== null ? max(0.0, round($expected - 1, 1)) : null, 'vacancy_rate' => 0.0, 'rent_increase' => 2.5, 'cost_increase' => 1.5, 'value_increase' => 3.0, 'upkeep_per_sqm' => 9.0],
            'pessimistic' => ['follow_up_rate' => $expected !== null ? round($expected + 2, 1) : null, 'vacancy_rate' => 6.0, 'rent_increase' => 0.5, 'cost_increase' => 3.0, 'value_increase' => 0.0, 'upkeep_per_sqm' => 15.0],
            default => ['follow_up_rate' => null, 'vacancy_rate' => 2.0, 'rent_increase' => 1.5, 'cost_increase' => 2.0, 'value_increase' => 1.5, 'upkeep_per_sqm' => 12.0],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{follow_up_rate: ?float, vacancy_rate: float, rent_increase: float, cost_increase: float, value_increase: float, upkeep_per_sqm: float}
     */
    public static function inputs(array $data): array
    {
        $number = fn (string $key): float => round((float) ($data[$key] ?? 0), 2);

        return [
            'follow_up_rate' => ($data['follow_up_rate'] ?? '') === '' ? null : $number('follow_up_rate'),
            'vacancy_rate' => $number('vacancy_rate'),
            'rent_increase' => $number('rent_increase'),
            'cost_increase' => $number('cost_increase'),
            'value_increase' => $number('value_increase'),
            'upkeep_per_sqm' => $number('upkeep_per_sqm'),
        ];
    }

    /**
     * Keeps assumptions under a name; the same name overwrites.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(RealEstate $realEstate, string $name, array $data): RealEstateScenario
    {
        return RealEstateScenario::updateOrCreate(['real_estate_id' => $realEstate->id, 'name' => trim($name)], self::inputs($data));
    }

    // ── Where the figures come from ──────────────────────────────────────

    /**
     * What the calculation starts with, each with its source.
     *
     * @return array{rent: float, rent_source: string, costs: float, costs_source: string, value: float, value_source: string, valued_on: ?Carbon, area: float, tax_rate: float, share: int}
     */
    public static function starting(RealEstate $realEstate): array
    {
        $month = today()->startOfMonth()->addMonth();
        $tenants = $realEstate->tenants()->with('rentChanges')->get();
        $leased = round((float) $tenants->filter(fn (RealEstateTenant $tenant) => $tenant->livesInMonth($month))->sum(fn (RealEstateTenant $tenant) => $tenant->rentOn($month)['cold']), 2);
        $isLet = $realEstate->rentalShare() > 0;
        $valuation = $realEstate->valuations()->reorder()->orderByDesc('valued_on')->orderByDesc('id')->first();

        return [
            'rent' => ! $isLet ? 0.0 : ($leased > 0 ? $leased : (float) $realEstate->monthly_rent),
            'rent_source' => ! $isLet ? 'none' : ($leased > 0 ? 'leases' : 'property'),
            'costs' => RunningCosts::monthlyOwn($realEstate, $month),
            'costs_source' => $realEstate->costs->isEmpty() ? 'property' : 'costs',
            'value' => (float) ($valuation->value ?? $realEstate->purchase_price),
            'value_source' => $valuation ? 'valuation' : 'price',
            'valued_on' => $valuation ? Carbon::parse($valuation->valued_on) : null,
            'area' => (float) $realEstate->living_area,
            'tax_rate' => (float) $realEstate->tax_rate,
            'share' => $realEstate->rentalShare(),
        ];
    }

    // ── The next ten years ───────────────────────────────────────────────

    /**
     * @param  array{follow_up_rate: ?float, vacancy_rate: float, rent_increase: float, cost_increase: float, value_increase: float, upkeep_per_sqm: float}  $in
     * @return array{rows: list<array{label: string, rent: float, costs: float, interest: float, principal: float, tax: float, cashflow: float, debt: float, value: float, equity: float, fixed_ends: list<string>}>, equity_now: float, equity_then: float, cashflow: float, gain: float, lowest_month: float, instalment_now: float, instalment_then: float, endless: list<string>}
     */
    public static function project(RealEstate $realEstate, array $in): array
    {
        $start = self::starting($realEstate);
        $from = today()->startOfMonth()->addMonth();
        $share = $start['share'] / 100;
        $depreciation = self::depreciation($realEstate) * $share;
        $plans = $realEstate->loans->map(fn (RealEstateLoan $loan) => ['loan' => $loan, 'plan' => LoanPlan::for($loan, $in['follow_up_rate'])]);
        $value = $start['value'];
        $rows = [];

        for ($year = 1; $year <= self::YEARS; $year++) {
            $begin = $from->copy()->addYears($year - 1);
            $end = $begin->copy()->addYear()->subDay();
            $rent = $start['rent'] * 12 * (1 - $in['vacancy_rate'] / 100) * (1 + $in['rent_increase'] / 100) ** ($year - 1);
            $costs = ($start['costs'] * 12 + $in['upkeep_per_sqm'] * $start['area']) * (1 + $in['cost_increase'] / 100) ** ($year - 1);
            $totals = $plans->map(fn (array $row) => $row['plan']->totals($begin, $end));
            $interest = (float) $totals->sum('interest');
            $principal = (float) $totals->sum('principal') + (float) $totals->sum('extra');
            $debt = (float) $plans->sum(fn (array $row) => $row['plan']->balanceOn($end->copy()->addDay()));
            $value *= 1 + $in['value_increase'] / 100;
            $tax = $share > 0 ? ($rent - ($costs + $interest) * $share - $depreciation) * $start['tax_rate'] / 100 : 0.0;

            $rows[] = [
                'label' => $begin->year === $end->year ? (string) $begin->year : $begin->year.'/'.$end->format('y'),
                'rent' => round($rent, 2),
                'costs' => round($costs, 2),
                'interest' => round($interest, 2),
                'principal' => round($principal, 2),
                'tax' => round($tax, 2),
                'cashflow' => round($rent - $costs - $interest - $principal - $tax, 2),
                'debt' => round($debt, 2),
                'value' => round($value, 2),
                'equity' => round($value - $debt, 2),
                'fixed_ends' => $plans->filter(fn (array $row) => $row['loan']->fixedUntil()?->betweenIncluded($begin, $end) && $row['plan']->balanceOn($row['loan']->fixedUntil()) > 0)
                    ->map(fn (array $row) => $row['loan']->lender)->values()->all(),
            ];
        }

        $last = $rows[count($rows) - 1];
        $equityNow = round($start['value'] - (float) $realEstate->loans->sum(fn (RealEstateLoan $loan) => $loan->balance()), 2);
        $cashflow = round(array_sum(array_column($rows, 'cashflow')), 2);
        $then = $from->copy()->addYears(self::YEARS);

        return [
            'rows' => $rows,
            'equity_now' => $equityNow,
            'equity_then' => $last['equity'],
            'cashflow' => $cashflow,
            'gain' => round($last['equity'] - $equityNow + $cashflow, 2),
            'lowest_month' => round(min(array_column($rows, 'cashflow')) / 12, 2),
            'instalment_now' => round((float) $plans->sum(fn (array $row) => $row['plan']->instalmentOn(today())), 2),
            'instalment_then' => round((float) $plans->sum(fn (array $row) => $row['plan']->instalmentOn($then)), 2),
            // Loans the instalment never pays back after the fixed period.
            'endless' => $plans->filter(fn (array $row) => $row['plan']->endsOn() === null && $row['loan']->plan()->endsOn() !== null)->map(fn (array $row) => $row['loan']->lender)->values()->all(),
        ];
    }

    /**
     * Depreciation of a full year for the whole property.
     */
    private static function depreciation(RealEstate $realEstate): float
    {
        $rental = $realEstate->rentalShare() > 0 ? RealEstateTax::forYear($realEstate, (int) today()->year)['rental'] : null;

        return ($rental['depreciation_base'] ?? 0.0) * RealEstateTax::depreciationRate($realEstate->construction_year) / 100;
    }

    // ── Since the purchase ───────────────────────────────────────────────

    /**
     * Null before the purchase or without a price.
     *
     * @return ?array{since: Carbon, rents: float, rents_estimated: bool, costs: float, repairs: float, interest: float, principal: float, running: float, invested: float, own_money: float, surplus: float, value: float, debt: float, equity: float, result: float}
     */
    public static function sincePurchase(RealEstate $realEstate): ?array
    {
        $since = $realEstate->purchase_date;

        if ($since === null || $since->isFuture() || $realEstate->purchase_price <= 0) {
            return null;
        }

        $realEstate->loadMissing(['loans', 'subsidies', 'costs']);
        $today = today();
        $months = max(0, (int) $since->diffInMonths($today));
        $received = round((float) RealEstateRentPayment::whereIn('tenant_id', $realEstate->tenants()->reorder()->select('id'))->whereDate('paid_on', '<=', $today)->sum('amount'), 2);
        $paid = $realEstate->costs->isEmpty() ? ['own' => $realEstate->monthly_costs * $months, 'recoverable' => 0.0] : RunningCosts::paidBetween($realEstate, $since, $today);
        // The rents received include the advance payments, so what the tenants pay back is a cost here too.
        $costs = round($paid['own'] + ($received > 0 ? $paid['recoverable'] : 0.0), 2);
        $rents = $received > 0 ? $received : self::expectedRents($realEstate, $since, $months);
        $invoices = RealEstateInvoice::where('real_estate_id', $realEstate->id)->whereNotNull('paid_on')->whereDate('paid_on', '<=', $today)->get();
        $repairs = round((float) $invoices->whereNotNull('upkeep')->sum('amount'), 2);
        $interest = 0.0;
        $principal = 0.0;

        foreach ($realEstate->loans as $loan) {
            foreach ($loan->plan()->rows as $row) {
                if ($row['until']->gt($today)) {
                    break;
                }

                $interest += $row['interest'];
                $principal += $row['principal'] + $row['extra'];
            }
        }

        $running = round($rents - $costs - $repairs - $interest - $principal, 2);
        $spent = RealEstatePlan::purchase($realEstate)['total'] + (float) $invoices->whereNull('upkeep')->sum('amount');
        $grants = (float) $realEstate->subsidies->where('kind', 'grant')->filter(fn (RealEstateSubsidy $subsidy) => $subsidy->status === 'paid')->sum('amount');
        $invested = round(max(0, $spent - self::paidOut($realEstate) - $grants), 2);
        $value = self::starting($realEstate)['value'];
        $debt = round((float) $realEstate->loans->filter(fn (RealEstateLoan $loan) => ! $loan->startsOn()?->isFuture())->sum(fn (RealEstateLoan $loan) => $loan->balance()), 2);

        return [
            'since' => $since,
            'rents' => $rents,
            'rents_estimated' => $received <= 0,
            'costs' => $costs,
            'repairs' => $repairs,
            'interest' => round($interest, 2),
            'principal' => round($principal, 2),
            'running' => $running,
            'invested' => $invested,
            'own_money' => round($invested + max(0, -$running), 2),
            'surplus' => max(0.0, $running),
            'value' => $value,
            'debt' => $debt,
            'equity' => round($value - $debt, 2),
            'result' => round($value - $debt + $running - $invested, 2),
        ];
    }

    /**
     * Cold rents that were due, as long as no payment has been entered.
     */
    private static function expectedRents(RealEstate $realEstate, Carbon $since, int $months): float
    {
        if ($realEstate->rentalShare() === 0) {
            return 0.0;
        }

        $tenants = $realEstate->tenants()->with('rentChanges')->get();

        if ($tenants->isEmpty()) {
            return round((float) $realEstate->monthly_rent * $months, 2);
        }

        $sum = 0.0;

        for ($month = $since->copy()->startOfMonth(); $month->lte(today()); $month->addMonth()) {
            $sum += (float) $tenants->filter(fn (RealEstateTenant $tenant) => $tenant->livesInMonth($month))->sum(fn (RealEstateTenant $tenant) => $tenant->rentOn($month)['cold']);
        }

        return round($sum, 2);
    }

    /**
     * What the banks have paid out: the draws entered for a loan, otherwise all of it once it has started.
     */
    private static function paidOut(RealEstate $realEstate): float
    {
        $draws = $realEstate->draws()->where('source', 'loan')->get()->groupBy('loan_id');

        return (float) $realEstate->loans->sum(fn (RealEstateLoan $loan) => $draws->has($loan->id)
            ? $draws->get($loan->id)->sum(fn (RealEstateDraw $draw) => $draw->actual_amount)
            : ($loan->startsOn()?->isFuture() ? 0.0 : $loan->amount));
    }

    /**
     * From when a let property can be sold without income tax (§ 23 EStG): more than ten years after the purchase.
     */
    public static function taxFreeFrom(RealEstate $realEstate): ?Carbon
    {
        return $realEstate->purchase_date?->copy()->addYearsNoOverflow(10)->addDay();
    }
}
