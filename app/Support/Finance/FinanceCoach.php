<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\SavingTipState;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Addons;
use App\Support\InAppNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The little finance manager: watches the current month against the usual one and says what stands out
 * and what to do about it. Everything is computed from the member's own bookings and contracts.
 */
class FinanceCoach
{
    public const WARN = 'warn';

    public const TODO = 'todo';

    public const GOOD = 'good';

    /** Months a "usual" month is worked out from. */
    private const USUAL_MONTHS = 3;

    /**
     * The running month: spent, still to come, and what is left to spend.
     *
     * @return ?array{income: float, income_expected: float, spent: float, usual_until_today: float, usual: float, forecast: float, fixed_left: float, free: float, per_day: float, days_left: int, categories: list<array{key: string, label: string, icon: string, amount: float, usual: float}>, payees: list<array{name: string, amount: float, count: int}>}
     */
    public static function month(User $user, FinanceScope $scope): ?array
    {
        $household = $user->currentHousehold();

        if (! $household || ! $user->canUseAddon(Addons::FINANCE)) {
            return null;
        }

        $start = today()->startOfMonth();
        $before = $start->copy()->subMonths(self::USUAL_MONTHS);
        $bookings = self::bookings($user, $household->id, $scope, $before);

        if ($bookings->isEmpty()) {
            return null;
        }

        $current = $bookings->filter(fn (Transaction $transaction) => $transaction->booked_on->gte($start));
        $earlier = $bookings->diff($current);
        // Accounts connected only recently: divide by the months there really are.
        $months = max(1, min(self::USUAL_MONTHS, $earlier->map(fn (Transaction $transaction) => $transaction->booked_on->format('Y-m'))->unique()->count()));
        $spending = fn (Collection $group): float => (float) -$group->where('amount', '<', 0)->sum('amount');
        $dayOfMonth = today()->day;

        $income = (float) $current->where('amount', '>', 0)->sum('amount');
        $incomeUsual = (float) $earlier->where('amount', '>', 0)->sum('amount') / $months;
        $spent = $spending($current);
        $usual = $spending($earlier) / $months;
        $usualUntilToday = $spending($earlier->filter(fn (Transaction $transaction) => $transaction->booked_on->day <= $dayOfMonth)) / $months;
        $fixedLeft = self::fixedStillToCome($user, $household->id, $scope, $current);
        $incomeExpected = max($income, $incomeUsual);
        $free = $incomeExpected - $spent - $fixedLeft;
        $daysLeft = (int) today()->diffInDays($start->copy()->endOfMonth()->startOfDay()) + 1;

        $categories = $current->where('amount', '<', 0)->groupBy('category')->map(fn (Collection $group, string $category) => [
            'key' => $category,
            'label' => FinanceCategories::label($category),
            'icon' => FinanceCategories::icon($category),
            'amount' => round($spending($group), 2),
            'usual' => round($spending($earlier->where('category', $category)) / $months, 2),
        ])->sortByDesc('amount')->values()->all();

        $payees = $current->where('amount', '<', 0)->groupBy(fn (Transaction $transaction) => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose))
            ->map(fn (Collection $group) => ['name' => (string) ($group->first()->counterparty ?: $group->first()->purpose ?: '–'), 'amount' => round($spending($group), 2), 'count' => $group->count()])
            ->sortByDesc('amount')->take(6)->values()->all();

