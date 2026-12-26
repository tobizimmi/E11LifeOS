<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Estimated tax effect of a property in a year (German income tax, simplified):
 * letting – rent against depreciation (§ 7 Abs. 4 EStG), interest, maintenance and running
 * costs (Anlage V), including the 15 % rule for renovation right after the purchase (§ 6
 * Abs. 1 Nr. 1a EStG); living in it – craftsman services (§ 35a Abs. 3 EStG) and energy
 * renovation (§ 35c EStG). Mixed use is split by the let share. Not tax advice.
 */
class RealEstateTax
{
    public const CRAFTSMAN_RATE = 20;

    public const CRAFTSMAN_MAX = 1200;

    public const ENERGY_MAX = 40000;

    /**
     * Depreciation rate in % by year of construction.
     */
    public static function depreciationRate(?int $constructionYear): float
    {
        return BuildingDepreciation::linearRate($constructionYear);
    }

    /**
     * Purchase price with its closing costs, without the land.
     */
    public static function buildingCost(RealEstate $realEstate): float
    {
        $inherited = TaxCase::of($realEstate)->building();

        if ($inherited !== null) {
            return $inherited;
        }

        $realEstate->loadMissing('assets');
        $boughtWithIt = (float) $realEstate->assets->where('in_purchase_price', true)->sum('cost');

        return max(0, RealEstatePlan::purchase($realEstate)['total'] - $boughtWithIt) * (1 - $realEstate->land_share / 100);
    }

