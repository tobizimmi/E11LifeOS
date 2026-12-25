<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * What is really free until the next salary: the money on the accounts used for payments, minus all
 * regular debits that are booked before it arrives. Savings accounts without regular debits do not count.
 */
class UntilSalary
{
    /** Further ahead there is no next salary worth waiting for. */
    private const DAYS = 45;

    /**
     * @return ?array{date: string, days: int, name: string, salary: float, balance: float, income: float, fixed: float, free: float, per_day: float, usual_per_day: float, payments: list<array{date: string, name: string, amount: float}>, accounts: list<string>}
     */
    public static function for(User $user, int $householdId): ?array
    {
        $forecast = BalanceForecast::for(BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->get(), self::DAYS);

        if ($forecast === null) {
            return null;
        }

        $events = collect($forecast['events'])->filter(fn (array $event): bool => $event['date'] > today()->toDateString());
        $income = $events->where('amount', '>', 0)->reject(fn (array $event): bool => $event['frequency'] === 'weekly' || $event['category'] === FinanceCategories::TRANSFER);
        // The largest one: child benefit counts as salary, too.
        $largest = ($income->contains('category', 'salary') ? $income->where('category', 'salary') : $income)->sortByDesc('amount')->first();

        if ($largest === null) {
            return null;
        }

        $salary = $income->where('name', $largest['name'])->sortBy('date')->firstOrFail();
        $before = $events->filter(fn (array $event): bool => $event['date'] < $salary['date']);
        $used = collect($forecast['events'])->where('amount', '<', 0)->pluck('account')->push($salary['account'])->unique();
        $accounts = collect($forecast['accounts'])->filter(fn (array $row): bool => $used->contains($row['account']->name));
        $before = $before->filter(fn (array $event): bool => $used->contains($event['account']));

        $balance = (float) $accounts->sum('start');
        $fixed = (float) -$before->where('amount', '<', 0)->sum('amount');
        $other = (float) $before->where('amount', '>', 0)->sum('amount');
        $days = max(1, (int) today()->diffInDays(Carbon::parse($salary['date'])));
        $free = $balance + $other - $fixed;

        return [
            'date' => $salary['date'],
            'days' => $days,
            'name' => $salary['name'],
            'salary' => $salary['amount'],
            'balance' => round($balance, 2),
            'income' => round($other, 2),
            'fixed' => round($fixed, 2),
            'free' => round($free, 2),
            'per_day' => round(max(0, $free) / $days, 2),
            'usual_per_day' => round((float) $accounts->sum('variable_daily'), 2),
            'payments' => array_values($before->where('amount', '<', 0)->map(fn (array $event): array => ['date' => $event['date'], 'name' => $event['name'], 'amount' => -$event['amount']])->all()),
            'accounts' => array_values($accounts->map(fn (array $row): string => $row['account']->name)->all()),
        ];
    }
}
