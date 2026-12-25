<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateTaxYear;
use App\Models\RealEstateUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Estimated tax effect of a property in a year (German income tax, simplified):
 * letting – income against depreciation, interest, maintenance and other costs (Anlage V), including
 * the 15 % rule for renovation right after the purchase (§ 6 Abs. 1 Nr. 1a EStG); living in it –
 * craftsman services (§ 35a Abs. 3 EStG) and energy renovation (§ 35c EStG). Mixed use is split by
 * the let share or the area of the flats ({@see LetShare}). Not tax advice.
 */
class RealEstateTax
{
    public const CRAFTSMAN_RATE = 20;

    public const CRAFTSMAN_MAX = 1200;

    public const ENERGY_MAX = 40000;

    /** Euros per kilometre driven to the property. */
    public const TRAVEL_RATE = 0.30;

    /** A discount up to this share of the loan counts at once when the interest is fixed for five years. */
    private const DISCOUNT_AT_ONCE = 0.05;

    /**
     * Depreciation rate in % by year of construction.
     */
    public static function depreciationRate(?int $constructionYear): float
    {
        return match (true) {
            $constructionYear !== null && $constructionYear < 1925 => 2.5,
            $constructionYear !== null && $constructionYear >= 2023 => 3.0,
            default => 2.0,
        };
    }

    /**
     * What the building itself cost: price and closing costs without the land and without furniture bought with it.
     */
    public static function buildingCost(RealEstate $realEstate): float
    {
        $total = RealEstatePlan::purchase($realEstate)['total'] - TaxProfile::for($realEstate)->amount('inventory_amount');

        return max(0.0, $total) * (1 - $realEstate->land_share / 100);
    }