    /**
     * @param  bool  $planned  count the agreed rents of the whole year instead of what has come in so far (forecast)
     * @return array{year: int, rental_share: int, rental: ?array<string, mixed>, owner: ?array<string, float>, effect: float, warnings: list<string>, capitalized: bool}
     */
    public static function forYear(RealEstate $realEstate, int $year, bool $planned = false): array
    {
        $realEstate->loadMissing(['invoices.budgetItem', 'loans', 'subsidies', 'costs', 'assets', 'taxYears']);
        $share = $realEstate->rentalShare() / 100;
        $warnings = [];
        $buildingCost = self::buildingCost($realEstate);
        $classified = self::classify($realEstate, $buildingCost);

        if ($classified['capitalized'] && $share > 0) {
            $warnings[] = __('Renovation within three years of the purchase exceeds 15 % of the building costs (net). It is added to the depreciation base instead of being deducted at once.');
        }

        $rental = null;
        $owner = null;

        if ($share > 0) {
            $case = TaxCase::of($realEstate);
            $months = $case->monthsIn($year);
            $until = $case->lastDayIn($year);
            $entries = TaxEntries::of($realEstate, $year);
            // Days the owner spends in a holiday flat take their part of all costs.
            $used = TaxEntries::letShare($entries);
            $costShare = $share * $used;
            // Later costs of the building count from the year they arise.
            $baseIn = fn (int $until): float => $buildingCost + (float) $classified['capitalized_invoices']->filter(fn (RealEstateInvoice $invoice): bool => $invoice->workDate()->year <= $until)->sum('amount');
            $depreciationBase = $baseIn($year);
            ['regular' => $depreciation, 'special' => $special] = BuildingDepreciation::in($realEstate, $year, $baseIn);
            $items = (float) $realEstate->assets->where('kind', RealEstateAsset::ITEM)->sum(fn (RealEstateAsset $asset): float => $asset->depreciationIn($year)) * ($case->soldOn() ? $months / 12 : 1) * $used;
            $monument = (float) $realEstate->assets->where('kind', RealEstateAsset::MONUMENT)->sum(fn (RealEstateAsset $asset): float => $asset->depreciationIn($year));
            $interest = (float) $realEstate->loans->sum(fn (RealEstateLoan $loan): float => $loan->interestIn($year, $until) + $loan->disagioIn($year));
            [$spread, $spreadTotal] = self::spread($classified['maintenance'], $year);
            $maintenance = (float) $classified['maintenance']->filter(fn (RealEstateInvoice $invoice) => $invoice->paid_on?->year === $year && ! self::isSpread($invoice))->sum('amount');
            // Rent actually received from tenants, otherwise the planned monthly rent.
            $received = $realEstate->exists && ! $planned ? RentalAccounting::receivedIn($realEstate, $year) : 0.0;
            $rent = $received > 0 ? $received : ($planned ? self::agreedRent($realEstate, $year, $until) : null) ?? (float) $realEstate->monthly_rent * $months;
            // Single costs count when they are paid. What the tenants pay back is part of the rent received,
            // so it is a cost here as well; the planned rent is cold and leaves both out.
            $running = $realEstate->costs->isNotEmpty() ? ($until ? RunningCosts::paidBetween($realEstate, Carbon::create($year, 1, 1), $until) : ['own' => 0.0, 'recoverable' => 0.0]) : ['own' => (float) $realEstate->monthly_costs * $months, 'recoverable' => 0.0];
            $recoverable = $received > 0 ? $running['recoverable'] : 0.0;
            $costs = $running['own'] + $recoverable;
            $other = ($entries['other'] ?? 0) + ($entries['trips_km'] ?? 0) * TaxEntries::KM_RATE;
            $extraIncome = array_sum(array_intersect_key($entries, array_flip(TaxEntries::INCOME)));
            $cut = TaxEntries::cut($entries);
            // Kitchens and furniture stand in the let flat, and the owner enters only what belongs to the letting.
            $expenses = ($depreciation + $special + $monument + $interest + $maintenance + array_sum($spread) + $costs) * $costShare + $items + $other + ($entries['financing'] ?? 0) + ($entries['annuities'] ?? 0);
            $result = $rent + $extraIncome - $expenses * (1 - $cut / 100);

            if (($entries['rent_ratio'] ?? 0) >= 50 && $entries['rent_ratio'] < 66) {
                $warnings[] = __('Between 50 % and 66 % of the local rent all costs count only if the letting makes a surplus in the long run. The tax office can ask for a forecast over 30 years.');
            }

            if ($used < 1) {
                $warnings[] = __('You also use the flat yourself: only :percent % of the costs count. The tax office asks for a forecast over 30 years.', ['percent' => number_format($used * 100, 1, ',', '.')]);
            }

            if ($cut > 0) {
                $warnings[] = __('Below 50 % of the local rent the costs are cut by :percent %.', ['percent' => number_format($cut, 0, ',', '.')]);
            }

            $rental = [
                'rent' => round($rent, 2),
                'depreciation' => round($depreciation * $costShare, 2),
                'depreciation_base' => round($depreciationBase, 2),
                'interest' => round($interest * $costShare, 2),
                'maintenance' => round($maintenance * $costShare, 2),
                'costs' => round($costs * $costShare, 2),
                'costs_recoverable' => round($recoverable * $costShare, 2),
                'special' => round($special * $costShare, 2),
                'monument' => round($monument * $costShare, 2),
                'items' => round($items, 2),
                'spread' => array_map(fn (float $amount): float => round($amount * $costShare, 2), $spread),
                'spread_total' => round($spreadTotal * $costShare, 2),
                'other' => round($other, 2),
                'extra_income' => round($extraIncome, 2),
                'cut' => $cut,
                'entries' => $entries,
                'cost_share' => round($costShare * 100, 2),
                'result' => round($result, 2),
                // A loss lowers the tax, a surplus raises it.
                'effect' => round(-$result * $realEstate->tax_rate / 100, 2),
            ];
        }

        if ($share < 1) {
            $ownShare = 1 - $share;
            $labor = (float) $classified['craftsman']->filter(fn (RealEstateInvoice $invoice) => $invoice->paid_on?->year === $year)->sum('labor_amount') * $ownShare;
            $craftsman = min(self::CRAFTSMAN_MAX, $labor * self::CRAFTSMAN_RATE / 100);
            $energy = self::energyReduction($classified['energy'], $year, $ownShare);

            if ($classified['energy']->isNotEmpty() && $realEstate->construction_year && $realEstate->construction_year > now()->year - 10) {
                $warnings[] = __('§ 35c only applies to buildings older than ten years.');
                $energy = 0.0;
            }

            $owner = [
                'labor' => round($labor, 2),
                'craftsman' => round($craftsman, 2),
                'energy' => round($energy, 2),
                'effect' => round($craftsman + $energy, 2),
            ];
        }

        if ($classified['subsidised'] > 0) {
            $warnings[] = trans_choice(':count invoice belongs to a subsidised measure and is left out of § 35a/§ 35c.|:count invoices belong to subsidised measures and are left out of § 35a/§ 35c.', $classified['subsidised']);
        }

        return [
            'year' => $year,
            'rental_share' => $realEstate->rentalShare(),
            'rental' => $rental,
            'owner' => $owner,
            'effect' => round(($rental['effect'] ?? 0) + ($owner['effect'] ?? 0), 2),
            'warnings' => $warnings,
            'capitalized' => $classified['capitalized'],
        ];
    }

