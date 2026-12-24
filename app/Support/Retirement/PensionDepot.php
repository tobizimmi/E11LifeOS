<?php

namespace App\Support\Retirement;

use App\Support\Tax\IncomeTax;

/**
 * The subsidised pension depot (Altersvorsorgedepot) under the Altersvorsorgereformgesetz, in force from
 * 1 January 2027. State of knowledge: December 2026.
 */
class PensionDepot
{
    public const START_YEAR = 2027;

    public const MIN_CONTRIBUTION = 120;

    /** Contributions up to here are subsidised and deductible. */
    public const SUBSIDISED = 1800;

    public const MAX_CONTRIBUTION = 6840;

    public const CHILD_ALLOWANCE = 300;

    public const STARTER_BONUS = 200;

    public const STANDARD_COST_CAP = 1.0;

    public const EARLIEST_AGE = 65;

    public const LATEST_AGE = 70;

    public const PLAN_UNTIL_AGE = 85;

    public const LUMP_SUM_SHARE = 0.3;

    /**
     * Allowances and tax advantage for a yearly contribution.
     *
     * @return array{contribution: float, basic: float, children: float, bonus: float, allowances: float, tax_refund: float, total: float, rate: float}
     */
    public static function subsidy(float $contribution, int $children, float $taxRate, bool $starter = false): array
    {
        $contribution = max(0, min(self::MAX_CONTRIBUTION, $contribution));

        if ($contribution < self::MIN_CONTRIBUTION) {
            return ['contribution' => $contribution, 'basic' => 0.0, 'children' => 0.0, 'bonus' => 0.0, 'allowances' => 0.0, 'tax_refund' => 0.0, 'total' => 0.0, 'rate' => 0.0];
        }

        $counted = min(self::SUBSIDISED, $contribution);
        $basic = min(360, $counted) * 0.5 + max(0, $counted - 360) * 0.25;
        // One euro per euro of own contribution, up to 300 euros per child.
        $child = min(self::CHILD_ALLOWANCE, $counted) * max(0, $children);
        $bonus = $starter ? self::STARTER_BONUS : 0;
        // The tax office deducts contributions and basic allowance and pays what exceeds the allowances.
        $refund = max(0, ($counted + $basic) * $taxRate - $basic - $child);
        $total = $basic + $child + $refund;

        return [
            'contribution' => round($contribution, 2),
            'basic' => round($basic, 2),
            'children' => round($child, 2),
            'bonus' => (float) $bonus,
            'allowances' => round($basic + $child, 2),
            'tax_refund' => round($refund, 2),
            'total' => round($total, 2),
            'rate' => $contribution > 0 ? round($total / $contribution, 4) : 0.0,
        ];
    }

    /**
     * Taking the money out before the payout phase: allowances and tax advantages go back, the gains
     * are taxed at the personal rate.
     *
     * @return array{value: float, own: float, repay: float, tax: float, net: float}
     */
    public static function earlyWithdrawal(float $monthly, int $years, int $children, float $taxRate, float $return, float $cost): array
    {
        $yearly = $monthly * 12;
        $subsidy = self::subsidy($yearly, $children, $taxRate);
        $value = Projection::grow(0, ($yearly + $subsidy['allowances']) / 12, $return - $cost, $years);
        $repay = ($subsidy['allowances'] + $subsidy['tax_refund']) * $years;
        $gain = max(0, $value - ($yearly + $subsidy['allowances']) * $years);
        $tax = $gain * $taxRate;

        return [
            'value' => round($value, 2),
            'own' => round($yearly * $years, 2),
            'repay' => round($repay, 2),
            'tax' => round($tax, 2),
            'net' => round($value - $repay - $tax, 2),
        ];
    }

    /**
     * Personal tax rate for a yearly gross income, roughly: without the flat rates for work expenses and
     * provision (about 20 % of the wage).
     */
    public static function taxRate(float $gross, int $year, bool $joint = false): float
    {
        return IncomeTax::marginalRate(max(0, $gross * 0.8 - 1230), $year, $joint);
    }
}
