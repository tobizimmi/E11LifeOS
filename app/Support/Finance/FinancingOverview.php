<?php

namespace App\Support\Finance;

use App\Models\Financing;
use App\Models\RealEstate;
use App\Models\RealEstateLoan;
use App\Models\User;
use App\Support\RealEstate\RealEstateLink;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * All debts and leasing contracts of a member in one place: own loans, leasing and the loans of the
 * properties, with the monthly burden, the interest still to come and the way to zero debt.
 */
class FinancingOverview
{
    /** Points of the debt curve. */
    private const CURVE_POINTS = 60;

    /**
     * @return array{
     *     loans: Collection<int, Financing>, leasing: Collection<int, Financing>, closed: Collection<int, Financing>,
     *     property: list<array{label: string, lender: ?string, kind: string, amount: float, debt: float, monthly: float, rate: float, ends_on: ?Carbon, interest_left: float, url: string}>,
     *     debt: float, monthly: float, leasing_monthly: float, leasing_left: float, interest_left: float, average_rate: ?float,
     *     debt_free_on: ?Carbon, never_free: bool, points: list<array{label: string, value: float}>, hints: list<array{icon: string, text: string}>
     * }
     */
    public static function for(User $user): array
    {
        $financings = Financing::where('user_id', $user->id)->with('vehicle')->orderBy('name')->get();
        $active = $financings->whereNull('closed_on')->values();
        $loans = $active->reject(fn (Financing $financing) => $financing->isLeasing())->values();
        $leasing = $active->filter(fn (Financing $financing) => $financing->isLeasing())->values();
        $household = $user->currentHousehold();
        $properties = $household ? RealEstateLink::properties($user, $household->id)->load('loans') : new EloquentCollection;
        $property = $properties->flatMap(fn (RealEstate $realEstate) => $realEstate->loans->map(fn (RealEstateLoan $loan) => self::propertyRow($loan, $realEstate)))->values();

        $debts = $loans->map(fn (Financing $financing) => ['debt' => $financing->remainingDebt(), 'rate' => $financing->effectiveRate()])->concat($property->map(fn (array $row) => ['debt' => $row['debt'], 'rate' => $row['rate']]));
        $debt = round((float) $debts->sum('debt'), 2);
        $ends = $loans->map(fn (Financing $financing) => $financing->remainingDebt() > 0 ? $financing->endsOn() : null)->concat($property->pluck('ends_on'));
        $neverFree = $loans->contains(fn (Financing $financing) => $financing->remainingDebt() > 0 && $financing->endsOn() === null) || $property->contains(fn (array $row) => $row['debt'] > 0 && $row['ends_on'] === null);
        $running = fn (Collection $group) => round((float) $group->filter(fn (Financing $financing) => $financing->isRunning())->sum('monthly_rate'), 2);
        $debtFreeOn = $neverFree ? null : $ends->filter()->sort()->last();

        return [
            'loans' => $loans,
            'leasing' => $leasing,
            'closed' => $financings->whereNotNull('closed_on')->values(),
            'property' => $property->all(),
            'debt' => $debt,
            'monthly' => round($running($loans) + (float) $property->where('debt', '>', 0)->sum('monthly'), 2),
            'leasing_monthly' => $running($leasing),
            'leasing_left' => round((float) $leasing->sum(fn (Financing $financing) => $financing->remainingPayments()), 2),
            'interest_left' => round((float) $loans->sum(fn (Financing $financing) => $financing->schedule()->interestAfter(today())) + (float) $property->sum('interest_left'), 2),
            'average_rate' => $debt > 0 ? round((float) $debts->sum(fn (array $row) => $row['debt'] * $row['rate']) / $debt, 2) : null,
            'debt_free_on' => $debt > 0 ? $debtFreeOn : null,
            'never_free' => $debt > 0 && $neverFree,
            'points' => self::curve($loans, $properties, $debt > 0 ? ($debtFreeOn ?? today()->addYears(10)) : null),
            'hints' => self::hints($loans, $leasing),
        ];
    }

    /**
     * What an extra monthly or one-off repayment saves.
     *
     * @return ?array{months: int, interest: float, ends_on: ?Carbon}
     */
    public static function whatIf(Financing $financing, float $extraMonthly, float $extraOnce): ?array
    {
        if ($financing->isLeasing() || ($extraMonthly <= 0 && $extraOnce <= 0)) {
            return null;
        }

        $plan = $financing->schedule();
        $faster = LoanSchedule::for($financing, $extraMonthly, $extraOnce);

        return [
            'months' => max(0, $plan->monthsAfter(today()) - $faster->monthsAfter(today())),
            'interest' => round(max(0, $plan->interestAfter(today()) - $faster->interestAfter(today())), 2),
            'ends_on' => $faster->endsOn(),
        ];
    }

    /**
     * Regular payments of the bank bookings that look like an instalment and are not linked yet.
     *
     * @return list<array<string, mixed>>
     */
    public static function candidates(User $user): array
    {
        $household = $user->currentHousehold();

        if (! $household) {
            return [];
        }

        $linked = Financing::where('user_id', $user->id)->whereNotNull('payment_key')->pluck('payment_key')->all();
        $dismissed = $user->dismissed_subscriptions ?? [];
        $open = Financing::where('user_id', $user->id)->active()->whereNull('payment_key')->get();

        return collect(SubscriptionMatcher::payees($user, $household->id, PHP_INT_MAX))
            ->filter(fn (array $payee) => $payee['frequency'] === 'monthly' && ! in_array($payee['key'], [...$linked, ...$dismissed], true) && self::looksLikeFinancing($payee['name']))
            // A contract with the same instalment and no debit yet is most likely the one paid here.
            ->map(fn (array $payee) => $payee + ['match' => $open->first(fn (Financing $financing) => abs($financing->monthly_rate - $payee['amount']) < 1)])
            ->values()->all();
    }

