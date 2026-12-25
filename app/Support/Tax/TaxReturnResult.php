<?php

namespace App\Support\Tax;

use App\Models\TaxReturn;
use App\Support\RealEstate\AnlageV;

/**
 * Calculates the prepared tax return like the tax office would, in the usual cases: income, special
 * expenses, medical costs, child allowance check, tariff, tax reductions and what was already paid.
 */
class TaxReturnResult
{
    /**
     * @param  array<string, array{value: float}>  $fields
     * @return array<string, mixed>
     */
    public static function calculate(TaxReturn $return, array $fields): array
    {
        $year = $return->year;
        $p = TaxParameters::for($year);
        $joint = $return->isJoint();
        $people = $joint ? 2 : 1;
        $v = fn (string $key): float => (float) ($fields[$key]['value'] ?? 0);
        $sum = fn (string $pattern): float => (float) array_sum(array_map(fn (array $field) => $field['value'], array_filter($fields, fn (string $key) => (bool) preg_match($pattern, $key), ARRAY_FILTER_USE_KEY)));

        // Employment
        $wageIncome = $gross = 0.0;
        $work = [];

        foreach ($joint ? ['', '_b'] : [''] as $suffix) {
            $expenses = self::workExpenses($v, $suffix, $year, $p);
            $wage = $v('n.gross'.$suffix);
            // From 2026 union fees count on top of the flat rate.
            $union = $year >= 2026 ? $v('n.union'.$suffix) : 0.0;
            $deducted = min($wage, max(TaxParameters::EMPLOYEE_FLAT_RATE, $expenses['total'] - $union) + $union);
            $wageIncome += $wage - $deducted;
            $gross += $wage;
            $work[$suffix === '' ? 'a' : 'b'] = $expenses + ['deducted' => round($deducted, 2), 'wage' => $wage];
        }

        $rental = [];

        foreach (array_keys($fields) as $key) {
            if (preg_match('/^v\.(\d+)\.rent$/', (string) $key, $match)) {
                $rental[(int) $match[1]] = self::rental($v, (int) $match[1]);
            }
        }

        $rentalIncome = (float) array_sum(array_column($rental, 'result'));
        $business = $v('g.profit');
        $children = $return->children();
        $income = $wageIncome + $rentalIncome + $business + $v('pay.other_income');
        $singleParent = ! $joint && $return->personal('single_parent', false) && $children !== [] ? min(max(0, $income), 4260 + 240 * (count($children) - 1)) : 0.0;
        $total = max(0.0, $income - $singleParent);

        // Special expenses
        $insurance = self::insurance($v, $joint, $p);
        $churchTax = $v('n.church') + $v('n.church_b') + $v('sa.church_paid') - $v('sa.church_refund');
        $donations = min($v('sa.donations'), $total * 0.2);
        $childcare = 0.0;

        foreach (array_keys($children) as $index) {
            $childcare += min($p['childcare_max'], $v('kind.'.($index + 1).'.care') * $p['childcare_rate']);
        }

        $special = max(36 * $people, max(0, $churchTax) + $donations + $childcare);
        $burden = IncomeTax::reasonableBurden($total, $joint, count($children));
        $medicalCosts = max(0, $v('agb.medical') - $v('agb.medical_refund'));
        $medical = max(0, $medicalCosts - $burden);
        $taxable = max(0, floor($total - $insurance['pension'] - $insurance['other'] - $special - $medical));

        // Child allowance or child benefit, whichever is better
        $childShare = $joint || $return->personal('single_parent', false) ? 1.0 : 0.5;
        $allowance = count($children) * $p['child'] * $childShare;
        $benefit = $sum('/^kind\.\d+\.benefit$/') * $childShare;
        $replacement = $v('pay.replacement');
        $tariff = fn (float $base): float => $replacement > 0 && $base > 0
            ? floor($base * IncomeTax::tax($base + $replacement, $year, $joint) / ($base + $replacement))
            : IncomeTax::tax($base, $year, $joint);
        $plain = $tariff($taxable);
        $withAllowance = $tariff(max(0, $taxable - $allowance));
        $useAllowance = $allowance > 0 && $plain - $withAllowance > $benefit;
        $base = $useAllowance ? $withAllowance + $benefit : $plain;

        // Reductions
        $credits = [
            'minijob' => min(510, $v('haa.minijob') * 0.2),
            'services' => min(4000, $v('haa.services') * 0.2),
            'craftsmen' => min(1200, $v('haa.craft_labour') * 0.2),
            'energy' => min(14000, $sum('/^energie\.\d+\.costs$/') * 0.07) + min(14000, $sum('/^energie\.\d+\.costs_1$/') * 0.07) + min(12000, $sum('/^energie\.\d+\.costs_2$/') * 0.06),
            'party' => min(825 * $people, $v('sa.party') * 0.5),
            'trade_tax' => min($v('g.trade_tax'), BusinessTax::tradeTax($business, false, 400)['base'] * 4),
        ];
        $credits = array_map(fn (float|int $credit) => round((float) $credit, 2), $credits);
        $used = min($base, array_sum($credits));
        $lost = round(array_sum($credits) - $used, 2);
        $incomeTax = round($base - $used, 2);

        // Surcharges always assume the child allowance
        $surchargeBase = max(0, $withAllowance - $used);
        $soli = IncomeTax::soli($surchargeBase, $year, $joint);
        $churchRate = self::churchRate($return);
        $church = round($surchargeBase * $churchRate, 2);

        $capital = self::capital($return, $v, $taxable, $tariff, $people);
        $paid = [
            'income_tax' => $v('n.wage_tax') + $v('n.wage_tax_b') + $v('pay.prepaid') + $capital['paid'],
            'soli' => $v('n.soli') + $v('n.soli_b') + $capital['paid_soli'],
            'church' => $v('n.church') + $v('n.church_b') + $capital['paid_church'],
        ];
        $due = ['income_tax' => $incomeTax + $capital['tax'], 'soli' => $soli + $capital['soli'], 'church' => $church + $capital['church']];

        return [
            'work' => $work,
            'rental' => $rental,
            'rows' => [
                ['label' => __('Employment'), 'amount' => round($wageIncome, 2)],
                ['label' => __('Letting'), 'amount' => round($rentalIncome, 2)],
                ['label' => __('Self-employment'), 'amount' => round($business, 2)],
                ['label' => __('Other income'), 'amount' => round($v('pay.other_income'), 2)],
                ['label' => __('Relief for single parents'), 'amount' => -round($singleParent, 2)],
                ['label' => __('Pension provision'), 'amount' => -$insurance['pension']],
                ['label' => __('Health and other insurance'), 'amount' => -$insurance['other']],
                ['label' => __('Special expenses (church tax, donations, childcare)'), 'amount' => -round($special, 2)],
                ['label' => __('Medical costs above the reasonable burden'), 'amount' => -round($medical, 2)],
            ],
            'taxable' => $taxable,
            'marginal' => IncomeTax::marginalRate(max(0, $taxable - ($useAllowance ? $allowance : 0)), $year, $joint),
            'average' => $total > 0 ? round($incomeTax / $total, 4) : 0.0,
            'tax_before_credits' => $base,
            'child_allowance' => $useAllowance,
            'credits' => $credits,
            'credits_lost' => $lost,
            'burden' => $burden,
            'medical_costs' => $medicalCosts,
            'insurance' => $insurance,
            'capital' => $capital,
            'due' => array_map(fn (float $amount) => round($amount, 2), $due),
            'paid' => array_map(fn (float $amount) => round($amount, 2), $paid),
            // Positive = money back.
            'refund' => round(array_sum($paid) - array_sum($due), 2),
            'complete' => $gross > 0 || $business !== 0.0 || abs($rentalIncome) > 0 || $v('pay.other_income') > 0,
            'must_file' => self::mustFile($return, $v, $rentalIncome, $business),
            'must_be_electronic' => $business !== 0.0 && ($gross <= 0 || $business > 410),
            'provisional' => TaxParameters::isProvisional($year),
        ];
    }

