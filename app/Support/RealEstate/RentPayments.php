<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * Entering rent payments by hand: the whole month or a part of it, with the day it arrived.
 */
class RentPayments
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'amount' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            $prefix.'paid_on' => ['required', 'date', 'after:2000-01-01', 'before_or_equal:today'],
        ];
    }

    /**
     * What a month looks like for one tenant.
     *
     * @return array{expected: float, partial_month: bool, paid: float, open: float, payments: list<array{id: int, amount: float, paid_on: string, bank: bool}>}
     */
    public static function month(RealEstateTenant $tenant, Carbon $month): array
    {
        $payments = $tenant->payments()->whereYear('month', $month->year)->whereMonth('month', $month->month)->orderBy('paid_on')->get();
        $expected = $tenant->owedIn($month);
        $paid = round((float) $payments->sum('amount'), 2);

        return [
            'expected' => $expected,
            'partial_month' => $tenant->livesInMonth($month) && $tenant->shareOf($month) < 1,
            'paid' => $paid,
            'open' => round(max(0, $expected - $paid), 2),
            'payments' => array_values($payments->map(fn (RealEstateRentPayment $payment): array => [
                'id' => $payment->id, 'amount' => (float) $payment->amount, 'paid_on' => $payment->paid_on->toDateString(), 'bank' => $payment->transaction_id !== null,
            ])->all()),
        ];
    }

    public static function add(RealEstateTenant $tenant, Carbon $month, float $amount, ?string $paidOn = null): RealEstateRentPayment
    {
        return RealEstateRentPayment::create([
            'tenant_id' => $tenant->id, 'month' => $month->copy()->startOfMonth()->toDateString(), 'amount' => round($amount, 2),
            'paid_on' => $paidOn ?? self::usualDay($month)->toDateString(),
        ]);
    }

    /**
     * Today, or for another month a day close to it.
     */
    public static function usualDay(Carbon $month): Carbon
    {
        return today()->min($month->copy()->endOfMonth())->max($month->copy()->subDays(7))->min(today())->startOfDay();
    }
}