    /**
     * @return array{year: int, rental_share: int, rental: ?array<string, float>, owner: ?array<string, float>, effect: float, warnings: list<string>, capitalized: bool, income: ?array<string, float>, income_planned: bool, spread: array<int, float>, assets: list<array{label: string, bought_on: ?string, cost: float, life: int, amount: float, left: float}>, depreciation: ?array{base: float, months: int, method: string, building: float, special: float, monument: float, left: float}, fifteen: ?array{limit: float, used: float, left: float, until: string, exceeded: bool, open: bool}, cheap_percent: ?float}
     */
    public static function forYear(RealEstate $realEstate, int $year): array
    {
        $realEstate->loadMissing(['invoices.budgetItem', 'invoices.maintenance', 'loans', 'subsidies', 'costs', 'units.uses', 'taxYears']);
        $shares = LetShare::for($realEstate, $year);
        $share = $shares->let;
        $entries = $realEstate->taxYears->firstWhere('year', $year) ?? new RealEstateTaxYear;
        $warnings = [];
        $buildingCost = self::buildingCost($realEstate);
        $classified = self::classify($realEstate, $buildingCost);

        if ($classified['capitalized'] && $share > 0) {
            $warnings[] = __('Renovation within three years of the purchase exceeds 15 % of the building costs (net). It is added to the depreciation base instead of being deducted at once.');
        }

        $rental = null;
        $owner = null;
        $income = null;
        $isPlanned = false;
        $row = null;
        $spread = [];
        $assets = [];
        $cheap = ['percent' => null];

        if ($share > 0) {
            $months = self::monthsOwned($realEstate, $year);
            $schedule = BuildingDepreciation::schedule($realEstate, $buildingCost, self::additions($realEstate, $classified), $year);
            $row = $schedule[$year] ?? null;
            $paid = fn (Collection $invoices): float => (float) $invoices->filter(fn (RealEstateInvoice $invoice) => $invoice->paid_on?->year === $year)->sum(fn (RealEstateInvoice $invoice) => $invoice->amount * $shares->ofInvoice($invoice));
            $assets = self::assets($realEstate, $classified['asset'], $year);
            $lowValue = $paid($classified['low_value']);
            $interest = self::interest($realEstate, $year);
            $spread = self::spread($realEstate, $classified['maintenance'], $year, $shares);
            $maintenance = $paid($classified['maintenance']->filter(fn (RealEstateInvoice $invoice) => $invoice->spread_years === null)) + $paid($classified['immediate']);
            // Rent actually received from tenants, otherwise the planned monthly rent.
            $income = $realEstate->exists ? RentIncome::in($realEstate, $year) : ['total' => 0.0, 'flats' => 0.0, 'rooms' => 0.0, 'garages' => 0.0, 'relatives' => 0.0, 'utilities' => 0.0, 'relatives_utilities' => 0.0];
            $guests = round((float) $realEstate->units->sum(fn (RealEstateUnit $unit) => $unit->useIn($year)->income ?? 0), 2);
            $income['flats'] += $guests;
            $income['total'] += $guests;
            $received = $income['total'];

            if ($received <= 0) {
                $isPlanned = true;
                $income['total'] = $income['flats'] = round((float) $realEstate->monthly_rent * $months, 2);
            }

            $rent = $income['total'];
            $other = ['garage' => $entries->entry('garage'), 'settlement' => $entries->entry('settlement'), 'grants' => $entries->entry('grants'), 'other_income' => $entries->entry('other_income')];
            // Single costs count when they are paid. What the tenants pay back is part of the rent received,
            // so it is a cost here as well; the planned rent is cold and leaves both out.
            $running = $realEstate->costs->isNotEmpty() ? self::runningCosts($realEstate, $year) : ['own' => (float) $realEstate->monthly_costs * $months, 'recoverable' => 0.0];
            $recoverable = $received > 0 ? $running['recoverable'] : 0.0;
            $costs = $running['own'] + $recoverable;
            $building = $row['building'] ?? 0.0;
            $special = ($row['special'] ?? 0.0) + ($row['monument'] ?? 0.0);
            $assetSum = (float) collect($assets)->sum('amount') + $lowValue;
            $financing = $paid($classified['financing']);
            $rest = $paid($classified['other']) + $entries->entry('travel_km') * self::TRAVEL_RATE + $entries->entry('other_costs');
            $expenses = ($building + $special + $interest + $costs) * $share + $assetSum + $maintenance + array_sum($spread) + $financing + $rest;
            $cheap = $realEstate->exists ? RentIncome::cheap($realEstate, $year) : ['share' => 0.0, 'percent' => null, 'check' => [], 'reduced' => []];
            $reduction = $expenses * $cheap['share'];
            $result = $rent + array_sum($other) - $expenses + $reduction;

            $rental = [
                'rent' => round($rent, 2),
                'other_income' => round(array_sum($other), 2),
                'depreciation' => round($building * $share, 2),
                'depreciation_base' => $row['base'] ?? round($buildingCost, 2),
                'depreciation_rate' => BuildingDepreciation::rate($realEstate),
                'special' => round(($row['special'] ?? 0.0) * $share, 2),
                'monument' => round(($row['monument'] ?? 0.0) * $share, 2),
                'assets' => round($assetSum, 2),
                'interest' => round($interest * $share, 2),
                'maintenance' => round($maintenance + array_sum($spread), 2),
                'costs' => round($costs * $share, 2),
                'costs_recoverable' => round($recoverable * $share, 2),
                'financing' => round($financing, 2),
                'other' => round($rest, 2),
                'reduction' => round($reduction, 2),
                'expenses' => round($expenses, 2),
                'result' => round($result, 2),
                // A loss lowers the tax, a surplus raises it.
                'effect' => round(-$result * $realEstate->tax_rate / 100, 2),
            ];
            array_push($warnings, ...self::rentalWarnings($realEstate, $year, $classified, $cheap, $buildingCost));
        }

        if ($shares->own > 0) {
            $labor = (float) $classified['craftsman']->filter(fn (RealEstateInvoice $invoice) => $invoice->paid_on?->year === $year)->sum(fn (RealEstateInvoice $invoice) => $invoice->labor_amount * $shares->ownOfInvoice($invoice));
            $craftsman = min(self::CRAFTSMAN_MAX, $labor * self::CRAFTSMAN_RATE / 100);
            $energy = self::energyReduction($classified['energy'], $year, $shares->own);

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
            'rental_share' => (int) round($share * 100),
            'rental' => $rental,
            'owner' => $owner,
            'effect' => round(($rental['effect'] ?? 0) + ($owner['effect'] ?? 0), 2),
            'warnings' => $warnings,
            'capitalized' => $classified['capitalized'],
            'income' => $income,
            'income_planned' => $isPlanned,
            'spread' => $spread,
            'assets' => $assets,
            'depreciation' => $row,
            'fifteen' => $share > 0 ? $classified['fifteen'] : null,
            'cheap_percent' => $cheap['percent'],
        ];
    }

