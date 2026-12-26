<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;

/**
 * What a change of the details does to tax and yield: the figures before and after, only where they differ.
 */
class EstateEffect
{
    /**
     * @return array<string, float|null>
     */
    public static function figures(RealEstate $realEstate): array
    {
        $realEstate = $realEstate->fresh() ?? $realEstate;
        $summary = RealEstatePlan::summary($realEstate);
        $rental = RealEstateTax::forYear($realEstate, (int) now()->year, planned: true)['rental'];
        $figures = EstateFigures::of($realEstate);

        return [
            'total' => $summary['expected_total'], 'gap' => $summary['funding']['gap'],
            'depreciation' => $rental['depreciation'] ?? null, 'limit' => FifteenPercentLimit::of($realEstate)['limit'] ?? null, 'effect' => $rental['effect'] ?? null,
            'after_tax' => $figures['after_tax'] ?? null, 'net_yield' => $figures['net_yield'] ?? null,
        ];
    }

    /**
     * @param  array<string, float|null>  $before
     * @param  array<string, float|null>  $after
     * @return list<array{key: string, label: string, before: ?float, after: ?float, unit: string, better: ?bool}>
     */
    public static function compare(array $before, array $after): array
    {
        $labels = [
            'total' => [__('Total costs'), '€', -1], 'gap' => [__('Funding gap'), '€', -1], 'depreciation' => [__('Depreciation per year'), '€', 1], 'limit' => [__('15 % limit for renovation'), '€', 1],
            'effect' => [__('Tax effect this year'), '€', 1], 'after_tax' => [__('Left per month after tax'), '€', 1], 'net_yield' => [__('Net yield'), '%', 1],
        ];
        $rows = [];

        foreach ($labels as $key => [$label, $unit, $direction]) {
            [$old, $new] = [$before[$key] ?? null, $after[$key] ?? null];

            if ($old === $new || ($old !== null && $new !== null && abs($new - $old) < ($unit === '%' ? 0.05 : 0.5))) {
                continue;
            }

            $rows[] = ['key' => $key, 'label' => $label, 'before' => $old, 'after' => $new, 'unit' => $unit, 'better' => $old === null || $new === null ? null : ($new - $old) * $direction > 0];
        }

        return $rows;
    }
}
