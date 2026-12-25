<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanExtra;
use Illuminate\Support\Carbon;

/**
 * Extra repayments of a property loan: what they save, whether savings would bring more, and what
 * each single one is worth.
 */
class ExtraRepayments
{
    /** Tax on interest of savings with solidarity surcharge, without the saver's allowance. */
    private const INTEREST_TAX = 0.25 * 1.055;

    /** Share of the loan most contracts let you repay per year at no charge, in %. */
    private const USUAL_LIMIT = 5;

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'amount' => ['required', 'numeric', 'min:1', 'max:100000000'],
            $prefix.'paid_on' => ['required', 'date', 'after:1970-01-01', 'before:2100-01-01'],
            $prefix.'yearly' => ['boolean'],
            $prefix.'ends_on' => ['nullable', 'date', 'after_or_equal:'.$prefix.'paid_on'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{amount: float, paid_on: string, yearly: bool, ends_on: ?string}
     */
    public static function fields(array $data): array
    {
        $yearly = (bool) ($data['yearly'] ?? false);

        return ['amount' => round((float) $data['amount'], 2), 'paid_on' => (string) $data['paid_on'], 'yearly' => $yearly, 'ends_on' => $yearly ? ($data['ends_on'] ?? null) ?: null : null];
    }

    /**
     * @param  list<RealEstateLoanExtra>  $extras
     * @return array{saved: float, months: ?int, ends_on: ?Carbon, paid: float}
     */
    public static function effect(RealEstateLoan $loan, array $extras): array
    {
        $without = LoanPlan::for($loan, null, []);
        $with = LoanPlan::for($loan, null, $extras);
        $endsOn = $with->endsOn();

        return [
            // Without them the loan may never end; then the interest is only compared for the time shown.
            'saved' => round(max(0, $without->interestTotal() - $with->interestTotal()), 2),
            'months' => $endsOn !== null && $without->endsOn() !== null ? count($without->rows) - count($with->rows) : null,
            'ends_on' => $endsOn,
            'paid' => round(array_sum(array_column($with->rows, 'extra')), 2),
        ];
    }

    /**
     * What one more extra repayment would change compared with the plan so far.
     *
     * @param  array{amount: float, paid_on: string, yearly: bool, ends_on: ?string}  $fields
     * @return array{saved: float, months: ?int, ends_on: ?Carbon}
     */
    public static function tryOut(RealEstateLoan $loan, array $fields): array
    {
        $now = $loan->plan();
        $then = LoanPlan::for($loan, null, [...$loan->extras->all(), new RealEstateLoanExtra($fields)]);
        $endsOn = $then->endsOn();

        return [
            'saved' => round(max(0, $now->interestTotal() - $then->interestTotal()), 2),
            'months' => $endsOn !== null && $now->endsOn() !== null ? count($now->rows) - count($then->rows) : null,
            'ends_on' => $endsOn,
        ];
    }

    /**
     * Whether it is worth it; null without extra repayments.
     *
     * @return ?array{saved: float, saved_after_tax: float, months: ?int, ends_on: ?Carbon, paid: float, loan_rate: float, loan_rate_after_tax: float, savings_rate: ?float, savings_rate_after_tax: ?float, break_even: float, better: ?string, limit: float, over_limit: list<int>, payments: list<array{id: int, amount: float, paid_on: Carbon, yearly: bool, saved: float, month: float}>}
     */
    public static function advice(RealEstateLoan $loan): ?array
    {
        $extras = $loan->extras->all();

        if ($extras === []) {
            return null;
        }

        $realEstate = $loan->realEstate;
        $effect = self::effect($loan, $extras);
        // Interest of a let property lowers the tax, so saving it saves less.
        $taxShare = $realEstate->tax_rate / 100 * $realEstate->rentalShare() / 100;
        $loanRate = $loan->interest_rate * (1 - $taxShare);
        $savingsRate = $realEstate->savings_rate;
        $savingsNet = $savingsRate !== null ? $savingsRate * (1 - self::INTEREST_TAX) : null;
        $total = $loan->plan()->interestTotal();
        $limit = round($loan->amount * self::USUAL_LIMIT / 100, 2);
        $fixedUntil = $loan->fixedUntil();

        return $effect + [
            'saved_after_tax' => round($effect['saved'] * (1 - $taxShare), 2),
            'loan_rate' => $loan->interest_rate,
            'loan_rate_after_tax' => round($loanRate, 2),
            'savings_rate' => $savingsRate,
            'savings_rate_after_tax' => $savingsNet !== null ? round($savingsNet, 2) : null,
            // Savings have to bring this much before tax to keep up.
            'break_even' => round($loanRate / (1 - self::INTEREST_TAX), 2),
            'better' => $savingsNet === null ? null : (abs($savingsNet - $loanRate) < 0.05 ? 'equal' : ($savingsNet > $loanRate ? 'save' : 'repay')),
            'limit' => $limit,
            'over_limit' => array_values(array_map(fn (array $year) => $year['year'], array_filter(
                $loan->plan()->years(),
                fn (array $year) => $year['extra'] > $limit + 0.01 && ($fixedUntil === null || $year['year'] <= $fixedUntil->year),
            ))),
            'payments' => array_map(fn (RealEstateLoanExtra $extra) => [
                'id' => $extra->id,
                'amount' => $extra->amount,
                'paid_on' => $extra->paid_on,
                'yearly' => $extra->yearly,
                'saved' => round(max(0, LoanPlan::for($loan, null, array_values(array_filter($extras, fn (RealEstateLoanExtra $other) => ! $other->is($extra))))->interestTotal() - $total), 2),
                // What every month earlier is worth.
                'month' => round($extra->amount * $loan->interest_rate / 1200, 2),
            ], $extras),
        ];
    }
}