    /**
     * Sorts the invoices into their tax treatment.
     *
     * @return array{maintenance: Collection<int, RealEstateInvoice>, craftsman: Collection<int, RealEstateInvoice>, energy: Collection<int, RealEstateInvoice>, acquisition: Collection<int, RealEstateInvoice>, asset: Collection<int, RealEstateInvoice>, low_value: Collection<int, RealEstateInvoice>, immediate: Collection<int, RealEstateInvoice>, financing: Collection<int, RealEstateInvoice>, other: Collection<int, RealEstateInvoice>, capitalized: bool, capitalized_amount: float, subsidised: int, fifteen: ?array{limit: float, used: float, left: float, until: string, exceeded: bool, open: bool}}
     */
    public static function classify(RealEstate $realEstate, float $buildingCost): array
    {
        $subsidisedItems = $realEstate->subsidies->whereIn('kind', ['grant', 'loan'])->whereNotIn('status', ['rejected'])->pluck('budget_item_id')->filter()->all();
        $groups = array_map(fn () => collect(), array_flip(['maintenance', 'craftsman', 'energy', 'acquisition', 'asset', 'low_value', 'immediate', 'financing', 'other']));
        $subsidised = 0;

        foreach ($realEstate->invoices as $invoice) {
            $treatment = self::treatment($invoice);
            $isRenovation = in_array($treatment, ['craftsman', 'energy'], true);

            if ($isRenovation && $invoice->budget_item_id && in_array($invoice->budget_item_id, $subsidisedItems, true)) {
                $subsidised++;
            } elseif ($treatment !== 'none') {
                $groups[$treatment === 'extension' ? 'acquisition' : $treatment]->push($invoice);
            }

            // Renovation counts as maintenance for the let share as well.
            if ($isRenovation) {
                $groups['maintenance']->push($invoice);
            }
        }

        // 15 % rule: renovation within three years after the purchase, compared without VAT.
        // Work that comes back every year does not count (Satz 2), the day of the work decides.
        $profile = TaxProfile::for($realEstate);
        $anchor = $profile->isTakenOver() ? $profile->date('previous_bought_on') : $realEstate->purchase_date;
        $until = $anchor?->copy()->addYears(3);
        $withinThreeYears = $groups['maintenance']->filter(fn (RealEstateInvoice $invoice) => $anchor && $until && ! self::isYearly($invoice) && $invoice->workDate()->between($anchor, $until));
        $used = $withinThreeYears->sum('amount') / 1.19;
        $limit = $buildingCost * 0.15;
        $capitalized = $buildingCost > 0 && $used > $limit;

        if ($capitalized) {
            $groups['maintenance'] = $groups['maintenance']->reject(fn (RealEstateInvoice $invoice) => $withinThreeYears->contains($invoice))->values();
            $groups['acquisition'] = $groups['acquisition']->concat($withinThreeYears)->values();
        }

        return $groups + [
            'capitalized' => $capitalized,
            'capitalized_amount' => round((float) $groups['acquisition']->sum('amount'), 2),
            'subsidised' => $subsidised,
            'fifteen' => $until && $limit > 0 ? ['limit' => round($limit, 2), 'used' => round($used, 2), 'left' => round(max(0, $limit - $used), 2), 'until' => $until->toDateString(), 'exceeded' => $capitalized, 'open' => $until->gte(today())] : null,
        ];
    }

