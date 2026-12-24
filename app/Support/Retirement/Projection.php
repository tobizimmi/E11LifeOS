<?php

namespace App\Support\Retirement;

use App\Support\Tax\TaxParameters;

/**
 * Compares ways to save for old age with the same monthly amount: what is there at retirement, what it
 * pays per month after tax, what the state adds and how flexible the money is. Simplified: constant
 * return, allowances and refunds paid yearly, taxes under today's law.
 */
class Projection
{
    /** Capital gains tax with surcharge on 70 % of the gains of a share fund. */
    private const FUND_TAX = 0.25 * 1.055 * 0.7;

    private const INTEREST_TAX = 0.25 * 1.055;

    /**
     * Capital after some years with monthly payments; rates in percent per year.
     */
    public static function grow(float $start, float $monthly, float $rate, float $years): float
    {
        $months = (int) round($years * 12);
        $factor = (1 + $rate / 100) ** (1 / 12);

        if (abs($factor - 1) < 1e-9) {
            return $start + $monthly * $months;
        }

        return $start * $factor ** $months + $monthly * ($factor ** $months - 1) / ($factor - 1);
    }

    /**
     * Monthly payment that uses up the capital within the years while the rest keeps earning.
     */
    public static function payout(float $capital, float $rate, float $years): float
    {
        $months = max(1, (int) round($years * 12));
        $factor = (1 + $rate / 100) ** (1 / 12) - 1;

        return abs($factor) < 1e-9 ? $capital / $months : $capital * $factor / (1 - (1 + $factor) ** -$months);
    }

    /**
     * @param  array{age: int, retire: int, until: int, monthly: float, start: float, gross: float, joint: bool, children: int, child_years: int, return: float, interest: float, inflation: float, cost_depot: float, cost_fund: float, cost_basic: float, rate_old: float}  $in
     * @return array{years: int, tax_rate: float, own: float, options: list<array<string, mixed>>, subsidy: array<string, float>, series: list<array{age: int, depot: float, fund: float, basic: float, savings: float}>}
     */
    public static function compare(array $in): array
    {
        $years = max(1, $in['retire'] - $in['age']);
        $drawing = max(1, $in['until'] - $in['retire']);
        $taxYear = min(TaxParameters::LATEST, (int) now()->year);
        $rate = PensionDepot::taxRate($in['gross'], $taxYear, $in['joint']);
        $old = $in['rate_old'] / 100;
        $real = fn (float $value): float => $value / (1 + $in['inflation'] / 100) ** $years;
        $yearly = $in['monthly'] * 12;
        $inDepot = min(PensionDepot::SUBSIDISED, $yearly);
        $aside = max(0, $yearly - $inDepot);

        $depot = $basic = 0.0;
        $fund = $savings = $in['start'];
        // The starting capital cannot be put into a subsidised contract at once; it stays in the fund there.
        $fundOfDepot = $fundOfBasic = $in['start'];
        $paidDepotFund = $paidBasicFund = $paidFund = $in['start'];
        $state = $basicRefund = 0.0;
        $paidSavings = $in['start'];
        $series = [];
        $netInterest = $in['interest'] * (1 - self::INTEREST_TAX);
        // Basic pension: deductible up to the maximum minus the contributions to the statutory pension.
        $room = max(0, TaxParameters::for($taxYear)['basic_pension_max'] * ($in['joint'] ? 2 : 1) - min($in['gross'], 101400) * 0.186);
        $first = PensionDepot::subsidy($inDepot, $in['children'], $rate);

        for ($year = 1; $year <= $years; $year++) {
            $subsidy = PensionDepot::subsidy($inDepot, $year <= $in['child_years'] ? $in['children'] : 0, $rate, $year === 1 && $in['age'] < 25);
            $extra = $subsidy['allowances'] + $subsidy['bonus'];
            $depot = self::grow($depot, $inDepot / 12, $in['return'] - $in['cost_depot'], 1) + $extra;
            $fundOfDepot = self::grow($fundOfDepot, $aside / 12, $in['return'] - $in['cost_fund'], 1) + $subsidy['tax_refund'];
            $paidDepotFund += $aside + $subsidy['tax_refund'];
            $state += $extra + $subsidy['tax_refund'];

            $refund = min($room, $yearly) * $rate;
            $basic = self::grow($basic, $yearly / 12, $in['return'] - $in['cost_basic'], 1);
            $fundOfBasic = self::grow($fundOfBasic, 0, $in['return'] - $in['cost_fund'], 1) + $refund;
            $paidBasicFund += $refund;
            $basicRefund += $refund;

            $fund = self::grow($fund, $yearly / 12, $in['return'] - $in['cost_fund'], 1);
            $paidFund += $yearly;
            $savings = self::grow($savings, $yearly / 12, $netInterest, 1);
            $paidSavings += $yearly;
            $series[] = ['age' => $in['age'] + $year, 'depot' => round($depot + $fundOfDepot, 2), 'fund' => round($fund, 2), 'basic' => round($basic + $fundOfBasic, 2), 'savings' => round($savings, 2)];
        }

        $own = $in['start'] + $yearly * $years;
        // In the payout phase the money is invested more carefully.
        $calm = max(0, min($in['return'], 3.5));
        $drawFund = fn (float $capital, float $paid, float $cost): float => self::fundIncome($capital, $paid, $calm - $cost, $drawing, $in['joint']);
        // Taxable share of the basic pension: 84 % when starting in 2026, half a point more per year, 100 % from 2058.
        $basicTaxed = min(1, 0.84 + max(0, (int) now()->year + $years - 2026) * 0.005);

        $options = [
            [
                'key' => 'depot',
                'capital' => $depot + $fundOfDepot,
                'net' => self::payout($depot, $calm - $in['cost_depot'], $drawing) * (1 - $old) + $drawFund($fundOfDepot, $paidDepotFund, $in['cost_fund']),
                'state' => $state,
            ],
            ['key' => 'fund', 'capital' => $fund, 'net' => $drawFund($fund, $paidFund, $in['cost_fund']), 'state' => 0.0],
            [
                'key' => 'basic',
                'capital' => $basic + $fundOfBasic,
                'net' => self::payout($basic, $calm - $in['cost_basic'], $drawing) * (1 - $old * $basicTaxed) + $drawFund($fundOfBasic, $paidBasicFund, $in['cost_fund']),
                'state' => $basicRefund,
            ],
            ['key' => 'savings', 'capital' => $savings, 'net' => self::payout($savings, $netInterest, $drawing), 'state' => 0.0],
        ];
        $best = max(array_column($options, 'net'));

        return [
            'years' => $years,
            'tax_rate' => $rate,
            'own' => round($own, 2),
            'subsidy' => $first,
            'series' => $series,
            'options' => array_map(fn (array $option) => [
                'key' => $option['key'],
                'capital' => round($option['capital'], 2),
                'capital_real' => round($real($option['capital']), 2),
                'net' => round($option['net'], 2),
                'net_real' => round($real($option['net']), 2),
                'state' => round($option['state'], 2),
                'best' => $option['net'] >= $best - 0.005,
            ], $options),
        ];
    }

