<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUtilityStatement;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Letting: rent received per tenant and month, matching of bank bookings and the utility
 * statement (Nebenkostenabrechnung) per tenant.
 */
class RentalAccounting
{
    /**
     * Expected and received rent per tenant and month of a year.
     *
     * @return array{tenants: list<array{tenant: RealEstateTenant, months: array<int, array{expected: ?float, paid: float, status: string}>, expected: float, paid: float, arrears: float}>, expected: float, paid: float, arrears: float}
     */
    public static function rentOverview(RealEstate $realEstate, int $year): array
    {
        $start = Carbon::create($year, 1, 1);
        $tenants = $realEstate->tenants()->with(['payments', 'rentChanges'])->get()
            ->filter(fn (RealEstateTenant $tenant) => $tenant->daysIn($start, $start->copy()->endOfYear()) > 0)
            ->sortBy(fn (RealEstateTenant $tenant) => [$tenant->unit ?? '', $tenant->move_in_on->toDateString()]);
        $rows = [];

        foreach ($tenants as $tenant) {
            $months = [];

            for ($month = 1; $month <= 12; $month++) {
                $date = Carbon::create($year, $month, 1);
                $paid = round((float) $tenant->payments->filter(fn (RealEstateRentPayment $payment) => $payment->month->isSameMonth($date))->sum('amount'), 2);
                $expected = $tenant->livesInMonth($date) ? $tenant->owedIn($date) : null;
                $due = $date->copy()->day(min(28, max(1, $tenant->due_day)));

                $months[$month] = [
                    'expected' => $expected,
                    'paid' => $paid,
                    'status' => match (true) {
                        $expected === null => $paid > 0 ? 'paid' : 'none',
                        $paid >= $expected - 0.01 => 'paid',
                        $due->isFuture() => 'future',
                        $paid > 0 => 'partial',
                        default => 'open',
                    },
                ];
            }

            $expectedSoFar = collect($months)->filter(fn (array $row, int $month) => $row['expected'] !== null && Carbon::create($year, $month, 1)->day(min(28, max(1, $tenant->due_day)))->isPast())->sum('expected');
            $paidSoFar = collect($months)->filter(fn (array $row, int $month) => Carbon::create($year, $month, 1)->day(min(28, max(1, $tenant->due_day)))->isPast())->sum('paid');

            $rows[] = [
                'tenant' => $tenant,
                'months' => $months,
                'expected' => round((float) collect($months)->sum('expected'), 2),
                'paid' => round((float) collect($months)->sum('paid'), 2),
                'arrears' => round(max(0, $expectedSoFar - $paidSoFar), 2),
            ];
        }

        return [
            'tenants' => $rows,
            'expected' => round((float) collect($rows)->sum('expected'), 2),
            'paid' => round((float) collect($rows)->sum('paid'), 2),
            'arrears' => round((float) collect($rows)->sum('arrears'), 2),
        ];
    }

    /**
     * Index rent (§ 557b BGB): the cold rent changes in the same proportion as the consumer
     * price index since the base (move-in or last change). The new rent applies from the start
     * of the second month after the tenant received the letter, at most once a year.
     *
     * @return array{old: float, new: float, increase: float, percent: float, allowed: bool, allowed_from: Carbon, effective_on: Carbon}|null
     */
    public static function indexRent(RealEstateTenant $tenant, float $currentIndex, ?Carbon $letterOn = null): ?array
    {
        if (! $tenant->index_base || $tenant->index_base <= 0 || $currentIndex <= 0) {
            return null;
        }

        $letterOn ??= today();
        $old = $tenant->agreedRent()['cold'];
        $new = round($old * $currentIndex / $tenant->index_base, 2);

        return [
            'old' => round($old, 2),
            'new' => $new,
            'increase' => round($new - $old, 2),
            'percent' => round(($currentIndex / $tenant->index_base - 1) * 100, 2),
            'allowed' => $letterOn->gte($tenant->nextIndexChangeOn()),
            'allowed_from' => $tenant->nextIndexChangeOn(),
            'effective_on' => $letterOn->copy()->startOfMonth()->addMonths(2),
        ];
    }

