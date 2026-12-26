<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * The key figures of a let property at a glance: rent, what is left after tax, yields and debt – and
 * the same for all properties together.
 */
class EstateFigures
{
    /**
     * Null while nothing is let or bought.
     *
     * @return array{rent: float, rent_expected: float, rent_received: float, arrears: float, vacant: int, costs: float, loans: float, cashflow: float, tax: float, after_tax: float, gross_yield: ?float, net_yield: ?float, equity_yield: ?float, debt: float, value: float, own: float, debt_free_on: ?string, price_per_sqm: ?float}|null
     */
    public static function of(RealEstate $realEstate): ?array
    {
        if ($realEstate->rentalShare() === 0 || in_array($realEstate->status, ['search', 'planning'], true) || TaxCase::of($realEstate)->isSold()) {
            return null;
        }

        $realEstate->loadMissing(['loans', 'costs', 'invoices', 'budgetItems.invoices', 'subsidies']);
        $today = today();
        $summary = RealEstatePlan::summary($realEstate);
        $tenants = $realEstate->tenants()->with(['rentChanges', 'payments'])->get();
        $rent = $tenants->isEmpty() ? (float) $realEstate->monthly_rent
            : (float) $tenants->filter(fn (RealEstateTenant $tenant): bool => $tenant->isActiveOn($today))->sum(fn (RealEstateTenant $tenant): float => $tenant->rentOn($today)['cold']);
        $overview = RentalAccounting::rentOverview($realEstate, (int) $today->year);
        $month = (int) $today->month;
        $costs = RunningCosts::monthlyOwn($realEstate);
        $loans = $summary['monthly']['loan'];
        $cashflow = $rent - $costs - $loans;
        // The tax of the whole year with the agreed rents, spread over its months. Positive: to be paid.
        $tax = -(RealEstateTax::forYear($realEstate, (int) $today->year, planned: true)['rental']['effect'] ?? 0) / max(1, self::monthsOwned($realEstate, (int) $today->year));
        $start = EstateOutlook::starting($realEstate);
        $debt = (float) $realEstate->loans->sum(fn (RealEstateLoan $loan): float => $loan->balance());
        $invested = $summary['expected_total'];
        $ends = $realEstate->loans->map(fn (RealEstateLoan $loan): ?Carbon => $loan->startsOn() ? $loan->plan()->endsOn() : null);

        return [
            'rent' => round($rent, 2),
            'rent_expected' => round((float) collect($overview['tenants'])->sum(fn (array $row): float => (float) ($row['months'][$month]['expected'] ?? 0)), 2),
            'rent_received' => round((float) collect($overview['tenants'])->sum(fn (array $row): float => $row['months'][$month]['paid']), 2),
            'arrears' => round((float) $tenants->filter(fn (RealEstateTenant $tenant): bool => $tenant->payments->isNotEmpty())->sum(fn (RealEstateTenant $tenant): float => Tenancy::arrears($tenant)), 2),
            'vacant' => Units::overview($realEstate)['vacant'],
            'costs' => round($costs, 2),
            'loans' => round($loans, 2),
            'cashflow' => round($cashflow, 2),
            'tax' => round($tax, 2),
            'after_tax' => round($cashflow - $tax, 2),
            'gross_yield' => $realEstate->purchase_price > 0 ? round($rent * 1200 / $realEstate->purchase_price, 2) : null,
            'net_yield' => $invested > 0 ? round(($rent - $costs) * 1200 / $invested, 2) : null,
            'equity_yield' => $realEstate->equity > 0 ? round(($cashflow - $tax) * 1200 / $realEstate->equity, 2) : null,
            'debt' => round($debt, 2),
            'value' => round($start['value'], 2),
            'own' => round($start['value'] - $debt, 2),
            // Only when every loan has a known end.
            'debt_free_on' => $ends->isNotEmpty() && ! $ends->contains(null) ? $ends->max()?->toDateString() : null,
            'price_per_sqm' => $realEstate->living_area > 0 && $invested > 0 ? round($invested / $realEstate->living_area) : null,
        ];
    }

    /**
     * @param  iterable<array<string, mixed>>  $figures  of {@see of()}
     * @return array<string, float>
     */
    public static function total(iterable $figures): array
    {
        $figures = collect($figures);

        return collect(['rent', 'rent_expected', 'rent_received', 'arrears', 'vacant', 'costs', 'loans', 'cashflow', 'tax', 'after_tax', 'debt', 'value', 'own'])
            ->mapWithKeys(fn (string $key): array => [$key => round((float) $figures->sum($key), 2)])->all();
    }

    private static function monthsOwned(RealEstate $realEstate, int $year): int
    {
        return $realEstate->purchase_date?->year === $year ? 13 - $realEstate->purchase_date->month : 12;
    }
}
