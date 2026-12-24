<?php

namespace App\Support\Tax;

/**
 * The German income tax tariff (§ 32a EStG) with solidarity surcharge, and the figures derived from it.
 */
class IncomeTax
{
    /**
     * Income tax in whole euros; for couples the splitting tariff.
     */
    public static function tax(float $income, int $year, bool $joint = false): float
    {
        if ($joint) {
            return 2 * self::tax($income / 2, $year);
        }

        $p = TaxParameters::for($year);
        $x = floor(max(0, $income));

        return floor(match (true) {
            $x <= $p['basic'] => 0,
            $x <= $p['zone2'] => ($p['a2'] * ($x - $p['basic']) / 10000 + 1400) * ($x - $p['basic']) / 10000,
            $x <= $p['zone3'] => ($p['a3'] * ($x - $p['zone2']) / 10000 + 2397) * ($x - $p['zone2']) / 10000 + $p['c3'],
            $x <= $p['zone4'] => 0.42 * $x - $p['c4'],
            default => 0.45 * $x - $p['c5'],
        });
    }

    /**
     * Solidarity surcharge: nothing up to the limit, then rising with 11.9 % up to the full 5.5 %.
     */
    public static function soli(float $tax, int $year, bool $joint = false): float
    {
        $free = TaxParameters::for($year)['soli_free'] * ($joint ? 2 : 1);

        return $tax <= $free ? 0.0 : round(min($tax * 0.055, ($tax - $free) * 0.119), 2);
    }

    /**
     * What the next 100 euros cost, including the surcharge (0.42 = 42 %).
     */
    public static function marginalRate(float $income, int $year, bool $joint = false): float
    {
        $total = fn (float $value): float => self::tax($value, $year, $joint) + self::soli(self::tax($value, $year, $joint), $year, $joint);

        // A step of 1,000 euros smooths the rounding to whole euros.
        return round(max(0, ($total($income + 1000) - $total($income)) / 1000), 4);
    }

    /**
     * The part of medical costs a household has to bear itself (§ 33 (3) EStG), calculated in steps.
     */
    public static function reasonableBurden(float $income, bool $joint, int $children): float
    {
        $rates = match (true) {
            $children >= 3 => [0.01, 0.01, 0.02],
            $children >= 1 => [0.02, 0.03, 0.04],
            $joint => [0.04, 0.05, 0.06],
            default => [0.05, 0.06, 0.07],
        };
        $income = max(0, $income);

        return round(min($income, 15340) * $rates[0] + max(0, min($income, 51130) - 15340) * $rates[1] + max(0, $income - 51130) * $rates[2], 2);
    }
}
