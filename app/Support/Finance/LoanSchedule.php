<?php

namespace App\Support\Finance;

use App\Models\Financing;
use Illuminate\Support\Carbon;

/**
 * Repayment plan of a loan month by month: instalment, interest, repayment and debt left, with a
 * final (balloon) payment, extra repayments and – when entered – the debt the bank stated last.
 */
class LoanSchedule
{
    /** Nothing runs longer; also ends plans whose instalment does not even cover the interest. */
    public const MAX_MONTHS = 600;

    /**
     * @param  list<array{date: Carbon, payment: float, interest: float, principal: float, extra: float, balance: float}>  $rows
     */
    private function __construct(public readonly array $rows, public readonly float $opening, public readonly bool $endless, private readonly ?float $stated = null, private readonly ?Carbon $statedOn = null) {}

    /**
     * @param  float  $extraMonthly  paid on top every month from now on (for "what if")
     * @param  float  $extraOnce  paid once with the next instalment (for "what if")
     */
    public static function for(Financing $financing, float $extraMonthly = 0.0, float $extraOnce = 0.0): self
    {
        if ($financing->isLeasing() || $financing->financedAmount() <= 0) {
            return new self([], 0.0, false);
        }

        $statement = $financing->balance !== null && $financing->balance_on !== null;
        $rate = $financing->effectiveRate() / 100 / 12;
        $balance = $financing->financedAmount();
        $extras = collect($financing->extra_payments ?? [])->map(fn (array $extra) => ['date' => Carbon::parse($extra['date']), 'amount' => (float) $extra['amount']]);
        $rows = [];
        $stated = false;
        $whatIfOnce = $extraOnce;
        $previous = $financing->starts_on->copy()->subMonthNoOverflow();

        for ($month = 0; $month < self::MAX_MONTHS && $balance > 0.005; $month++) {
            $date = $financing->starts_on->copy()->addMonthsNoOverflow($month);

            // From the bank's statement on, the calculation continues with the stated debt.
            if ($statement && ! $stated && $date->gt($financing->balance_on)) {
                $stated = true;
                $balance = (float) $financing->balance;

                if ($balance <= 0.005) {
                    break;
                }
            }

            $interest = round($balance * $rate, 2);
            $last = $financing->term_months && $month === $financing->term_months - 1;
            $payment = min($financing->monthly_rate, $balance + $interest);

            // The last instalment settles the final payment; without one it takes the rest from rounding.
            if ($last) {
                $payment = $financing->final_payment > 0 || $balance + $interest <= $financing->monthly_rate * 1.5 ? $balance + $interest : $payment;
            }

            $extra = (float) $extras->filter(fn (array $extra) => $extra['date']->gt($previous) && $extra['date']->lte($date) && (! $statement || $extra['date']->gt($financing->balance_on) || ! $stated))->sum('amount');

            if ($date->gte(today())) {
                $extra += $extraMonthly + $whatIfOnce;
                $whatIfOnce = 0.0;
            }

            $principal = $payment - $interest;
            $extra = max(0.0, min($extra, $balance - $principal));
            $balance = round($balance - $principal - $extra, 2);
            $rows[] = ['date' => $date, 'payment' => round($payment, 2), 'interest' => $interest, 'principal' => round($principal, 2), 'extra' => round($extra, 2), 'balance' => max(0.0, $balance)];
            $previous = $date;

            // The instalment does not cover the interest: the debt never ends.
            if ($principal + $extra <= 0 && ! $financing->term_months) {
                return new self($rows, $financing->financedAmount(), true, $statement ? $financing->balance : null, $statement ? $financing->balance_on : null);
            }
        }

        return new self($rows, $financing->financedAmount(), $balance > 0.005, $statement ? $financing->balance : null, $statement ? $financing->balance_on : null);
    }

    /**
     * Yearly interest rate (%) at which amount, instalment, term and final payment match; 0 when nothing can be worked out.
     */
    public static function impliedRate(float $amount, float $monthlyRate, int $months, float $finalPayment = 0.0): float
    {
        if ($amount <= 0 || $monthlyRate <= 0 || $months <= 0 || $monthlyRate * $months + $finalPayment <= $amount * 1.0005) {
            return 0.0;
        }

        $presentValue = function (float $rate) use ($monthlyRate, $months, $finalPayment): float {
            $factor = (1 + $rate) ** -$months;

            return $monthlyRate * (1 - $factor) / $rate + $finalPayment * $factor;
        };
        $low = 0.000001;
        $high = 0.05;

        for ($step = 0; $step < 60; $step++) {
            $middle = ($low + $high) / 2;
            $presentValue($middle) > $amount ? $low = $middle : $high = $middle;
        }

        return round($low * 12 * 100, 2);
    }

    public function balanceOn(Carbon $day): float
    {
        $last = null;

        foreach ($this->rows as $row) {
            if ($row['date']->gt($day)) {
                break;
            }

            $last = $row;
        }

        // The bank's figure counts until the next instalment after it.
        if ($this->stated !== null && $this->statedOn?->lte($day) && (! $last || $last['date']->lte($this->statedOn))) {
            return $this->stated;
        }

        return $last['balance'] ?? $this->opening;
    }

    public function endsOn(): ?Carbon
    {
        return $this->endless || $this->rows === [] ? null : $this->rows[count($this->rows) - 1]['date']->copy();
    }

    public function monthsAfter(Carbon $day): int
    {
        return count($this->after($day));
    }

    public function interestAfter(Carbon $day): float
    {
        return round(array_sum(array_column($this->after($day), 'interest')), 2);
    }

    public function paymentsAfter(Carbon $day): float
    {
        return round(array_sum(array_map(fn (array $row) => $row['payment'] + $row['extra'], $this->after($day))), 2);
    }

    /**
     * @return array{payments: float, interest: float, principal: float}
     */
    public function totalsBetween(Carbon $from, Carbon $until): array
    {
        $rows = array_filter($this->rows, fn (array $row) => $row['date']->betweenIncluded($from, $until));

        return [
            'payments' => round(array_sum(array_map(fn (array $row) => $row['payment'] + $row['extra'], $rows)), 2),
            'interest' => round(array_sum(array_column($rows, 'interest')), 2),
            'principal' => round(array_sum(array_map(fn (array $row) => $row['principal'] + $row['extra'], $rows)), 2),
        ];
    }

    /**
     * Sums per calendar year with the debt left at its end.
     *
     * @return list<array{year: int, payments: float, interest: float, principal: float, balance: float}>
     */
    public function years(): array
    {
        $years = [];

        foreach ($this->rows as $row) {
            $year = $row['date']->year;
            $years[$year] ??= ['year' => $year, 'payments' => 0.0, 'interest' => 0.0, 'principal' => 0.0, 'balance' => 0.0];
            $years[$year]['payments'] = round($years[$year]['payments'] + $row['payment'] + $row['extra'], 2);
            $years[$year]['interest'] = round($years[$year]['interest'] + $row['interest'], 2);
            $years[$year]['principal'] = round($years[$year]['principal'] + $row['principal'] + $row['extra'], 2);
            $years[$year]['balance'] = $row['balance'];
        }

        return array_values($years);
    }

    /**
     * @return list<array{date: Carbon, payment: float, interest: float, principal: float, extra: float, balance: float}>
     */
    private function after(Carbon $day): array
    {
        return array_values(array_filter($this->rows, fn (array $row) => $row['date']->gt($day)));
    }
}