    /**
     * Sorts the invoices into their tax treatment.
     *
     * @return array{maintenance: Collection<int, RealEstateInvoice>, craftsman: Collection<int, RealEstateInvoice>, energy: Collection<int, RealEstateInvoice>, capitalized: bool, capitalized_amount: float, capitalized_invoices: Collection<int, RealEstateInvoice>, limit_invoices: Collection<int, RealEstateInvoice>, subsidised: int}
     */
    public static function classify(RealEstate $realEstate, float $buildingCost): array
    {
        $subsidisedItems = $realEstate->subsidies->whereIn('kind', ['grant', 'loan'])->whereNotIn('status', ['rejected'])->pluck('budget_item_id')->filter()->all();
        $maintenance = collect();
        $craftsman = collect();
        $energy = collect();
        $acquisition = collect();
        $subsidised = 0;

        $improvements = collect();

        foreach (self::withoutItems($realEstate) as $invoice) {
            $treatment = self::treatment($invoice);
            $isSubsidised = $invoice->budget_item_id && in_array($invoice->budget_item_id, $subsidisedItems, true);

            match ($treatment) {
                'acquisition' => $acquisition->push($invoice),
                'improvement' => $improvements->push($invoice),
                'maintenance', 'running' => $maintenance->push($invoice),
                'craftsman' => $isSubsidised ? null : $craftsman->push($invoice),
                'energy' => $isSubsidised ? null : $energy->push($invoice),
                default => null,
            };

            if ($isSubsidised && in_array($treatment, ['craftsman', 'energy'], true)) {
                $subsidised++;
            }

            // Renovation counts as maintenance for the let share as well.
            if (in_array($treatment, ['craftsman', 'energy'], true)) {
                $maintenance->push($invoice);
            }
        }

        // 15 % rule: renovation within three years after the purchase, compared without VAT.
        // Work that comes back every year does not count (Satz 2).
        $limitStart = TaxCase::of($realEstate)->limitStart();
        $inTime = fn (RealEstateInvoice $invoice): bool => $limitStart && ! self::isYearly($invoice)
            && $invoice->workDate()->between($limitStart, $limitStart->copy()->addYears(3));
        $withinThreeYears = $maintenance->filter($inTime);
        $counted = $withinThreeYears->concat($improvements->filter($inTime))->unique('id')->values();
        $capitalized = $buildingCost > 0 && $counted->sum(fn (RealEstateInvoice $invoice): float => FifteenPercentLimit::net($invoice)) > $buildingCost * 0.15;
        $capitalizedInvoices = $acquisition->concat($improvements)->concat($capitalized ? $withinThreeYears : [])->unique('id')->values();

        if ($capitalized) {
            $maintenance = $maintenance->reject(fn (RealEstateInvoice $invoice) => $withinThreeYears->contains($invoice));
        }

        return [
            'maintenance' => $maintenance->unique('id')->values(),
            'craftsman' => $craftsman,
            'energy' => $energy,
            'capitalized' => $capitalized,
            'capitalized_amount' => round((float) $capitalizedInvoices->sum('amount'), 2),
            'capitalized_invoices' => $capitalizedInvoices,
            'limit_invoices' => $counted,
            'subsidised' => $subsidised,
        ];
    }

    /**
     * The invoices without the part that is depreciated on its own (a kitchen, the work on a monument).
     *
     * @return Collection<int, RealEstateInvoice>
     */
    private static function withoutItems(RealEstate $realEstate): Collection
    {
        $items = $realEstate->assets->whereNotNull('invoice_id')->groupBy('invoice_id')->map(fn (Collection $assets): float => (float) $assets->sum('cost'));

        return $realEstate->invoices->map(function (RealEstateInvoice $invoice) use ($items): ?RealEstateInvoice {
            if (! $items->has($invoice->id)) {
                return $invoice;
            }

            $rest = round($invoice->amount - $items->get($invoice->id), 2);

            if ($rest < 0.01) {
                return null;
            }

            $part = clone $invoice;
            $part->net_amount = $invoice->net_amount === null ? null : round($invoice->net_amount * $rest / $invoice->amount, 2);
            $part->labor_amount = min($invoice->labor_amount, $rest);
            $part->amount = $rest;

            return $part;
        })->filter()->values();
    }

    /**
     * Larger maintenance the owner spreads over two to five years (§ 82b EStDV).
     */
    public static function isSpread(RealEstateInvoice $invoice): bool
    {
        return $invoice->spread_years !== null && $invoice->spread_years >= 2;
    }

