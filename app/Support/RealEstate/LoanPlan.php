<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanExtra;
use App\Models\RealEstateLoanMonth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Repayment plan of a property loan month by month: extra repayments, the interest after the fixed
 * period and the months corrected from the bank statement, from which it goes on calculating.
 */
class LoanPlan
{
    /** Nothing runs longer. */
    public const MAX_MONTHS = 600;

    /** @var array<string, self> Plans worked out in this request. */
    private static array $known = [];

    /**
     * "month" is the first of the calendar month the interest is for, "until" the day it is paid by;
     * "instalment" is the regular one, "payment" what is really due (the last one is smaller).
     *
     * @param  list<array{month: Carbon, until: Carbon, instalment: float, payment: float, interest: float, principal: float, extra: float, balance: float, corrected: bool, follow_up: bool}>  $rows
     */
    private function __construct(public readonly array $rows, public readonly float $opening, public readonly bool $dated) {}

    /**
     * @param  ?float  $followUpRate  instead of the interest entered for the time after the fixed period
     * @param  ?list<RealEstateLoanExtra>  $extras  instead of the extra repayments entered
     */
    public static function for(RealEstateLoan $loan, ?float $followUpRate = null, ?array $extras = null): self
    {
        $start = $loan->startsOn();
        $from = ($start ?? today())->copy()->startOfDay();
        $extras ??= $loan->exists ? $loan->extras->all() : [];
        $corrections = $loan->exists && $start !== null ? $loan->corrections->keyBy(fn ($row) => $row->month->format('Y-m')) : collect();
        $attributes = fn (Model $row): array => $row->getAttributes();
        $key = md5(serialize([$from->toDateString(), $start === null, $loan->exists, $attributes($loan), $followUpRate, array_map($attributes, $extras), $corrections->map($attributes)->all()]));

        // Several cards of a page need the same plan of up to 50 years; it only depends on what is in the key.
        if (count(self::$known) > 200) {
            self::$known = [];
        }

        return self::$known[$key] ??= self::calculate($loan, $followUpRate, $extras, $corrections, $start, $from);
    }

    /**
     * @param  array<RealEstateLoanExtra>  $extras
     * @param  Collection<string, RealEstateLoanMonth>  $corrections
     */
    private static function calculate(RealEstateLoan $loan, ?float $followUpRate, array $extras, Collection $corrections, ?Carbon $start, Carbon $from): self
    {
        $lastCorrection = $corrections->keys()->max();
        $fixedMonths = $loan->fixed_years * 12;
        $rate = $loan->interest_rate;
        $instalment = $loan->monthlyRate();
        $balance = $loan->amount;
        $rows = [];

        for ($number = 0; $number < self::MAX_MONTHS; $number++) {
            $day = $from->copy()->addMonthsNoOverflow($number);
            $month = $day->copy()->startOfMonth();
            $key = $month->format('Y-m');

            // A loan not paid out yet may stand at zero for a while.
            if ($balance <= 0.005 && ($lastCorrection === null || $key > $lastCorrection)) {
                break;
            }

            $until = $from->copy()->addMonthsNoOverflow($number + 1);
            $followUp = $fixedMonths > 0 && $number >= $fixedMonths;

            if ($number === $fixedMonths && $number > 0) {
                $rate = $followUpRate ?? $loan->follow_up_rate ?? $loan->interest_rate;
                $instalment = $loan->follow_up_repayment !== null ? round($balance * ($rate + $loan->follow_up_repayment) / 1200, 2) : $instalment;
            }

            $interest = round($balance * $rate / 1200, 2);
            // More interest than instalment: the bank asks for the interest at least.
            $regular = $followUp ? max($instalment, $interest) : $instalment;
            $principal = min($balance, $regular - $interest);
            $extra = array_sum(array_map(fn (RealEstateLoanExtra $extra) => $extra->amountBetween($day, $until), $extras));
            $correction = $corrections->get($key);

            if ($correction !== null) {
                $interest = $correction->interest ?? $interest;
                $principal = $correction->principal ?? ($correction->balance !== null ? round($balance - $correction->balance - $extra, 2) : $principal);
            }

            $extra = $correction === null ? max(0.0, min($extra, $balance - $principal)) : $extra;
            $balance = $correction->balance ?? max(0.0, round($balance - $principal - $extra, 2));
            $rows[] = [
                'month' => $month, 'until' => $until, 'instalment' => $regular, 'payment' => round($interest + $principal, 2), 'interest' => $interest,
                'principal' => round($principal, 2), 'extra' => round($extra, 2), 'balance' => $balance, 'corrected' => $correction !== null, 'follow_up' => $followUp,
            ];
        }

        return new self($rows, $loan->amount, $start !== null);
    }

