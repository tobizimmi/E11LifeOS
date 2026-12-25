<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use Illuminate\Support\Carbon;

/**
 * The sale of a property (§ 23 EStG): within ten years between both notary contracts the gain is
 * taxed (Anlage SO), unless the owner lived in it. The depreciation deducted raises the gain.
 */
class EstateSale
{
    /** Below this gain of a year from private sales nothing is taxed. */
    public const EXEMPT = 1000;

    /**
     * The contract of the purchase; for an inheritance or a gift the one of the previous owner.
     */
    public static function anchor(RealEstate $realEstate): ?Carbon
    {
        $profile = TaxProfile::for($realEstate);

        return ($profile->isTakenOver() ? $profile->date('previous_bought_on') : null) ?? $profile->date('contract_on') ?? $realEstate->purchase_date?->copy();
    }

    /**
     * @return ?array{sold_on: string, contract_on: string, tax_free_from: string, tax_free: bool, reason: ?string, price: float, costs: float, purchase: float, additions: float, depreciation: float, gain: float, taxable: float, effect: float, exempt: bool}
     */
    public static function for(RealEstate $realEstate): ?array
    {
        $profile = TaxProfile::for($realEstate);
        $contract = $profile->date('sale_contract_on') ?? $realEstate->sold_on;
        $anchor = self::anchor($realEstate);

        if ($realEstate->sold_on === null || $contract === null || $anchor === null) {
            return null;
        }

        $realEstate->loadMissing(['invoices.budgetItem', 'invoices.maintenance', 'subsidies', 'units.uses', 'taxYears']);
        $buildingCost = RealEstateTax::buildingCost($realEstate);
        $classified = RealEstateTax::classify($realEstate, $buildingCost);
        $added = array_filter(RealEstateTax::additions($realEstate, $classified), fn (int $year) => $year <= $realEstate->sold_on->year, ARRAY_FILTER_USE_KEY);
        $depreciation = 0.0;

        foreach (BuildingDepreciation::schedule($realEstate, $buildingCost, $added, $realEstate->sold_on->year) as $year => $row) {
            $depreciation += ($row['building'] + $row['special'] + $row['monument']) * LetShare::for($realEstate, $year)->let;
        }

        $purchase = RealEstatePlan::purchase($realEstate)['total'] - $profile->amount('inventory_amount');
        $gain = $profile->amount('sale_price') - $profile->amount('sale_costs') - $purchase - array_sum($added) + $depreciation;
        $freeFrom = $anchor->copy()->addYearsNoOverflow(10)->addDay();
        $reason = match (true) {
            $contract->gte($freeFrom) => __('More than ten years between both notary contracts.'),
            $realEstate->usage === RealEstate::OWNER => __('Lived in by yourself in the year of the sale and the two years before.'),
            default => null,
        };
        $taxable = $reason === null ? round($gain, 2) : 0.0;
        $isExempt = $taxable > 0 && $taxable < self::EXEMPT;

        return [
            'sold_on' => $realEstate->sold_on->toDateString(),
            'contract_on' => $contract->toDateString(),
            'tax_free_from' => $freeFrom->toDateString(),
            'tax_free' => $reason !== null || $isExempt,
            'reason' => $reason ?? ($isExempt ? __('Gains below 1,000 € a year stay tax-free.') : null),
            'price' => $profile->amount('sale_price'),
            'costs' => $profile->amount('sale_costs'),
            'purchase' => round($purchase, 2),
            'additions' => round(array_sum($added), 2),
            'depreciation' => round($depreciation, 2),
            'gain' => round($gain, 2),
            'taxable' => $isExempt ? 0.0 : $taxable,
            'effect' => $isExempt || $taxable <= 0 ? 0.0 : round(-$taxable * $realEstate->tax_rate / 100, 2),
            'exempt' => $isExempt,
        ];
    }
}