    /**
     * @param  \Closure(string): float  $v
     * @param  array<string, float>  $p
     * @return array{commute: float, home: float, total: float}
     */
    private static function workExpenses(\Closure $v, string $suffix, int $year, array $p): array
    {
        $km = floor($v('n.commute_km'.$suffix));
        $commute = max($v('n.commute_days'.$suffix) * (min(20, $km) * $p['km'] + max(0, $km - 20) * $p['km_far']), $v('n.commute_public'.$suffix));
        $home = min(TaxParameters::HOME_OFFICE_MAX, $v('n.home_days'.$suffix) * TaxParameters::HOME_OFFICE_DAY);
        $total = $commute + $home + $v('n.union'.$suffix) + $v('n.equipment'.$suffix) + $v('n.training'.$suffix) + $v('n.other'.$suffix)
            + $v('n.travel'.$suffix) + $v('n.meal_8'.$suffix) * 14 + $v('n.meal_24'.$suffix) * 28 - $v('n.travel_refund'.$suffix);

        return ['commute' => round($commute, 2), 'home' => round($home, 2), 'total' => round(max(0, $total), 2)];
    }

    /**
     * @param  \Closure(string): float  $v
     * @return array{income: float, costs: float, result: float}
     */
    public static function rental(\Closure $v, int $id): array
    {
        $prefix = 'v.'.$id.'.';
        $sum = fn (array $keys): float => array_sum(array_map(fn (string $key) => $v($prefix.$key), $keys));
        $income = $sum(AnlageV::INCOME_KEYS);
        $costs = $sum(AnlageV::costKeys()) - $v($prefix.'reduction');

        return ['income' => round($income, 2), 'costs' => round($costs, 2), 'result' => round($income - $costs, 2)];
    }

