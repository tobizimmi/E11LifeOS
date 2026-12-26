<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\RealEstateInvoice;
use Illuminate\Support\Carbon;

/**
 * The 15 % limit (§ 6 Abs. 1 Nr. 1a EStG): when repairs and renovation within three years of the purchase
 * cost more than 15 % of the building without VAT, they are depreciated instead of deducted at once.
 */
class FifteenPercentLimit
{
    /**
     * Null when nothing is let or the purchase is unknown.
     *
     * @return array{limit: float, used: float, left: float, percent: float, ends_on: Carbon, over: bool, open: bool, planned: float, over_with_plan: bool, invoices: list<array{id: int, vendor: string, date: string, gross: float, net: float, assumed: bool}>}|null
     */
    public static function of(RealEstate $realEstate): ?array
    {
        $building = RealEstateTax::buildingCost($realEstate);

        if ($realEstate->rentalShare() === 0 || ! ($start = TaxCase::of($realEstate)->limitStart()) || $building <= 0) {
            return null;
        }

        $realEstate->loadMissing(['invoices.budgetItem', 'budgetItems.invoices', 'subsidies', 'assets']);
        $counted = RealEstateTax::classify($realEstate, $building)['limit_invoices'];
        $limit = round($building * 0.15, 2);
        $used = round((float) $counted->sum(fn (RealEstateInvoice $invoice): float => self::net($invoice)), 2);
        $endsOn = $start->copy()->addYears(3);
        $planned = $endsOn->isPast() ? 0.0 : round((float) $realEstate->budgetItems
            ->filter(fn (RealEstateBudgetItem $item): bool => $item->phase !== 'purchase' && $item->status !== 'done' && ($item->start_on === null || $item->start_on->lte($endsOn)))
            ->sum(fn (RealEstateBudgetItem $item): float => max(0, $item->planned_amount - (float) $item->invoices->sum('amount')) / 1.19), 2);

        return [
            'limit' => $limit, 'used' => $used, 'left' => round(max(0, $limit - $used), 2), 'percent' => round($used / $building * 100, 1),
            'ends_on' => $endsOn, 'over' => $used > $limit, 'open' => ! $endsOn->isPast(),
            'planned' => $planned, 'over_with_plan' => $used <= $limit && $used + $planned > $limit,
            'invoices' => $counted->sortBy(fn (RealEstateInvoice $invoice): string => $invoice->workDate()->toDateString())->map(fn (RealEstateInvoice $invoice): array => [
                'id' => $invoice->id, 'vendor' => (string) $invoice->vendor, 'date' => $invoice->workDate()->toDateString(), 'gross' => $invoice->amount,
                'net' => self::net($invoice), 'assumed' => $invoice->net_amount === null && ! $invoice->helper_id,
            ])->values()->all(),
        ];
    }

    /**
     * Without VAT: as entered, otherwise 19 % are taken off. Helpers charge no VAT.
     */
    public static function net(RealEstateInvoice $invoice): float
    {
        return round($invoice->net_amount ?? ($invoice->helper_id ? $invoice->amount : $invoice->amount / 1.19), 2);
    }
}