        return [
            'income' => round($income, 2),
            'income_expected' => round($incomeExpected, 2),
            'spent' => round($spent, 2),
            'usual_until_today' => round($usualUntilToday, 2),
            'usual' => round($usual, 2),
            // What is usually still spent after this day comes on top.
            'forecast' => round($spent + max(0, $usual - $usualUntilToday), 2),
            'fixed_left' => round($fixedLeft, 2),
            'free' => round($free, 2),
            'per_day' => round(max(0, $free) / $daysLeft, 2),
            'days_left' => $daysLeft,
            'categories' => $categories,
            'payees' => $payees,
        ];
    }

    /**
     * What stands out, the urgent things first. Hidden hints stay away until next month.
     *
     * @return list<array{key: string, level: string, icon: string, title: string, text: string, url: string}>
     */
    public static function hints(User $user, FinanceScope $scope): array
    {
        $household = $user->currentHousehold();

        if (! $household || ! $user->canUseAddon(Addons::FINANCE)) {
            return [];
        }

        $hints = [
            ...self::monthHints(self::month($user, $scope)),
            ...self::accountHints($user, $household->id, $scope),
            ...self::bookingHints($user, $household->id, $scope),
            ...self::budgetHints($user, $household->id, $scope),
            ...self::taxHints($user, $household->id),
        ];
        $month = now()->format('Y-m');
        $hidden = SavingTipState::where('user_id', $user->id)->where('key', 'like', 'coach:%')->where('status', SavingTipState::HIDDEN)->pluck('key')->all();
        $order = [self::WARN => 0, self::TODO => 1, self::GOOD => 2];
        $hints = array_filter(array_map(fn (array $hint) => ['key' => mb_substr('coach:'.$month.':'.$hint['key'], 0, 59)] + $hint, $hints), fn (array $hint) => ! in_array($hint['key'], $hidden, true));
        usort($hints, fn (array $a, array $b) => $order[$a['level']] <=> $order[$b['level']]);

        return $hints;
    }

    public static function hide(User $user, string $key): void
    {
        if (str_starts_with($key, 'coach:') && mb_strlen($key) <= 59) {
            SavingTipState::updateOrCreate(['user_id' => $user->id, 'key' => $key], ['status' => SavingTipState::HIDDEN]);
        }
    }

    /**
     * Puts new warnings into the bell, each only once a month.
     */
    public static function notify(User $user): int
    {
        $sent = 0;

        foreach (self::hints($user, new FinanceScope) as $hint) {
            // Budgets, price rises and low balances already have their own alerts.
            if ($hint['level'] !== self::WARN || str_contains($hint['key'], ':budget-') || str_contains($hint['key'], ':balance')) {
                continue;
            }

            $state = SavingTipState::firstOrCreate(['user_id' => $user->id, 'key' => 'told:'.$hint['key']], ['status' => SavingTipState::DONE]);

            if ($state->wasRecentlyCreated) {
                InAppNotifications::record($user, $hint['icon'].' '.$hint['title'], $hint['text'], $hint['url']);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Regular payments of this month that have not been booked yet.
     *
     * @return list<array{date: Carbon, name: string, amount: float}>
     */
    public static function upcoming(User $user, int $householdId, FinanceScope $scope, int $days = 30): array
    {
        $payments = [];
        $until = today()->addDays($days);
        $steps = ['monthly' => 1, 'bimonthly' => 2, 'quarterly' => 3, 'halfyearly' => 6, 'yearly' => 12];

        foreach (FinanceReport::recurring(self::bookings($user, $householdId, $scope, today()->subDays(400))->where('amount', '<', 0)) as $payment) {
            if (! isset($steps[$payment['frequency']])) {
                continue;
            }

            $next = Carbon::parse($payment['lastDate'])->addMonthsNoOverflow($steps[$payment['frequency']]);

            // Overdue by more than ten days: the payment has probably ended.
            if ($next->lt(today()->subDays(10)) || $next->gt($until)) {
                continue;
            }

            $payments[] = ['date' => $next->max(today()), 'name' => $payment['name'], 'amount' => $payment['amount']];
        }

        usort($payments, fn (array $a, array $b) => $a['date'] <=> $b['date']);

        return $payments;
    }

    private static function fixedStillToCome(User $user, int $householdId, FinanceScope $scope, Collection $current): float
    {
        $booked = $current->map(fn (Transaction $transaction) => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose))->all();
        $end = today()->endOfMonth();

        return (float) collect(self::upcoming($user, $householdId, $scope, 31))
            ->filter(fn (array $payment) => $payment['date']->lte($end) && ! in_array(FinanceReport::payeeKey($payment['name'], null), $booked, true))
            ->sum('amount');
    }

    /**
     * Counted bookings since a day: no duplicates, no transfers between own accounts.
     *
     * @return Collection<int, Transaction>
     */
    private static function bookings(User $user, int $householdId, FinanceScope $scope, Carbon $since): Collection
    {
        return $scope->bookings(FinancePeriod::queryFor($user, $householdId, $since->copy()->startOfDay(), today()->endOfDay()))
            ->where(fn ($query) => $query->whereNull('category')->orWhere('category', '!=', FinanceCategories::TRANSFER))
            ->orderBy('booked_on')->get()->toBase();
    }

    /**
     * @param  ?array<string, mixed>  $month
     * @return list<array<string, string>>
     */
    private static function monthHints(?array $month): array
    {
        if (! $month || $month['usual'] <= 0) {
            return [];
        }

        $hints = [];
        $url = route('finance.index', ['tab' => 'transactions']);
        $difference = $month['spent'] - $month['usual_until_today'];

        // The first days say little, and small sums are no news.
        if (today()->day >= 5 && $month['usual_until_today'] > 0 && abs($difference) >= 50) {
            $percent = $difference / $month['usual_until_today'] * 100;

            if ($percent >= 15) {
                $hints[] = ['key' => 'pace', 'level' => self::WARN, 'icon' => '🐇', 'title' => __('You are spending faster than usual'), 'text' => __(':spent so far, usually it is :usual by now. If it goes on like this, the month ends at about :forecast.', ['spent' => self::euro($month['spent']), 'usual' => self::euro($month['usual_until_today']), 'forecast' => self::euro($month['forecast'])]), 'url' => $url];
            } elseif ($percent <= -15) {
                $hints[] = ['key' => 'pace', 'level' => self::GOOD, 'icon' => '👍', 'title' => __('You are spending less than usual'), 'text' => __(':amount less than usual by this day. A good moment to put it aside.', ['amount' => self::euro(-$difference)]), 'url' => $url];
            }
        }

        if ($month['free'] < 0) {
            $hints[] = ['key' => 'free', 'level' => self::WARN, 'icon' => '🧯', 'title' => __('This month will probably not work out'), 'text' => __('With the debits still to come you will be about :amount over your income.', ['amount' => self::euro(-$month['free'])]), 'url' => $url];
        }

        foreach ($month['categories'] as $category) {
            if ($category['usual'] > 0 && $category['amount'] >= $category['usual'] * 1.3 && $category['amount'] - $category['usual'] >= 40) {
                $hints[] = ['key' => 'category-'.$category['key'], 'level' => self::WARN, 'icon' => $category['icon'], 'title' => __(':category: more than usual', ['category' => $category['label']]), 'text' => __(':amount this month, in a whole month it is usually :usual.', ['amount' => self::euro($category['amount']), 'usual' => self::euro($category['usual'])]), 'url' => route('finance.index', ['tab' => 'transactions', 'category' => $category['key']])];
            }
        }

        return array_slice($hints, 0, 4);
    }

    /**
     * @return list<array<string, string>>
     */
    private static function accountHints(User $user, int $householdId, FinanceScope $scope): array
    {
        $accounts = BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->when($scope->accountIds !== [], fn ($query) => $query->whereIn('id', $scope->accountIds))->get();
        $hints = [];

        if ($accounts->isNotEmpty() && ($negative = BalanceForecast::for($accounts, 30)['first_negative'] ?? null)) {
            $hints[] = ['key' => 'balance', 'level' => self::WARN, 'icon' => '🏦', 'title' => __(':account will probably be overdrawn', ['account' => $negative['account']]), 'text' => __('Expected on :date. Move money over in time.', ['date' => Carbon::parse($negative['date'])->translatedFormat('j. F')]), 'url' => route('finance.index', ['tab' => 'forecast'])];
        }

        $without = $accounts->whereNull('balance')->count();

        if ($without > 0) {
            $hints[] = ['key' => 'no-balance', 'level' => self::TODO, 'icon' => '✍️', 'title' => trans_choice(':count account has no balance yet|:count accounts have no balance yet', $without), 'text' => __('Enter it once, then your wealth and the forecast are right.'), 'url' => route('finance.index', ['tab' => 'accounts'])];
        }

        return $hints;
    }

    /**
     * Unusually large payments, price rises and bookings without a proper category.
     *
     * @return list<array<string, string>>
     */
    private static function bookingHints(User $user, int $householdId, FinanceScope $scope): array
    {
        $bookings = self::bookings($user, $householdId, $scope, today()->subDays(180));
        $expenses = $bookings->where('amount', '<', 0);
        $hints = [];
        $sorted = $expenses->map(fn (Transaction $transaction) => -$transaction->amount)->sort()->values();
        $median = $sorted->isEmpty() ? 0.0 : (float) $sorted[intdiv($sorted->count(), 2)];
        $payeeOf = fn (Transaction $transaction): string => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose);
        $seen = $expenses->countBy($payeeOf);

        foreach ($expenses->filter(fn (Transaction $transaction) => $transaction->booked_on->gte(today()->subDays(14)) && -$transaction->amount >= max(200, $median * 5) && $seen[$payeeOf($transaction)] === 1)->sortBy('amount')->take(2) as $large) {
            $hints[] = ['key' => 'large-'.$large->id, 'level' => self::TODO, 'icon' => '🔎', 'title' => __('Unusually large payment: :amount', ['amount' => self::euro(-$large->amount)]), 'text' => __(':payee on :date. Do you recognise it?', ['payee' => (string) ($large->counterparty ?: $large->purpose ?: '–'), 'date' => $large->booked_on->format('d.m.Y')]), 'url' => route('finance.index', ['tab' => 'transactions'])];
        }

        foreach (array_slice(array_filter(FinanceReport::recurring($expenses), fn (array $payment) => $payment['increase'] && Carbon::parse($payment['lastDate'])->gte(today()->subDays(45))), 0, 2) as $payment) {
            $hints[] = ['key' => 'price-'.substr(md5($payment['key']), 0, 12), 'level' => self::TODO, 'icon' => '📈', 'title' => __('More expensive: :name', ['name' => $payment['name']]), 'text' => __('Now :amount, :increase more than before. Compare or cancel?', ['amount' => self::euro($payment['amount'], 2), 'increase' => self::euro($payment['increase'], 2)]), 'url' => route('contracts.index')];
        }

        $open = $bookings->filter(fn (Transaction $transaction) => in_array($transaction->category, [null, FinanceCategories::OTHER], true) && $transaction->booked_on->gte(today()->subDays(60)))->count();

        if ($open >= 5) {
            $hints[] = ['key' => 'uncategorised', 'level' => self::TODO, 'icon' => '🗂️', 'title' => trans_choice(':count booking without a clear category|:count bookings without a clear category', $open), 'text' => __('Sort them once, the payees are remembered for next time.'), 'url' => route('finance.index', ['tab' => 'transactions', 'category' => FinanceCategories::OTHER])];
        }

        return $hints;
    }

    /**
     * @return list<array<string, string>>
     */
    private static function budgetHints(User $user, int $householdId, FinanceScope $scope): array
    {
        return collect(Budgets::status($user, $householdId))
            ->filter(fn (array $row) => $row['percent'] >= 80 && ! in_array($row['budget']->category, $scope->excludedCategories, true))
            ->map(fn (array $row) => [
                'key' => 'budget-'.$row['budget']->category, 'level' => self::WARN, 'icon' => $row['icon'],
                'title' => $row['percent'] >= 100 ? __('Budget used up: :name', ['name' => $row['label']]) : __('Budget almost used up: :name', ['name' => $row['label']]),
                'text' => __(':spent of :limit spent.', ['spent' => self::euro($row['spent']), 'limit' => self::euro($row['available'])]),
                'url' => route('finance.index', ['tab' => 'budgets']),
            ])->values()->all();
    }

    /**
     * @return list<array<string, string>>
     */
    private static function taxHints(User $user, int $householdId): array
    {
        $year = (int) now()->year;
        $hints = [];
        $suggested = count(TaxSuggestions::between($user, $householdId, now()->startOfYear(), now()->endOfYear()));

        if ($suggested > 0) {
            $hints[] = ['key' => 'tax-'.$suggested, 'level' => self::TODO, 'icon' => '🏛️', 'title' => trans_choice(':count booking may be tax-relevant|:count bookings may be tax-relevant', $suggested), 'text' => __('Check and mark them now, then the tax return is half done.'), 'url' => route('finance.index', ['tab' => 'tax', 'taxyear' => $year])];
        }

        $missing = TaxSuggestions::withoutDocument($user, $householdId, $year)->count();

        if ($missing > 0) {
            $hints[] = ['key' => 'tax-documents', 'level' => self::TODO, 'icon' => '📎', 'title' => trans_choice(':count tax booking without a document|:count tax bookings without a document', $missing), 'text' => __('Link the invoice from paperless or upload it there.'), 'url' => route('finance.index', ['tab' => 'tax', 'taxyear' => $year])];
        }

        return $hints;
    }

    private static function euro(float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, ',', '.').' €';
    }
}