    /**
     * Monthly income from a fund after tax: only the gain in each payment is taxed, after the saver's allowance.
     */
    private static function fundIncome(float $capital, float $paid, float $rate, float $years, bool $joint): float
    {
        if ($capital <= 0) {
            return 0.0;
        }

        $gross = self::payout($capital, $rate, $years);
        $total = $gross * $years * 12;
        $gain = max(0, $total - $paid);
        $allowance = TaxParameters::SAVER_ALLOWANCE * ($joint ? 2 : 1) * $years;

        // 70 % of the gain is taxable; the allowance comes off that part.
        return $gross - max(0, $gain * 0.7 - $allowance) * 0.25 * 1.055 / ($years * 12);
    }

    /**
     * A let flat against a fund that gets the same money: equity at the start and what the flat costs or
     * brings per month after tax.
     *
     * @param  array{price: float, side_costs: float, equity: float, loan_rate: float, repayment: float, rent: float, costs: float, growth: float, rent_growth: float, years: int, tax_rate: float, building_share: float, return: float}  $in
     * @return array{loan: float, annuity: float, first_month: float, property: float, debt: float, sale_tax: bool, net_property: float, fund: float, invested: float, better: string}
     */
    public static function property(array $in): array
    {
        $total = $in['price'] * (1 + $in['side_costs'] / 100);
        $loan = max(0, $total - $in['equity']);
        $annuity = $loan * ($in['loan_rate'] + $in['repayment']) / 100 / 12;
        $debt = $loan;
        $fund = $in['equity'];
        $invested = $in['equity'];
        $paidFund = $in['equity'];
        $afa = $total * $in['building_share'] / 100 * 0.02;
        $rent = $in['rent'];
        $costs = $in['costs'];
        $firstMonth = null;

        for ($year = 1; $year <= $in['years']; $year++) {
            $interest = $payments = 0.0;

            for ($month = 0; $month < 12 && $debt > 0.005; $month++) {
                $part = $debt * $in['loan_rate'] / 100 / 12;
                $pay = min($annuity, $debt + $part);
                $interest += $part;
                $payments += $pay;
                $debt -= $pay - $part;
            }

            $tax = ($rent * 12 - $costs * 12 - $interest - $afa) * $in['tax_rate'] / 100;
            $cash = $rent * 12 - $costs * 12 - $payments - $tax;
            $firstMonth ??= $cash / 12;
            // The fund gets what the flat costs per month, or pays out what the flat brings.
            $fund = self::grow($fund, -$cash / 12, $in['return'], 1);
            $invested += max(0, -$cash);
            $paidFund += -$cash;
            $rent *= 1 + $in['rent_growth'] / 100;
            $costs *= 1 + $in['rent_growth'] / 100;
        }

        $value = $in['price'] * (1 + $in['growth'] / 100) ** $in['years'];
        $saleTaxed = $in['years'] < 10;
        $gain = max(0, $value - $total + $afa * $in['years']);
        $net = $value - max(0, $debt) - ($saleTaxed ? $gain * $in['tax_rate'] / 100 : 0);
        $fundNet = $fund - max(0, $fund - $paidFund) * self::FUND_TAX;

        return [
            'loan' => round($loan, 2),
            'annuity' => round($annuity, 2),
            'first_month' => round((float) $firstMonth, 2),
            'property' => round($value, 2),
            'debt' => round(max(0, $debt), 2),
            'sale_tax' => $saleTaxed,
            'net_property' => round($net, 2),
            'fund' => round($fundNet, 2),
            'invested' => round($invested, 2),
            'better' => $net >= $fundNet ? 'property' : 'fund',
        ];
    }
}
