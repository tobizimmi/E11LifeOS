<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateAsset;

/**
 * What the sale of a property leaves and what the tax office takes of it (§ 23 EStG, Anlage SO).
 */
class SaleGain
{
    /**
     * Up to this gain from private sales in a year nothing is taxed; above it, all of it.
     */
    public const FREE_LIMIT = 1000;

    /**
     * Null until the sale is entered.
     *
     * @return array{year: int, price: float, costs: float, purchase: float, added: float, written: float, gain: float, share: float, taxable: float, tax: float, reason: ?string, contract_on: ?string, sale_contract_on: string, free_from: ?string, debt: float, left: float}|null
     */
    public static function of(RealEstate $realEstate): ?array
    {
        $case = TaxCase::of($realEstate);
        $sold = $case->soldOn();
        $saleContract = $case->date('sale_contract_on') ?? $sold;

        if ($sold === null || $saleContract === null || $case->number('sale_price') <= 0) {
            return null;
        }

        $building = RealEstateTax::buildingCost($realEstate);
        $added = RealEstateTax::classify($realEstate, $building)['capitalized_amount'] + (float) $realEstate->assets->where('kind', RealEstateAsset::MONUMENT)->sum('cost');
        // Only what has lowered the taxable income comes back on top.
        $written = $case->written() * $realEstate->rentalShare() / 100;

        for ($year = $realEstate->purchase_date->year ?? $sold->year; $year <= $sold->year; $year++) {
            $rental = RealEstateTax::forYear($realEstate, $year)['rental'];
            $written += $rental === null ? 0 : $rental['depreciation'] + $rental['special'] + $rental['monument'];
        }

        $price = $case->number('sale_price');
        $costs = $case->number('sale_costs');
        $gain = round($price - $costs - $case->cost() - $added + $written, 2);
        $freeFrom = EstateOutlook::taxFreeFrom($realEstate);
        $longHeld = $freeFrom !== null && $saleContract->gte($freeFrom);
        // The part lived in stays free when it was the owner's home until the end.
        $share = $longHeld ? 0.0 : ($case->ownUse() ? $realEstate->rentalShare() / 100 : 1.0);
        $taxable = round($gain * $share, 2);
        $small = $share > 0 && $taxable > 0 && $taxable < self::FREE_LIMIT;
        $tax = $small ? 0.0 : round(max(0, $taxable) * $realEstate->tax_rate / 100, 2);
        $debt = round((float) $realEstate->loans->sum(fn ($loan): float => $loan->balance($sold)), 2);

        return [
            'year' => $saleContract->year, 'price' => round($price, 2), 'costs' => round($costs, 2), 'purchase' => round($case->cost(), 2), 'added' => round($added, 2), 'written' => round($written, 2), 'gain' => $gain,
            'share' => $share, 'taxable' => $small ? 0.0 : $taxable, 'tax' => $tax,
            'reason' => match (true) {
                $longHeld => __('More than ten years between the two contracts: no tax.'),
                $share <= 0 => __('Your own home until the end: no tax.'),
                $small => __('Below 1,000 € a year: no tax, if you had no other private sales.'),
                $taxable <= 0 => __('A loss. It only counts against gains from other private sales.'),
                default => null,
            },
            'contract_on' => $case->contractOn()?->toDateString(), 'sale_contract_on' => $saleContract->toDateString(), 'free_from' => $freeFrom?->toDateString(),
            'debt' => $debt, 'left' => round($price - $costs - $debt - $tax, 2),
        ];
    }
}
