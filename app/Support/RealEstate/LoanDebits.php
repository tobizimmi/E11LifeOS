<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateLoan;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\FinanceReport;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\SubscriptionMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Compares the repayment plan of a property loan with the debits on the member's own accounts.
 */
class LoanDebits
{
    private const MONTHS = 12;

    /** Days a debit may slip into the next month, over a weekend or holiday. */
    private const SLIP_DAYS = 5;

    /**
     * The last months, newest first. "others" are debits to the bank that are no instalment, such as
     * extra repayments nobody has entered.
     *
     * @return array{linked: bool, months: list<array{month: Carbon, expected: float, paid: ?float, on: ?Carbon, status: string}>, others: list<array{id: int, on: Carbon, amount: float}>}
     */
    public static function check(RealEstateLoan $loan, User $user): array
    {
        if ($loan->payment_key === null || $loan->startsOn() === null) {
            return ['linked' => $loan->payment_key !== null, 'months' => [], 'others' => []];
        }

        $from = today()->startOfMonth()->subMonths(self::MONTHS);
        $debits = Transaction::where('user_id', $user->id)->where('household_id', $loan->realEstate->household_id)
            ->where('amount', '<', 0)->where('booked_on', '>=', $from->toDateString())->orderBy('booked_on')->orderBy('id')->get()
            ->filter(fn (Transaction $transaction) => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose) === $loan->payment_key)->values();

        if ($debits->isEmpty()) {
            return ['linked' => true, 'months' => [], 'others' => []];
        }

        $first = $debits->first()->booked_on->copy()->startOfMonth();
        $used = [];
        $others = [];
        $months = [];

        foreach ($loan->plan()->rows as $row) {
            $month = $row['month'];

            if ($month->lt($first) || $month->gt(today())) {
                continue;
            }

            $here = $debits->filter(fn (Transaction $debit) => ! in_array($debit->id, $used, true) && $debit->booked_on->isSameMonth($month));
            $instalment = self::closest($here, $row['payment']) ?? self::slipped($debits, $month, $row['payment'], $used);

            if ($instalment) {
                $used[] = $instalment->id;
            }

            $extra = $row['extra'];
            $paid = $instalment ? -$instalment->amount : null;

            foreach ($here->reject(fn (Transaction $debit) => $debit->id === $instalment?->id) as $debit) {
                // The next instalment may already be booked at the end of the month; an extra repayment entered is known.
                if (abs(-$debit->amount - $extra) < 0.01) {
                    $used[] = $debit->id;
                } elseif (abs(-$debit->amount - $row['instalment']) >= 0.01) {
                    $used[] = $debit->id;
                    $others[] = ['id' => $debit->id, 'on' => $debit->booked_on, 'amount' => -$debit->amount];
                }
            }

            $months[] = [
                'month' => $month,
                'expected' => $row['payment'],
                'paid' => $paid,
                'on' => $instalment?->booked_on,
                'status' => match (true) {
                    $paid === null => $month->isSameMonth(today()) ? 'pending' : 'missing',
                    abs($paid - $row['payment']) < 1, $extra > 0 && abs($paid - $row['payment'] - $extra) < 1 => 'paid',
                    default => 'differs',
                },
            ];
        }

        return ['linked' => true, 'months' => array_reverse($months), 'others' => array_reverse($others)];
    }

    /**
     * Payees the instalment could belong to, the likeliest first.
     *
     * @return list<array{key: string, name: string, amount: float, match: bool}>
     */
    public static function candidates(RealEstateLoan $loan, User $user): array
    {
        $rate = $loan->plan()->instalmentOn(today());
        $lender = FinanceReport::payeeKey($loan->lender, null);

        return collect(SubscriptionMatcher::payees($user, $loan->realEstate->household_id, PHP_INT_MAX))
            ->map(fn (array $payee) => ['key' => $payee['key'], 'name' => $payee['name'], 'amount' => $payee['amount'], 'match' => abs($payee['amount'] - $rate) < 1 || ($lender !== '' && str_contains($payee['key'], $lender))])
            ->sortBy(fn (array $payee) => [$payee['match'] ? 0 : 1, FinancingOverview::looksLikeFinancing($payee['name']) ? 0 : 1, mb_strtolower($payee['name'])])
            ->take(80)->values()->all();
    }

    /**
     * @param  Collection<int, Transaction>  $debits
     */
    private static function closest(Collection $debits, float $amount): ?Transaction
    {
        return $debits->sortBy(fn (Transaction $debit) => abs(-$debit->amount - $amount))->first();
    }

    /**
     * An instalment booked only in the first days of the next month, next to that month's own one.
     *
     * @param  Collection<int, Transaction>  $debits
     * @param  list<int>  $used
     */
    private static function slipped(Collection $debits, Carbon $month, float $amount, array $used): ?Transaction
    {
        $next = $month->copy()->addMonth();
        $same = $debits->filter(fn (Transaction $debit) => ! in_array($debit->id, $used, true) && $debit->booked_on->isSameMonth($next) && abs(-$debit->amount - $amount) < 1);
        $first = $same->first();

        return $same->count() > 1 && $first->booked_on->day <= self::SLIP_DAYS ? $first : null;
    }
}