    /**
     * Takes over an index adjustment: a rent change from the day it applies, the current index becomes the new base.
     *
     * @param  array{new: float, effective_on: Carbon}  $calculation
     */
    public static function applyIndexRent(RealEstateTenant $tenant, array $calculation, float $index, ?string $month): void
    {
        DB::transaction(function () use ($tenant, $calculation, $index, $month): void {
            $details = ['old_index' => $tenant->index_base, 'old_index_month' => $tenant->index_base_month, 'index' => $index, 'index_month' => $month, 'previous_change_on' => $tenant->last_rent_change_on?->toDateString()];
            $tenant->update(['index_base' => $index, 'index_base_month' => $month ?: now()->format('Y-m')]);
            RentHistory::add($tenant, [
                'created_by' => auth()->id(), 'kind' => RealEstateRentChange::INDEX, 'declared_on' => today()->toDateString(),
                'effective_on' => $calculation['effective_on']->toDateString(), 'new_cold_rent' => $calculation['new'], 'details' => $details,
            ]);
        });
    }

    /**
     * Months of a year in which the tenant has not (fully) paid although the rent was due.
     *
     * @return list<array{month: int, expected: float, paid: float, open: float}>
     */
    public static function openMonths(RealEstateTenant $tenant, int $year): array
    {
        $row = collect(self::rentOverview($tenant->realEstate, $year)['tenants'])->first(fn (array $row) => $row['tenant']->id === $tenant->id);

        return collect($row['months'] ?? [])
            ->filter(fn (array $month) => in_array($month['status'], ['open', 'partial'], true))
            ->map(fn (array $month, int $number) => ['month' => $number, 'expected' => (float) $month['expected'], 'paid' => $month['paid'], 'open' => round((float) $month['expected'] - $month['paid'], 2)])
            ->values()->all();
    }

    /**
     * Rent (incl. advance payments) received in a year – the income for Anlage V.
     */
    public static function receivedIn(RealEstate $realEstate, int $year): float
    {
        return round((float) RealEstateRentPayment::whereIn('tenant_id', $realEstate->tenants()->reorder()->select('id'))
            ->whereBetween('paid_on', [$year.'-01-01', $year.'-12-31'])->sum('amount'), 2);
    }

    /**
     * Assigns incoming bank bookings of the user to open months: same amount (total or cold
     * rent), booked from a week before the month until its end, with the tenant's reference in
     * payer or purpose. Returns the number of assigned payments.
     */
    public static function matchPayments(RealEstate $realEstate, User $user, int $householdId, int $year): int
    {
        $assigned = 0;
        $used = RealEstateRentPayment::whereNotNull('transaction_id')->pluck('transaction_id')->all();

        foreach (self::rentOverview($realEstate, $year)['tenants'] as $row) {
            $tenant = $row['tenant'];
            $reference = mb_strtolower($tenant->reference());

            if (mb_strlen($reference) < 3) {
                continue;
            }

            foreach ($row['months'] as $month => $status) {
                if (! in_array($status['status'], ['open', 'partial', 'future'], true) || $status['paid'] > 0) {
                    continue;
                }

                $date = Carbon::create($year, $month, 1);

                if ($date->isFuture() && ! $date->isCurrentMonth()) {
                    continue;
                }

                $match = Transaction::where('user_id', $user->id)->where('household_id', $householdId)
                    ->whereIn('amount', array_values(array_unique([$tenant->monthlyTotal($date), $tenant->owedIn($date), $tenant->rentOn($date)['cold']])))
                    ->whereBetween('booked_on', [$date->copy()->subDays(7)->toDateString(), $date->copy()->endOfMonth()->endOfDay()])
                    ->whereNotIn('id', $used)
                    ->orderBy('booked_on')->get()
                    ->first(fn (Transaction $transaction) => str_contains(mb_strtolower($transaction->counterparty.' '.$transaction->purpose), $reference));

                if ($match) {
                    RealEstateRentPayment::create([
                        'tenant_id' => $tenant->id,
                        'month' => $date->toDateString(),
                        'amount' => (float) $match->amount,
                        'paid_on' => $match->booked_on->toDateString(),
                        'transaction_id' => $match->id,
                    ]);
                    $used[] = $match->id;
                    $assigned++;
                }
            }
        }

        return $assigned;
    }

    /**
     * The utility statement per tenant ({@see UtilityStatements::calculate()}).
     *
     * @return array{period_days: int, total: float, landlord: float, co2: ?array<string, mixed>, warnings: list<string>, tenants: list<array{tenant: RealEstateTenant, days: int, lines: list<array<string, mixed>>, costs: float, advances: float, balance: float, labor: array{service: float, craftsman: float}, labor_lines: list<array{label: string, kind: string, total: float, amount: float}>, co2: ?float, suggested_advance: ?float}>}
     */
    public static function utilityStatement(RealEstateUtilityStatement $statement, ?Collection $tenants = null): array
    {
        return UtilityStatements::calculate($statement, $tenants);
    }
}