    /**
     * The parts that count in a year by how many years ago the invoice was paid, and the whole amount
     * spread for the first time in it.
     *
     * @param  Collection<int, RealEstateInvoice>  $maintenance
     * @return array{0: array<int, float>, 1: float}
     */
    private static function spread(Collection $maintenance, int $year): array
    {
        $parts = array_fill(0, 5, 0.0);
        $total = 0.0;

        foreach ($maintenance->filter(fn (RealEstateInvoice $invoice): bool => self::isSpread($invoice) && $invoice->paid_on !== null) as $invoice) {
            $ago = $year - $invoice->paid_on->year;

            if ($ago >= 0 && $ago < min(5, $invoice->spread_years)) {
                $parts[$ago] += $invoice->amount / $invoice->spread_years;
                $total += $ago === 0 ? $invoice->amount : 0;
            }
        }

        return [$parts, $total];
    }

    /**
     * What the leases bring in a year, with the utilities only when they are a cost here as well; null without tenants.
     */
    private static function agreedRent(RealEstate $realEstate, int $year, ?Carbon $until): ?float
    {
        $tenants = $realEstate->tenants()->with('rentChanges')->get();

        if ($tenants->isEmpty()) {
            return null;
        }

        return $until === null ? 0.0 : (float) collect(range(1, $until->month))->sum(fn (int $month): float => (float) $tenants
            ->filter(fn (RealEstateTenant $tenant): bool => $tenant->livesInMonth(Carbon::create($year, $month, 1)))
            ->sum(fn (RealEstateTenant $tenant): float => $tenant->coldRentIn(Carbon::create($year, $month, 1))));
    }

    /**
     * The next ten years as things stand today: agreed rents, planned costs, known depreciation.
     *
     * @return list<array{year: int, rent: float, depreciation: float, interest: float, other: float, result: float, effect: float}>
     */
    public static function forecast(RealEstate $realEstate, int $years = 10): array
    {
        $rows = [];

        $last = TaxCase::of($realEstate)->soldOn()->year ?? PHP_INT_MAX;

        for ($year = max((int) now()->year, $realEstate->purchase_date->year ?? (int) now()->year); count($rows) < $years && $year <= $last; $year++) {
            $rental = self::forYear($realEstate, $year, planned: true)['rental'];

            if ($rental === null) {
                return [];
            }

            $depreciation = $rental['depreciation'] + $rental['special'] + $rental['monument'] + $rental['items'];
            $income = $rental['rent'] + $rental['extra_income'];
            $rows[] = [
                'year' => $year, 'rent' => round($income, 2), 'depreciation' => round($depreciation, 2), 'interest' => $rental['interest'],
                'other' => round($income - $rental['result'] - $depreciation - $rental['interest'], 2), 'result' => $rental['result'], 'effect' => $rental['effect'],
            ];
        }

        return $rows;
    }

    private static function isYearly(RealEstateInvoice $invoice): bool
    {
        return $invoice->tax_treatment === 'running' || $invoice->upkeep === RealEstateInvoice::MAINTENANCE && ($invoice->maintenance === null || $invoice->maintenance->interval_months <= 12);
    }

    /**
     * The invoice's treatment: fixed, or derived from its budget line.
     */
    public static function treatment(RealEstateInvoice $invoice): string
    {
        if ($invoice->tax_treatment !== 'auto') {
            return $invoice->tax_treatment;
        }

        $item = $invoice->budgetItem;

        return match (true) {
            ! $item => 'craftsman',
            $item->phase === 'purchase' => 'acquisition',
            $item->energy_measure => 'energy',
            default => 'craftsman',
        };
    }

    /**
     * § 35c: 7 % of the costs in the year of the measure and the next, 6 % in the third,
     * at most 40,000 € in total.
     *
     * @param  Collection<int, RealEstateInvoice>  $invoices
     */
    private static function energyReduction(Collection $invoices, int $year, float $ownShare): float
    {
        $rates = [0 => 0.07, 1 => 0.07, 2 => 0.06];
        $total = 0.0;
        $before = 0.0;

        foreach ($invoices->filter(fn (RealEstateInvoice $invoice) => $invoice->paid_on !== null) as $invoice) {
            $offset = $year - $invoice->paid_on->year;
            $cost = $invoice->amount * $ownShare;

            if (isset($rates[$offset])) {
                $total += $cost * $rates[$offset];
            }

            for ($earlier = 0; $earlier < $offset && $earlier <= 2; $earlier++) {
                $before += $cost * $rates[$earlier];
            }
        }

        return max(0, min($total, self::ENERGY_MAX - $before));
    }
}
