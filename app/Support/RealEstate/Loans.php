<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanMonth;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Entering property loans and correcting their months, the same for web and app, and what is worth
 * knowing about a loan right now.
 */
class Loans
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'lender' => ['required', 'string', 'max:255'],
            $prefix.'kind' => ['required', Rule::in(RealEstateLoan::KINDS)],
            $prefix.'amount' => ['required', 'numeric', 'min:1', 'max:100000000'],
            $prefix.'interest_rate' => ['required', 'numeric', 'min:0', 'max:20'],
            $prefix.'repayment_rate' => ['required_without:'.$prefix.'monthly_payment', 'nullable', 'numeric', 'min:0', 'max:50'],
            $prefix.'monthly_payment' => ['nullable', 'numeric', 'min:0.01', 'max:1000000'],
            $prefix.'fixed_years' => ['required', 'integer', 'min:1', 'max:40'],
            $prefix.'start_on' => ['nullable', 'date', 'after:1970-01-01', 'before:2100-01-01'],
            $prefix.'follow_up_rate' => ['nullable', 'numeric', 'min:0', 'max:20'],
            $prefix.'follow_up_repayment' => ['nullable', 'numeric', 'min:0', 'max:50'],
            $prefix.'discount' => ['nullable', 'numeric', 'min:0', 'lt:'.$prefix.'amount'],
            $prefix.'discount_on' => ['nullable', 'date', 'after:1970-01-01', 'before:2100-01-01'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated; fields that are left out stay as they are
     * @param  string  $prefix  of the fields in the form, for the error message
     */
    public static function save(RealEstate $realEstate, array $data, ?RealEstateLoan $loan = null, string $prefix = ''): RealEstateLoan
    {
        $data = array_map(fn (mixed $value) => $value === '' ? null : $value, $data);
        $payment = $data['monthly_payment'] ?? null;

        if ($payment !== null) {
            // The bank's instalment decides; the repayment in % follows from it.
            $repayment = (float) $payment * 1200 / (float) $data['amount'] - (float) $data['interest_rate'];

            if ($repayment < 0) {
                throw ValidationException::withMessages([$prefix.'monthly_payment' => __('This instalment does not even cover the interest.')]);
            }

            $data['repayment_rate'] = min(99.0, round($repayment, 3));
        } elseif (! array_key_exists('monthly_payment', $data) && $loan?->monthly_payment !== null
            && (abs($loan->repayment_rate - (float) $data['repayment_rate']) > 0.0005 || abs($loan->interest_rate - (float) $data['interest_rate']) > 0.0005 || abs($loan->amount - (float) $data['amount']) > 0.005)) {
            // An older app does not know the instalment; what it sends is what counts then.
            $data['monthly_payment'] = null;
        }

        if ($loan) {
            $loan->update($data);

            return $loan;
        }

        return RealEstateLoan::create($data + ['real_estate_id' => $realEstate->id]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function monthRules(string $prefix = ''): array
    {
        return [
            $prefix.'interest' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'principal' => ['nullable', 'numeric', 'min:-100000000', 'max:100000000'],
            $prefix.'balance' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /**
     * Takes over a month from the bank statement; all fields empty takes the correction back.
     *
     * @param  array<string, mixed>  $data
     */
    public static function correct(RealEstateLoan $loan, Carbon $month, array $data): void
    {
        $month = $month->copy()->startOfMonth();
        $start = $loan->startsOn()?->copy()->startOfMonth();
        // Up to today every month counts: a loan paid out late may have stood at zero before.
        $runs = $start !== null && $month->gte($start) && ($month->lte(today()) || collect($loan->plan()->rows)->contains(fn (array $row) => $row['month']->eq($month)));
        abort_unless($runs, 422, __('The loan does not run in this month.'));
        $values = collect(['interest', 'principal', 'balance'])->mapWithKeys(fn (string $field) => [$field => ($data[$field] ?? '') === '' ? null : round((float) $data[$field], 2)]);
        $existing = RealEstateLoanMonth::where('loan_id', $loan->id)->whereDate('month', $month)->first();

        if ($values->every(fn (?float $value) => $value === null)) {
            $existing?->delete();
        } elseif ($existing) {
            $existing->update($values->all());
        } else {
            RealEstateLoanMonth::create($values->all() + ['loan_id' => $loan->id, 'month' => $month->toDateString()]);
        }
    }

    /**
     * What to do or know about a loan, the most important first.
     *
     * @return list<string>
     */
    public static function hints(RealEstateLoan $loan): array
    {
        $hints = [];
        $plan = $loan->plan();
        $start = $loan->startsOn();
        $fixedUntil = $loan->fixedUntil();
        $euro = fn (float $value) => number_format($value, 0, ',', '.').' €';
        $drawn = $loan->draws()->sum('actual_amount');

        if ($start === null) {
            $hints[] = __('Enter the start of the loan. Then the app shows the months, and the debt goes down on its own.');
        }

        if ($loan->draws()->exists() && $drawn < $loan->amount && $loan->corrections->isEmpty()) {
            $hints[] = __('Only :drawn of :amount has been drawn. Enter the debt of the last statement in the plan, then it calculates correctly.', ['drawn' => $euro((float) $drawn), 'amount' => $euro($loan->amount)]);
        }

        if ($plan->endsOn() === null) {
            $hints[] = __('With this instalment the loan is never paid back.');
        }

        if ($fixedUntil !== null && $fixedUntil->isFuture()) {
            $left = $plan->balanceOn($fixedUntil);

            if ($left > 0 && $fixedUntil->lte(today()->addYears(3))) {
                $hints[] = __('The fixed interest ends on :date with :amount left. Compare offers now; a forward loan secures today’s interest up to three years ahead.', ['date' => $fixedUntil->format('d.m.Y'), 'amount' => $euro($left)]);
            } elseif ($left > 0 && $loan->follow_up_rate === null) {
                $hints[] = __('Enter the interest you expect after :year. So far the plan goes on with today’s interest.', ['year' => $fixedUntil->year]);
            }

            if ($loan->fixed_years > 10 && $start !== null) {
                $hints[] = __('Ten years after the full payout you may cancel the loan with six months’ notice, even though the interest is fixed for longer (§ 489 BGB). That is from :date at the earliest.', ['date' => $start->copy()->addYearsNoOverflow(10)->format('d.m.Y')]);
            }
        }

        return $hints;
    }
}