    public static function looksLikeFinancing(string $name): bool
    {
        return (bool) preg_match('/kredit|darlehen|leasing|finanzierung|ratenkauf|bafög|kfw|credit|loan|santander|targobank|creditplus|consors|teambank|easycredit|volkswagen (bank|fin)|vw fin|bmw (bank|fin)|mercedes-benz (bank|mobility)|audi (bank|fin)|toyota (kredit|bank)|arval|ayvens|sixt leas|bundesverwaltungsamt/iu', $name);
    }

    /**
     * @return array{label: string, lender: ?string, kind: string, amount: float, debt: float, monthly: float, rate: float, ends_on: ?Carbon, interest_left: float, url: string}
     */
    private static function propertyRow(RealEstateLoan $loan, RealEstate $realEstate): array
    {
        $start = $loan->start_on ?? $realEstate->purchase_date;
        $passed = $start && ! $start->isFuture() ? (int) $start->diffInMonths(today()) : 0;
        $now = $loan->after($passed);
        $months = $now['balance'] > 0 && $loan->repayment_rate > 0 ? self::monthsToZero($loan) : null;

        return [
            'label' => $realEstate->name,
            'lender' => $loan->lender,
            'kind' => RealEstateLoan::kindLabels()[$loan->kind] ?? $loan->kind,
            'amount' => $loan->amount,
            'debt' => $now['balance'],
            'monthly' => $loan->monthlyRate(),
            'rate' => $loan->interest_rate,
            'ends_on' => $months !== null ? ($start ?? today())->copy()->addMonthsNoOverflow($months) : null,
            'interest_left' => $months !== null ? round($loan->after($months)['interest'] - $now['interest'], 2) : 0.0,
            'url' => route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'purchase']),
        ];
    }

    private static function monthsToZero(RealEstateLoan $loan): ?int
    {
        $rate = $loan->monthlyRate();
        $interest = $loan->interest_rate / 100 / 12;

        if ($rate <= $loan->amount * $interest) {
            return null;
        }

        return $interest > 0
            ? (int) ceil(-log(1 - $loan->amount * $interest / $rate) / log(1 + $interest))
            : (int) ceil($loan->amount / $rate);
    }

    /**
     * Total debt from today until the last loan is paid off.
     *
     * @param  Collection<int, Financing>  $loans
     * @param  EloquentCollection<int, RealEstate>  $properties
     * @return list<array{label: string, value: float}>
     */
    private static function curve(Collection $loans, EloquentCollection $properties, ?Carbon $until): array
    {
        if (! $until) {
            return [];
        }

        $months = max(1, (int) ceil(today()->diffInMonths($until)) + 1);
        $step = max(1, (int) ceil($months / self::CURVE_POINTS));
        $points = [];

        for ($month = 0; $month < $months + $step; $month += $step) {
            $day = today()->addMonthsNoOverflow($month);
            $value = (float) $loans->sum(fn (Financing $financing) => $financing->remainingDebt($day));

            foreach ($properties as $realEstate) {
                foreach ($realEstate->loans as $loan) {
                    $start = $loan->start_on ?? $realEstate->purchase_date;
                    $value += $loan->after($start && $start->lte($day) ? (int) $start->diffInMonths($day) : ($start ? 0 : $month))['balance'];
                }
            }

            $points[] = ['label' => $day->translatedFormat('M Y'), 'value' => round($value, 2)];
        }

        return $points;
    }

    /**
     * What is worth doing now.
     *
     * @param  Collection<int, Financing>  $loans
     * @param  Collection<int, Financing>  $leasing
     * @return list<array{icon: string, text: string}>
     */
    private static function hints(Collection $loans, Collection $leasing): array
    {
        $hints = [];
        $euro = fn (float $value) => number_format($value, 0, ',', '.').' €';

        foreach ($loans as $loan) {
            if ($loan->remainingDebt() > 0 && $loan->endsOn() === null) {
                $hints[] = ['icon' => '⚠️', 'text' => __(':name: the instalment does not repay the debt. Enter a term or raise the instalment.', ['name' => $loan->name])];
            }

            if ($loan->final_payment > 0 && ($end = $loan->endsOn()) && $end->between(today(), today()->addMonths(12))) {
                $hints[] = ['icon' => '🎈', 'text' => __(':name: the final payment of :amount is due in :month. Pay it, refinance it or hand the car back?', ['name' => $loan->name, 'amount' => $euro($loan->final_payment), 'month' => $end->translatedFormat('F Y')])];
            }
        }

        $expensive = $loans->filter(fn (Financing $loan) => $loan->remainingDebt() > 0)->sortByDesc(fn (Financing $loan) => $loan->effectiveRate())->first();

        if ($expensive && $loans->count() > 1 && $expensive->effectiveRate() >= 4) {
            $hints[] = ['icon' => '🎯', 'text' => __('Extra repayments help most with :name: it has the highest interest rate (:rate %).', ['name' => $expensive->name, 'rate' => number_format($expensive->effectiveRate(), 2, ',', '.')])];
        }

        foreach ($leasing as $contract) {
            if (($mileage = $contract->mileage()) && $mileage['excess'] > 0) {
                $hints[] = ['icon' => '🛣️', 'text' => $mileage['cost']
                    ? __(':name: at this pace you will drive :km km too many – about :cost extra.', ['name' => $contract->name, 'km' => number_format($mileage['excess'], 0, ',', '.'), 'cost' => $euro($mileage['cost'])])
                    : __(':name: at this pace you will drive :km km too many.', ['name' => $contract->name, 'km' => number_format($mileage['excess'], 0, ',', '.')])];
            }
        }

        return $hints;
    }
}