    /**
     * @param  \Closure(string): float  $v
     * @param  array<string, float>  $p
     * @return array{pension: float, other: float, pension_room: float}
     */
    private static function insurance(\Closure $v, bool $joint, array $p): array
    {
        $employer = $v('vor.pension_employer') + $v('vor.pension_employer_b');
        $contributions = $v('vor.pension_employee') + $v('vor.pension_employee_b') + $v('vor.basic_pension') + $v('vor.basic_pension_b') + $employer;
        $maximum = $p['basic_pension_max'] * ($joint ? 2 : 1);
        $pension = max(0, min($maximum, $contributions) - $employer);

        $statutory = $v('vor.health') + $v('vor.health_b') + $v('vor.self_health');
        // 4 % of the statutory health insurance pay for sick pay and are no basic cover.
        $basic = $statutory * 0.96 + $v('vor.care') + $v('vor.care_b') + $v('vor.self_care') + $v('vor.private_health') + $v('vor.private_care');
        $further = $statutory * 0.04 + $v('vor.unemployment') + $v('vor.unemployment_b') + $v('vor.liability') + $v('vor.disability');
        $limit = ($v('vor.self_health') > 0 ? 2800 : 1900) + ($joint ? 1900 : 0);

        return ['pension' => round($pension, 2), 'other' => round(max($basic, min($limit, $basic + $further)), 2), 'pension_room' => round(max(0, $maximum - $contributions), 2)];
    }

    /**
     * Capital income, only if Anlage KAP is handed in: flat tax, or the own rate if that is lower.
     *
     * @param  \Closure(string): float  $v
     * @param  \Closure(float): float  $tariff
     * @return array{taxable: float, tax: float, soli: float, church: float, paid: float, paid_soli: float, paid_church: float, own_rate: bool}
     */
    private static function capital(TaxReturn $return, \Closure $v, float $taxable, \Closure $tariff, int $people): array
    {
        $none = ['taxable' => 0.0, 'tax' => 0.0, 'soli' => 0.0, 'church' => 0.0, 'paid' => 0.0, 'paid_soli' => 0.0, 'paid_church' => 0.0, 'own_rate' => false];

        if (! $return->personal('kap', false)) {
            return $none;
        }

        $base = max(0, $v('kap.income') + $v('kap.foreign') - TaxParameters::SAVER_ALLOWANCE * $people);
        $churchRate = self::churchRate($return);
        $flat = $base * 0.25 / (1 + 0.25 * $churchRate);
        $own = $tariff($taxable + $base) - $tariff($taxable);
        $useOwn = $own < $flat;
        $tax = round($useOwn ? $own : $flat, 2);

        return [
            'taxable' => round($base, 2),
            'tax' => $tax,
            'soli' => $useOwn ? 0.0 : round($tax * 0.055, 2),
            'church' => round($tax * $churchRate, 2),
            'paid' => $v('kap.kapest'),
            'paid_soli' => $v('kap.soli'),
            'paid_church' => $v('kap.church'),
            'own_rate' => $useOwn,
        ];
    }

    /**
     * 8 % in Bavaria and Baden-Württemberg, 9 % elsewhere, 0 without a church.
     */
    public static function churchRate(TaxReturn $return): float
    {
        if (in_array($return->personal('religion', 'VD'), ['', 'VD'], true)) {
            return 0.0;
        }

        return in_array($return->personal('state'), ['BY', 'BW'], true) ? 0.08 : 0.09;
    }

    /**
     * Reasons why the return is mandatory; empty = voluntary (four years time).
     *
     * @param  \Closure(string): float  $v
     * @return list<string>
     */
    private static function mustFile(TaxReturn $return, \Closure $v, float $rental, float $business): array
    {
        return array_values(array_filter([
            $rental + $business + $v('pay.other_income') > 410 ? __('Other income above 410 €') : null,
            $v('pay.replacement') > 410 ? __('Wage replacement above 410 €') : null,
            $business !== 0.0 ? __('Self-employment') : null,
            $return->isJoint() && $v('n.gross') > 0 && $v('n.gross_b') > 0 && $return->personal('classes') === '3/5' ? __('Tax classes III/V') : null,
            $v('kap.foreign') > 0 ? __('Capital income without tax deduction') : null,
        ]));
    }
}
