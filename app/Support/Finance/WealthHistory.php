<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\NetWorthItem;
use App\Models\NetWorthSnapshot;
use App\Models\PortfolioSnapshot;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Net worth over time for a scope. The evening snapshots hold one sum per group; portfolios are read from
 * their own valuations (more exact, and right for any selection) and single accounts are counted back
 * from today's balance with their bookings.
 */
class WealthHistory
{
    /**
     * @return list<array{date: Carbon, value: float}>
     */
    public static function for(User $user, FinanceScope $scope, ?Carbon $from = null, ?Carbon $until = null): array
    {
        $portfolioIds = $scope->portfolios($user);
        $portfolio = self::portfolioValues($portfolioIds);
        $snapshots = NetWorthSnapshot::where('user_id', $user->id)
            ->when($from, fn ($query) => $query->where('taken_on', '>=', $from->toDateString()))
            ->when($until, fn ($query) => $query->where('taken_on', '<=', $until->toDateString().' 23:59:59'))
            ->orderBy('taken_on')->get();

        // Only securities: every day with a valuation counts, not only those with a net worth snapshot.
        if ($scope->groups === ['portfolio']) {
            $values = [];

            foreach (array_keys($portfolio) as $day) {
                if ((! $from || $day >= $from->toDateString()) && (! $until || $day <= $until->toDateString())) {
                    $values[] = ['date' => Carbon::parse($day), 'value' => $portfolio[$day]];
                }
            }

            return $values;
        }

        $balances = $scope->accountIds !== [] && $scope->has('accounts') ? self::accountBalances($user, $scope->accountIds) : null;
        $items = $scope->itemIds !== [] ? NetWorthItem::where('user_id', $user->id)->whereIn('id', $scope->itemIds)->get() : null;

        // Very old snapshots have no breakdown: only the total is known, which is of no use for a part.
        $snapshots = $snapshots->filter(fn (NetWorthSnapshot $snapshot) => $scope->coversAllWealth() || ($snapshot->breakdown ?? []) !== []);

        return $snapshots->map(function (NetWorthSnapshot $snapshot) use ($scope, $portfolio, $portfolioIds, $balances, $items): array {
            $day = $snapshot->taken_on->toDateString();
            $breakdown = $snapshot->breakdown ?? [];

            if ($breakdown === []) {
                return ['date' => $snapshot->taken_on, 'value' => $snapshot->netWorth()];
            }

            $value = 0.0;

            foreach (FinanceScope::GROUPS as $group) {
                if (! $scope->has($group)) {
                    continue;
                }

                $amount = match (true) {
                    $group === 'portfolio' && $portfolioIds !== [] => self::lastUntil($portfolio, $day) ?? 0.0,
                    $group === 'accounts' && $balances !== null => $balances($day),
                    // There is no history per entry, so chosen entries count with today's value.
                    $group === 'other_assets' && $items !== null => (float) $items->reject->isLiability()->sum('value'),
                    $group === 'other_liabilities' && $items !== null => (float) $items->filter->isLiability()->sum('value'),
                    default => (float) ($breakdown[$group] ?? 0),
                };
                $value += in_array($group, FinanceScope::DEBTS, true) ? -$amount : $amount;
            }

            return ['date' => $snapshot->taken_on, 'value' => round($value, 2)];
        })->values()->all();
    }

    /**
     * Points for a line chart, at most about 120, always with the last one.
     *
     * @param  list<array{date: Carbon, value: float}>  $history
     * @return list<array{label: string, value: float}>
     */
    public static function points(array $history): array
    {
        $step = max(1, (int) ceil(count($history) / 120));
        $last = count($history) - 1;
        $points = array_filter($history, fn (int $index) => $index % $step === 0 || $index === $last, ARRAY_FILTER_USE_KEY);

        return array_values(array_map(fn (array $point) => ['label' => $point['date']->translatedFormat('j. M Y'), 'value' => $point['value']], $points));
    }

    /**
     * Value of the portfolios together per day with a valuation.
     *
     * @param  list<int>  $ids
     * @return array<string, float>
     */
    private static function portfolioValues(array $ids): array
    {
        $latest = [];
        $days = [];

        foreach (PortfolioSnapshot::whereIn('portfolio_id', $ids)->orderBy('taken_at')->toBase()->get(['portfolio_id', 'taken_at', 'total_value']) as $snapshot) {
            $latest[$snapshot->portfolio_id] = (float) $snapshot->total_value;
            $days[substr((string) $snapshot->taken_at, 0, 10)] = round(array_sum($latest), 2);
        }

        return $days;
    }

    /**
     * @param  array<string, float>  $values  by day, ascending
     */
    private static function lastUntil(array $values, string $day): ?float
    {
        $found = null;

        foreach ($values as $date => $value) {
            if ($date > $day) {
                break;
            }

            $found = $value;
        }

        return $found;
    }

    /**
     * Balance of the accounts at the end of a day: today's balance minus everything booked later.
     *
     * @param  list<int>  $ids
     * @return callable(string): float
     */
    private static function accountBalances(User $user, array $ids): callable
    {
        $accounts = BankAccount::where('user_id', $user->id)->whereIn('id', $ids)->get();
        $today = (float) $accounts->sum(fn (BankAccount $account) => (float) $account->currentBalance());
        $booked = Transaction::whereIn('bank_account_id', $accounts->pluck('id'))->whereNull('duplicate_of_id')->toBase()
            ->get(['booked_on', 'amount'])->groupBy(fn ($row) => substr((string) $row->booked_on, 0, 10))->map(fn ($rows) => (float) $rows->sum('amount'));

        return fn (string $day): float => round($today - (float) $booked->filter(fn (float $sum, string $date) => $date > $day)->sum(), 2);
    }
}
