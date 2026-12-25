<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use Illuminate\Support\Carbon;

/**
 * Depreciation of a building year by year (§ 7 (4), (5a), § 7a (9), § 7b, § 7h/7i EStG): linear, or
 * declining for a new building with the change to linear as soon as that is better, plus the special
 * depreciation for new rental homes and for monuments. All figures are for the whole property.
 */
class BuildingDepreciation
{
    public const SPECIAL_RATE = 5.0;

    /** Years in which the special depreciation for new rental homes is possible. */
    public const SPECIAL_YEARS = 4;

    /** Costs per m² of living area that count at most, and above which there is none at all. */
    public const SPECIAL_MAX_PER_SQM = 4000;

    public const SPECIAL_LIMIT_PER_SQM = 5200;

    public const DECLINING_RATE = 5.0;

    /**
     * The rate that applies in %: entered, or by the year of construction.
     */
    public static function rate(RealEstate $realEstate): float
    {
        return TaxProfile::for($realEstate)->amount('depreciation_rate') ?: RealEstateTax::depreciationRate($realEstate->construction_year);
    }

    /**
     * First day of depreciation: bought and finished.
     */
    public static function startsOn(RealEstate $realEstate): ?Carbon
    {
        $completed = TaxProfile::for($realEstate)->date('completed_on');

        return $realEstate->purchase_date && $completed?->gt($realEstate->purchase_date) ? $completed : $realEstate->purchase_date?->copy();
    }

    /**
     * Months of a year with depreciation, the one of the sale included.
     */
    public static function months(RealEstate $realEstate, int $year, ?Carbon $start = null): int
    {
        $start ??= self::startsOn($realEstate);
        $end = $realEstate->sold_on;

        if ($start === null || $start->year > $year || ($end !== null && $end->year < $year)) {
            return 0;
        }

        return max(0, ($end?->year === $year ? $end->month : 12) - ($start->year === $year ? $start->month : 1) + 1);
    }

    /**
     * @param  array<int, float>  $additions  later costs of the building by year
     * @return array<int, array{base: float, months: int, method: string, building: float, special: float, monument: float, left: float}>
     */
    public static function schedule(RealEstate $realEstate, float $base, array $additions, int $until): array
    {
        $start = self::startsOn($realEstate);

        if ($start === null) {
            return [];
        }

        $profile = TaxProfile::for($realEstate);
        $rate = self::rate($realEstate);
        $lifeMonths = 1200 / $rate;
        $base = $profile->isTakenOver() && $profile->amount('previous_base') > 0 ? $profile->amount('previous_base') : $base;
        $elapsed = 0;

        // Inherited or a gift: what the previous owner has written off is gone.
        if ($profile->isTakenOver() && ($previous = $profile->date('previous_bought_on')) && $previous->lt($start)) {
            $elapsed = ($start->year - $previous->year) * 12 + $start->month - $previous->month;
        }

        $additions = self::withoutMonument($profile, $additions);
        $left = max(0.0, $base - $base * $elapsed / $lifeMonths);
        // Declining and special depreciation run side by side for four years, each as if it were alone.
        $declining = $left;
        $isDeclining = $profile->is('degressive');
        $hasSpecial = self::specialPerSqm($realEstate, $base) !== null && self::specialPerSqm($realEstate, $base) <= self::SPECIAL_LIMIT_PER_SQM;
        $method = $isDeclining ? 'declining' : 'linear';
        $rows = [];

        for ($year = $start->year; $year <= $until; $year++) {
            $added = array_sum(array_filter($additions, fn (int $of) => $year === $start->year ? $of <= $year : $of === $year, ARRAY_FILTER_USE_KEY));
            $base = max(0.0, $base + $added);
            $left = max(0.0, $left + $added);
            $declining = max(0.0, $declining + $added);
            $months = self::months($realEstate, $year, $start);
            $inSpecialYears = $hasSpecial && $year - $start->year < self::SPECIAL_YEARS;
            $restMonths = max(0.0, $lifeMonths - $elapsed);
            $overRest = $restMonths > 0 ? min($left, $left / $restMonths * $months) : $left;

            if ($method === 'declining') {
                $amount = ($inSpecialYears ? $declining : $left) * self::DECLINING_RATE / 100 * $months / 12;

                if (! $inSpecialYears && $overRest > $amount) {
                    $method = 'rest';
                }
            } elseif ($method === 'linear' && $hasSpecial && ! $inSpecialYears) {
                $method = 'rest';
            }

            $amount = match ($method) {
                'rest' => $overRest,
                'declining' => $amount ?? 0.0,
                default => $base * $rate / 100 * $months / 12,
            };
            $amount = min($left, $amount);
            $special = $inSpecialYears && $months > 0 ? min($left - $amount, min($base, self::SPECIAL_MAX_PER_SQM * $profile->amount('special_area')) * self::SPECIAL_RATE / 100) : 0.0;
            $left = max(0.0, $left - $amount - $special);
            $declining = max(0.0, $declining - $amount);
            $elapsed += $months;

            $rows[$year] = [
                'base' => round($base, 2), 'months' => $months, 'method' => $method, 'building' => $amount, 'special' => $special,
                'monument' => self::monument($realEstate, $year), 'left' => round($left, 2),
            ];
            unset($amount);
        }

        return $rows;
    }

    /**
     * Building costs per m² for the special depreciation; null when it is not used.
     */
    public static function specialPerSqm(RealEstate $realEstate, float $base): ?float
    {
        $profile = TaxProfile::for($realEstate);

        return $profile->is('special_7b') && $profile->amount('special_area') > 0 ? $base / $profile->amount('special_area') : null;
    }

    /**
     * Certified costs of a monument or in a redevelopment area: 9 % for eight years, 7 % for four.
     */
    private static function monument(RealEstate $realEstate, int $year): float
    {
        $profile = TaxProfile::for($realEstate);
        $ago = $profile->text('monument') !== null ? $year - (int) $profile->number('monument_year') : -1;

        return match (true) {
            $ago < 0 || $ago > 11 || ($realEstate->sold_on !== null && $realEstate->sold_on->year < $year) => 0.0,
            default => $profile->amount('monument_amount') * ($ago < 8 ? 0.09 : 0.07),
        };
    }

    /**
     * The certified amount has its own depreciation and leaves the costs of the building.
     *
     * @param  array<int, float>  $additions
     * @return array<int, float>
     */
    private static function withoutMonument(TaxProfile $profile, array $additions): array
    {
        $certified = $profile->text('monument') !== null ? $profile->amount('monument_amount') : 0.0;
        ksort($additions);

        foreach ($additions as $year => $amount) {
            $part = min($certified, max(0.0, $amount));
            $additions[$year] = $amount - $part;
            $certified -= $part;
        }

        return $additions;
    }
}
