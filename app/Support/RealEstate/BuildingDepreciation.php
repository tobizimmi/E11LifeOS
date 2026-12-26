<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;

/**
 * Depreciation of the building itself: linear by its age (§ 7 Abs. 4 EStG), 5 % of what is left for new
 * homes (Abs. 5a), or the owner's own rate after an expert's report; plus the special depreciation of
 * new rental homes (§ 7b EStG).
 */
class BuildingDepreciation
{
    public const METHODS = ['linear', 'degressive', 'own'];

    public const DEGRESSIVE_RATE = 5.0;

    private const SPECIAL_RATE = 5.0;

    private const SPECIAL_YEARS = 4;

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'linear' => __('In equal parts (usual)'),
            'degressive' => __('Degressive, 5 % of the rest (new homes)'),
            'own' => __('Own rate (expert’s report on the useful life)'),
        ];
    }

    /**
     * Rate in % by year of construction.
     */
    public static function linearRate(?int $constructionYear): float
    {
        return match (true) {
            $constructionYear !== null && $constructionYear < 1925 => 2.5,
            $constructionYear !== null && $constructionYear >= 2023 => 3.0,
            default => 2.0,
        };
    }

    public static function rate(RealEstate $realEstate): float
    {
        return match ($realEstate->depreciation_method) {
            'degressive' => self::DEGRESSIVE_RATE,
            // As many years as the expert gives, not a rounded rate.
            'own' => ($years = TaxCase::of($realEstate)->reportYears()) ? 100 / $years : ($realEstate->depreciation_rate ?: self::linearRate($realEstate->construction_year)),
            default => self::linearRate($realEstate->construction_year),
        };
    }

    /**
     * @param  callable(int): float  $base  what has been spent on the building until the end of a year
     * @return array{regular: float, special: float}
     */
    public static function in(RealEstate $realEstate, int $year, callable $base): array
    {
        $start = $realEstate->purchase_date;
        $case = TaxCase::of($realEstate);

        if (! $start || $case->monthsIn($year) === 0) {
            return ['regular' => 0.0, 'special' => 0.0];
        }

        $rate = self::rate($realEstate) / 100;
        // What the one before has depreciated is gone.
        $written = $case->written();
        $regular = $special = 0.0;

        for ($current = $start->year; $current <= $year; $current++) {
            $total = $base($current);
            $left = max(0, $total - $written);
            $months = $case->monthsIn($current);
            $regular = min($left, ($realEstate->depreciation_method === 'degressive' ? $left : $total) * $rate * $months / 12);
            $special = $current < $start->year + self::SPECIAL_YEARS ? min($left - $regular, (float) $realEstate->special_depreciation_base * self::SPECIAL_RATE / 100) : 0.0;
            $written += $regular + $special;
        }

        return ['regular' => $regular, 'special' => $special];
    }
}