    /**
     * Debt left after so many months and the interest paid until then.
     *
     * @return array{balance: float, interest: float}
     */
    public function after(int $months): array
    {
        $rows = array_slice($this->rows, 0, max(0, $months));

        return ['balance' => $rows === [] ? $this->opening : $rows[count($rows) - 1]['balance'], 'interest' => round(array_sum(array_column($rows, 'interest')), 2)];
    }

    /**
     * Debt left on a day; before the start it is the full amount.
     */
    public function balanceOn(Carbon $day): float
    {
        $balance = $this->opening;

        foreach ($this->rows as $row) {
            if ($row['until']->gt($day)) {
                break;
            }

            $balance = $row['balance'];
        }

        return $balance;
    }

    /**
     * The regular instalment on a day: 0 once the loan is paid back.
     */
    public function instalmentOn(Carbon $day): float
    {
        foreach ($this->rows as $row) {
            if ($row['until']->gt($day)) {
                return $row['instalment'];
            }
        }

        return $this->endsOn() === null ? ($this->rows[0]['instalment'] ?? 0.0) : 0.0;
    }

    /**
     * Day of the last instalment; null when the debt is never paid back this way.
     */
    public function endsOn(): ?Carbon
    {
        $last = $this->rows[count($this->rows) - 1] ?? null;

        return $last !== null && $last['balance'] <= 0.005 ? $last['until']->copy() : null;
    }

    public function interestTotal(): float
    {
        return round(array_sum(array_column($this->rows, 'interest')), 2);
    }

    public function interestAfter(Carbon $day): float
    {
        return round(array_sum(array_map(fn (array $row) => $row['until']->gt($day) ? $row['interest'] : 0.0, $this->rows)), 2);
    }

    /**
     * Sums of the months from one until another (both included).
     *
     * @return array{payments: float, interest: float, principal: float, extra: float}
     */
    public function totals(Carbon $from, Carbon $until): array
    {
        $sums = ['payments' => 0.0, 'interest' => 0.0, 'principal' => 0.0, 'extra' => 0.0];

        foreach ($this->rows as $row) {
            if ($row['month']->betweenIncluded($from, $until)) {
                $sums['payments'] += $row['payment'] + $row['extra'];
                $sums['interest'] += $row['interest'];
                $sums['principal'] += $row['principal'];
                $sums['extra'] += $row['extra'];
            }
        }

        return array_map(fn (float $sum) => round($sum, 2), $sums);
    }

    /**
     * Sums per calendar year with the debt left at its end.
     *
     * @return list<array{year: int, interest: float, principal: float, extra: float, balance: float, corrected: bool}>
     */
    public function years(): array
    {
        $years = [];

        foreach ($this->rows as $row) {
            $year = $row['month']->year;
            $sum = $years[$year] ?? ['year' => $year, 'interest' => 0.0, 'principal' => 0.0, 'extra' => 0.0, 'balance' => 0.0, 'corrected' => false];
            $years[$year] = [
                'year' => $year,
                'interest' => round($sum['interest'] + $row['interest'], 2),
                'principal' => round($sum['principal'] + $row['principal'], 2),
                'extra' => round($sum['extra'] + $row['extra'], 2),
                'balance' => $row['balance'],
                'corrected' => $sum['corrected'] || $row['corrected'],
            ];
        }

        return array_values($years);
    }
}