    private static function isYearly(RealEstateInvoice $invoice): bool
    {
        return $invoice->upkeep === RealEstateInvoice::MAINTENANCE && ($invoice->maintenance === null || $invoice->maintenance->interval_months <= 12);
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
     * Costs that raise the depreciation base by the year from which they do; grants lower it.
     *
     * @param  array{acquisition: Collection<int, RealEstateInvoice>}&array<string, mixed>  $classified
     * @return array<int, float>
     */
    public static function additions(RealEstate $realEstate, array $classified): array
    {
        $years = [];

        foreach ($classified['acquisition'] as $invoice) {
            $years[$invoice->workDate()->year] = ($years[$invoice->workDate()->year] ?? 0) + $invoice->amount;
        }

        foreach ($realEstate->taxYears as $entries) {
            if ($entries->entry('building_grants') > 0) {
                $years[$entries->year] = ($years[$entries->year] ?? 0) - $entries->entry('building_grants');
            }
        }

        return $years;
    }

    /**
     * Assets with their own depreciation (fitted kitchen, furniture …), each month from the purchase on.
     *
     * @param  Collection<int, RealEstateInvoice>  $invoices
     * @return list<array{label: string, bought_on: ?string, cost: float, life: int, amount: float, left: float}>
     */
    private static function assets(RealEstate $realEstate, Collection $invoices, int $year): array
    {
        $rows = [];
        $profile = TaxProfile::for($realEstate);
        $add = function (string $label, ?Carbon $from, float $cost, int $life, \Closure $share) use (&$rows, $realEstate, $year): void {
            if ($from === null || $from->year > $year || $life < 1) {
                return;
            }

            $deducted = 0.0;
            $amount = 0.0;

            for ($current = $from->year; $current <= $year; $current++) {
                $months = BuildingDepreciation::months($realEstate, $current, $from);
                $part = min($cost - $deducted, $cost / ($life * 12) * $months);
                $deducted += $part;
                $amount = $part;
            }

            if ($amount > 0.004) {
                $rows[] = ['label' => $label, 'bought_on' => $from->toDateString(), 'cost' => round($cost, 2), 'life' => $life, 'amount' => round($amount * $share(), 2), 'left' => round(max(0, $cost - $deducted), 2)];
            }
        };
        $shares = LetShare::for($realEstate, $year);

        if ($profile->amount('inventory_amount') > 0) {
            $add(__('Furniture bought with the property'), $realEstate->purchase_date?->copy(), $profile->amount('inventory_amount'), $profile->number('inventory_life') ?? 10, fn () => $shares->let);
        }

        foreach ($invoices as $invoice) {
            $add(trim((string) $invoice->notes) ?: $invoice->vendor, $invoice->workDate(), $invoice->amount, $invoice->useful_life ?? 10, fn () => $shares->ofInvoice($invoice));
        }

        return $rows;
    }

    /**
     * Interest paid, plus the discount kept back by the bank: up to 5 % at once, the rest over the fixed period.
     */
    private static function interest(RealEstate $realEstate, int $year): float
    {
        $sold = $realEstate->sold_on;

        if ($sold !== null && $sold->year < $year) {
            return 0.0;
        }

        return (float) $realEstate->loans->sum(fn (RealEstateLoan $loan) => self::discount($loan, $year) + ($sold?->year === $year && $loan->startsOn() !== null
            ? $loan->plan()->totals(Carbon::create($year, 1, 1), $sold->copy()->startOfMonth())['interest']
            : $loan->interestIn($year)));
    }

    public static function discount(RealEstateLoan $loan, int $year): float
    {
        $paid = $loan->discount_on ?? $loan->startsOn();

        if (! $loan->discount || $paid === null || $paid->year > $year) {
            return 0.0;
        }

        $atOnce = $loan->fixed_years >= 5 ? min($loan->discount, $loan->amount * self::DISCOUNT_AT_ONCE) : 0.0;
        $months = max(1, $loan->fixed_years * 12);
        $elapsed = max(0, ($year - $paid->year) * 12 - $paid->month + 1);
        $inYear = max(0, min(12 - ($paid->year === $year ? $paid->month - 1 : 0), $months - $elapsed));

        return round(($paid->year === $year ? $atOnce : 0.0) + ($loan->discount - $atOnce) / $months * $inYear, 2);
    }

    /**
     * Maintenance spread over two to five years (§ 82b EStDV) by the year it comes from; what is left
     * when the property is sold counts in that year.
     *
     * @param  Collection<int, RealEstateInvoice>  $invoices
     * @return array<int, float>
     */
    private static function spread(RealEstate $realEstate, Collection $invoices, int $year, LetShare $shares): array
    {
        $sums = [];

        foreach ($invoices as $invoice) {
            $from = $invoice->paid_on?->year;
            $years = (int) $invoice->spread_years;

            if ($years < 2 || $from === null || $year < $from || $year >= $from + $years || ($realEstate->sold_on && $realEstate->sold_on->year < $year)) {
                continue;
            }

            $parts = $realEstate->sold_on?->year === $year ? $from + $years - $year : 1;
            $sums[$from] = ($sums[$from] ?? 0) + round($invoice->amount / $years * $parts * $shares->ofInvoice($invoice), 2);
        }

        krsort($sums);

        return $sums;
    }

    /**
     * @return array{own: float, recoverable: float}
     */
    private static function runningCosts(RealEstate $realEstate, int $year): array
    {
        $until = Carbon::create($year, 12, 31);

        return match (true) {
            $realEstate->sold_on === null || $realEstate->sold_on->gte($until) => RunningCosts::paidIn($realEstate, $year),
            $realEstate->sold_on->year < $year => ['own' => 0.0, 'recoverable' => 0.0],
            default => RunningCosts::paidBetween($realEstate, Carbon::create($year, 1, 1), $realEstate->sold_on),
        };
    }

    /**
     * @param  array<string, mixed>  $classified
     * @param  array{check: list<string>, reduced: list<string>}&array<string, mixed>  $cheap
     * @return list<string>
     */
    private static function rentalWarnings(RealEstate $realEstate, int $year, array $classified, array $cheap, float $buildingCost): array
    {
        $warnings = [];
        $profile = TaxProfile::for($realEstate);
        $perSqm = BuildingDepreciation::specialPerSqm($realEstate, $buildingCost);

        foreach ($cheap['reduced'] as $name) {
            $warnings[] = __(':name pays less than half of the usual rent: only the paid share of the costs counts.', ['name' => $name]);
        }

        foreach ($cheap['check'] as $name) {
            $warnings[] = __(':name pays between 50 and 66 % of the usual rent: all costs count only if a forecast over 30 years shows a surplus.', ['name' => $name]);
        }

        if ($classified['low_value']->contains(fn (RealEstateInvoice $invoice) => $invoice->paid_on?->year === $year && ! InvoiceKinds::isLowValue($invoice->amount))) {
            $warnings[] = __('An item over 800 € net is marked as low-value. It has to be depreciated over its useful life unless the invoice contains several items.');
        }

        if ($perSqm !== null && $perSqm > BuildingDepreciation::SPECIAL_LIMIT_PER_SQM) {
            $warnings[] = __('The building costs :amount € per m², more than 5,200 €: there is no special depreciation under § 7b.', ['amount' => number_format($perSqm, 0, ',', '.')]);
        }

        if ($perSqm !== null && $realEstate->sold_on && $realEstate->purchase_date && $realEstate->sold_on->lt($realEstate->purchase_date->copy()->addYears(10))) {
            $warnings[] = __('Sold within ten years: the special depreciation under § 7b is taken back for all years.');
        }

        if ($realEstate->usage === RealEstate::RENTAL && $realEstate->units->contains(fn (RealEstateUnit $unit) => $unit->kind === RealEstateUnit::OWN && $unit->useIn($year) === null)) {
            $warnings[] = __('A flat is marked as used by yourself. Enter its use for the year so that its costs are left out.');
        }

        if ($realEstate->units->contains(fn (RealEstateUnit $unit) => $unit->useIn($year)?->kind === 'holiday')) {
            $warnings[] = $realEstate->units->contains(fn (RealEstateUnit $unit) => $unit->useIn($year)?->kind === 'holiday' && $unit->useIn($year)->own_days > 0)
                ? __('Holiday flat with own use: the costs are split by days, and the tax office asks for a forecast over 30 years. Anlage V-FeWo is needed as well.')
                : __('A holiday flat also needs Anlage V-FeWo.');
        }

        $grants = (float) $realEstate->subsidies->where('kind', 'grant')->filter(fn ($subsidy) => $subsidy->isSecured() && ($subsidy->paid_on ?? $subsidy->approved_on)?->year === $year)->sum('amount');
        $entries = $realEstate->taxYears->firstWhere('year', $year);

        if ($grants > 0 && ! $entries?->entry('grants') && ! $entries?->entry('building_grants')) {
            $warnings[] = __('Grants of :amount € were approved or paid this year. Enter them under “Further figures” – for maintenance they are income, for construction they lower the depreciation.', ['amount' => number_format($grants, 2, ',', '.')]);
        }

        if ($profile->isTakenOver() && $profile->amount('previous_base') <= 0) {
            $warnings[] = __('Inherited or received as a gift: enter the depreciation base of the previous owner, their figures go on.');
        }

        return $warnings;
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

    public static function monthsOwned(RealEstate $realEstate, int $year): int
    {
        return $realEstate->purchase_date ? BuildingDepreciation::months($realEstate, $year, $realEstate->purchase_date) : 0;
    }
}
