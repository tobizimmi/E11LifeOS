<?php

namespace App\Support\Finance\Reports;

use App\Models\BankAccount;
use App\Models\Financing;
use App\Models\NetWorthSnapshot;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\PortfolioTransaction;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Addons;
use App\Support\ContractOverview;
use App\Support\Finance\Budgets;
use App\Support\Finance\CashflowStatement;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\FinanceOverview;
use App\Support\Finance\FinancePeriod;
use App\Support\Finance\FinanceReport;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\Insurances;
use App\Support\Finance\NetWorth;
use App\Support\Finance\RetirementPlan;
use App\Support\Finance\TaxCategories;
use App\Support\Finance\TaxYear;
use App\Support\Portfolio\Analytics;
use App\Support\Portfolio\Valuation;
use App\Support\RealEstate\RealEstateLink;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Turns the chosen sections into plain blocks (key figures, tables, bars, a line, text) that the
 * preview and the PDF draw in the same way. Without an app user in the session (scheduler) the caller
 * signs the member in for the time of the run, see ReportRunner.
 */
class ReportBuilder
{
    /** Rows of "top" lists. */
    private const TOP = 10;

    private const MAX_BOOKINGS = 1000;

    private User $user;

    private int $householdId;

    private Carbon $from;

    private Carbon $to;

    /** @var list<int> */
    private array $accountIds = [];

    private bool $compare = false;

    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(private Valuation $valuation, private Analytics $analytics, private FinanceOverview $overview) {}

    /**
     * @param  list<string>  $sections
     * @param  list<int>  $accountIds  bank accounts to look at (none: all)
     * @return list<array{key: string, title: string, blocks: list<array<string, mixed>>}>
     */
    public function build(User $user, int $householdId, array $sections, Carbon $from, Carbon $to, array $accountIds = [], bool $compare = false): array
    {
        $this->user = $user;
        $this->householdId = $householdId;
        $this->from = $from;
        $this->to = $to;
        $this->accountIds = $accountIds;
        $this->compare = $compare;
        $this->memo = [];
        $catalogue = ReportSections::all();

        return array_map(function (string $key) use ($catalogue) {
            try {
                $blocks = $this->section($key);
            } catch (Throwable $exception) {
                // One broken section must not cost the whole report.
                report($exception);
                $blocks = [self::note(__('This section could not be created.'))];
            }

            return ['key' => $key, 'title' => $catalogue[$key]['label'], 'blocks' => $blocks];
        }, ReportSections::clean($user, $sections));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function section(string $key): array
    {
        return match ($key) {
            'summary' => $this->summary(),
            'months' => $this->months(),
            'categories' => $this->categories(),
            'income' => $this->income(),
            'split' => $this->split(),
            'recurring' => $this->recurring(),
            'payees' => $this->payees(),
            'largest' => $this->largest(),
            'budgets' => $this->budgets(),
            'tips' => $this->tips(),
            'bookings' => $this->bookings(),
            'net_worth' => $this->netWorth(),
            'net_worth_history' => $this->netWorthHistory(),
            'accounts' => $this->accounts(),
            'goals' => $this->goals(),
            'real_estate' => $this->realEstate(),
            'retirement' => $this->retirement(),
            'checks' => $this->checks(),
            'portfolio' => $this->portfolio(),
            'positions' => $this->positions(),
            'allocation' => $this->allocation(),
            'dividends' => $this->dividends(),
            'trades' => $this->trades(),
            'loans' => $this->loans(),
            'leasing' => $this->leasing(),
            'loan_plan' => $this->loanPlan(),
            'insurances' => $this->insurances(),
            'contracts' => $this->contracts(),
            'deadlines' => $this->deadlines(),
            'taxes' => $this->taxes(),
            default => [],
        };
    }

    // ── Income and expenses ──────────────────────────────────────────────

    private function summary(): array
    {
        $report = $this->finance();

        if ($report['count'] === 0) {
            return [self::note(__('No bookings in this period.'))];
        }

        $before = $this->compare ? $this->financeBefore() : null;
        $hint = fn (string $key, float $now): string => $before && $before['count'] > 0
            ? __(':change to the period before', ['change' => self::signed($now - $before[$key])])
            : __('Ø :amount per month', ['amount' => self::euro($now / $report['monthCount'])]);

        return [self::kpis([
            [__('Total income'), self::euro($report['income']), $hint('income', $report['income'])],
            [__('Expenses'), self::euro($report['expenses']), $hint('expenses', $report['expenses'])],
            [__('Left over'), self::euro($report['balance']), $hint('balance', $report['balance'])],
            [__('Savings rate'), $report['savingsRate'] !== null ? self::percent($report['savingsRate']) : '–', $before && $before['savingsRate'] !== null ? __('before: :value', ['value' => self::percent($before['savingsRate'])]) : null],
        ])];
    }

    private function months(): array
    {
        $months = $this->finance()['monthly'];

        return $this->finance()['count'] === 0 ? [self::note(__('No bookings in this period.'))] : [
            ['type' => 'pairs', 'legend' => [__('Total income'), __('Expenses')], 'rows' => array_map(fn (array $month) => ['label' => $month['label'], 'a' => $month['income'], 'b' => $month['expenses'], 'a_text' => self::euro($month['income']), 'b_text' => self::euro($month['expenses']), 'result' => self::signed($month['income'] - $month['expenses'])], $months)],
        ];
    }

    private function categories(): array
    {
        $report = $this->finance();

        if ($report['categories'] === []) {
            return [self::note(__('No bookings in this period.'))];
        }

        $before = $this->compare && $this->financeBefore()['count'] > 0 ? collect($this->financeBefore()['categories'])->keyBy('key') : null;

        return [self::bars(array_map(fn (array $category) => [
            'label' => $category['label'],
            'value' => $category['amount'],
            'text' => self::euro($category['amount']),
            'hint' => self::percent($category['share']).($before ? ' · '.self::signed($category['amount'] - ($before->get($category['key'])['amount'] ?? 0)) : ''),
        ], $report['categories']), $before ? __('Share of all expenses and change to the period before.') : __('Share of all expenses.'))];
    }

    private function income(): array
    {
        $income = $this->transactions()->filter(fn (Transaction $transaction) => $transaction->amount > 0 && $transaction->category !== FinanceCategories::TRANSFER);

        if ($income->isEmpty()) {
            return [self::note(__('No income in this period.'))];
        }

        $rows = $income->groupBy(fn (Transaction $transaction) => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose))
            ->map(fn (Collection $group) => ['name' => (string) ($group->first()->counterparty ?: $group->first()->purpose ?: '–'), 'category' => FinanceCategories::label((string) $group->first()->category), 'count' => $group->count(), 'amount' => (float) $group->sum('amount')])
            ->sortByDesc('amount');

        return [self::table([__('Source'), __('Category'), '#'.__('Bookings'), '#'.__('Amount (€)')],
            $rows->take(self::TOP * 2)->map(fn (array $row) => [$row['name'], $row['category'], (string) $row['count'], self::euro($row['amount'], 2)])->values()->all(),
            [__('Total'), '', (string) $income->count(), self::euro((float) $income->sum('amount'), 2)])];
    }

    private function split(): array
    {
        $split = $this->finance()['split'];

        if ($split['needs'] === null) {
            return [self::note(__('No income in this period.'))];
        }

        return [self::table([__('Area'), '#'.__('Amount (€)'), '#'.__('Share of total'), '#'.__('Guideline')], [
            [__('Needs'), self::euro($split['amounts']['needs']), self::percent($split['needs']), '50 %'],
            [__('Wishes & lifestyle'), self::euro($split['amounts']['wants']), self::percent($split['wants']), '30 %'],
            [__('Left for saving'), self::euro(max(0, $this->finance()['balance'])), self::percent($split['savings']), '20 %'],
        ])];
    }

    private function recurring(): array
    {
        $report = $this->finance();
        $names = ['weekly' => __('weekly'), 'monthly' => __('monthly'), 'bimonthly' => __('every 2 months'), 'quarterly' => __('quarterly'), 'halfyearly' => __('half-yearly'), 'yearly' => __('yearly')];

        return $report['recurring'] === [] ? [self::note(__('No recurring payments recognised in this period.'))] : [
            self::table([__('Payee'), __('Rhythm'), '#'.__('Amount (€)'), '#'.__('Increase'), '#'.__('Per year')],
                array_map(fn (array $row) => [$row['name'], $names[$row['frequency']] ?? $row['frequency'], self::euro($row['amount'], 2), $row['increase'] ? '+'.self::euro($row['increase'], 2) : '', self::euro($row['yearly'])], $report['recurring']),
                [__('Total'), '', self::euro($report['recurringMonthly'], 2).' / '.__('month'), '', self::euro($report['recurringMonthly'] * 12)]),
        ];
    }

    private function payees(): array
    {
        return $this->finance()['payees'] === [] ? [self::note(__('No bookings in this period.'))] : [
            self::bars(array_map(fn (array $payee) => ['label' => $payee['name'], 'value' => $payee['amount'], 'text' => self::euro($payee['amount']), 'hint' => trans_choice(':count booking|:count bookings', $payee['count'])], $this->finance()['payees'])),
        ];
    }

    private function largest(): array
    {
        $expenses = $this->transactions()->filter(fn (Transaction $transaction) => $transaction->amount < 0 && $transaction->category !== FinanceCategories::TRANSFER)->sortBy('amount')->take(self::TOP);

        return $expenses->isEmpty() ? [self::note(__('No bookings in this period.'))] : [self::table([__('Date'), __('Payee'), __('Category'), '#'.__('Amount (€)')], $expenses->map(fn (Transaction $transaction) => $this->bookingRow($transaction))->values()->all())];
    }

    private function budgets(): array
    {
        $status = Budgets::status($this->user, $this->householdId, $this->to->copy()->min(now()));

        return $status === [] ? [self::note(__('No budgets set up.'))] : [
            self::text(__('Month: :month', ['month' => $this->to->copy()->min(now())->translatedFormat('F Y')])),
            self::table([__('Budget'), '#'.__('Available'), '#'.__('Spent'), '#'.__('Left'), '#'.__('Used')], array_map(fn (array $row) => [$row['label'], self::euro($row['available']), self::euro($row['spent']), self::euro($row['remaining']), self::percent($row['percent'], 0)], $status)),
        ];
    }

    private function tips(): array
    {
        $report = $this->finance();

        return $report['suggestions'] === [] ? [self::note(__('Nothing noticeable in this period.'))] : [
            ...($report['potential'] > 0 ? [self::text(__('Together about :amount per year.', ['amount' => self::euro($report['potential'])]))] : []),
            ...array_map(fn (array $tip) => ['type' => 'tip', 'title' => $tip['title'].($tip['yearly'] > 0 ? ' · ~'.self::euro($tip['yearly']).' / '.__('year') : ''), 'text' => $tip['text']], $report['suggestions']),
        ];
    }

    private function bookings(): array
    {
        $bookings = $this->transactions()->sortByDesc('booked_on')->values();

        if ($bookings->isEmpty()) {
            return [self::note(__('No bookings in this period.'))];
        }

        return array_values(array_filter([
            self::table([__('Date'), __('Payee'), __('Category'), '#'.__('Amount (€)')], $bookings->take(self::MAX_BOOKINGS)->map(fn (Transaction $transaction) => $this->bookingRow($transaction))->all()),
            $bookings->count() > self::MAX_BOOKINGS ? self::note(__('Only the latest :shown of :count bookings are listed.', ['shown' => self::MAX_BOOKINGS, 'count' => $bookings->count()])) : null,
        ]));
    }

    // ── Wealth ───────────────────────────────────────────────────────────

    private function netWorth(): array
    {
        $netWorth = $this->memo('net_worth', fn () => NetWorth::for($this->user));
        $rows = [];

        foreach ($netWorth['groups'] as $group) {
            if ($group['rows'] === []) {
                continue;
            }

            $sign = $group['liability'] ? -1 : 1;
            $rows[] = ['strong' => true, 'cells' => [$group['label'], self::euro($sign * $group['total'])]];

            foreach ($group['rows'] as $row) {
                $rows[] = ['indent' => true, 'cells' => [$row['label'], $row['value'] !== null ? self::euro($sign * $row['value']) : '–']];
            }
        }

        return [
            self::kpis([[__('Assets'), self::euro($netWorth['assets']), null], [__('Debts'), self::euro($netWorth['liabilities']), null], [__('Net worth'), self::euro($netWorth['net']), null]]),
            self::table([__('Position'), '#'.__('Value')], $rows, [__('Net worth'), self::euro($netWorth['net'])]),
            self::note(__('As of :date.', ['date' => today()->format('d.m.Y')])),
        ];
    }

    private function netWorthHistory(): array
    {
        $all = NetWorthSnapshot::where('user_id', $this->user->id)->where('taken_on', '<=', $this->to->toDateString().' 23:59:59')->orderBy('taken_on')->get();
        $start = $all->last(fn (NetWorthSnapshot $snapshot) => $snapshot->taken_on->lte($this->from)) ?? $all->first();
        $end = $all->last();

        if (! $start || ! $end || $start->is($end)) {
            return [self::note(__('There are not enough stored values in this period yet. A value is stored every evening.'))];
        }

        $shown = $all->filter(fn (NetWorthSnapshot $snapshot) => $snapshot->taken_on->gte($start->taken_on))->values();
        // A single month is too short for a curve that says something: show the months before as well.
        $shown = $shown->count() < 20 ? $all->filter(fn (NetWorthSnapshot $snapshot) => $snapshot->taken_on->gte($this->to->copy()->subMonths(6)))->values() : $shown;
        $change = $end->netWorth() - $start->netWorth();

        return [
            self::kpis([
                [__('At the start'), self::euro($start->netWorth()), $start->taken_on->format('d.m.Y')],
                [__('At the end'), self::euro($end->netWorth()), $end->taken_on->format('d.m.Y')],
                [__('Change in value'), self::signed($change), $start->netWorth() != 0 ? self::percent($change / abs($start->netWorth()) * 100) : null],
            ]),
            self::line($shown->map(fn (NetWorthSnapshot $snapshot) => ['label' => $snapshot->taken_on->format('d.m.Y'), 'value' => $snapshot->netWorth()])->all()),
        ];
    }

    private function accounts(): array
    {
        $accounts = BankAccount::where('user_id', $this->user->id)->where('household_id', $this->householdId)->when($this->accountIds !== [], fn ($query) => $query->whereIn('id', $this->accountIds))->orderBy('name')->get();

        if ($accounts->isEmpty()) {
            return [self::note(__('No bank accounts yet.'))];
        }

        $movements = $this->transactions()->groupBy('bank_account_id');
        $sum = fn (?Collection $group, int $sign): float => (float) ($group?->filter(fn (Transaction $transaction) => $transaction->amount * $sign > 0)->sum('amount') ?? 0);
        $balances = $accounts->mapWithKeys(fn (BankAccount $account) => [$account->id => $account->currentBalance()]);

        return [
            self::table([__('Account'), '#'.__('Money in'), '#'.__('Money out'), '#'.__('Balance today')],
                $accounts->map(fn (BankAccount $account) => [$account->name, self::euro($sum($movements->get($account->id), 1), 2), self::euro($sum($movements->get($account->id), -1), 2), $balances[$account->id] !== null ? self::euro($balances[$account->id], 2) : '–'])->all(),
                [__('Total'), '', '', self::euro((float) $balances->sum(), 2)]),
            self::note(__('Money in and out include transfers between your own accounts.')),
        ];
    }

    private function goals(): array
    {
        $goals = SavingsGoal::where('user_id', $this->user->id)->with('bankAccount')->orderBy('position')->get();

        return $goals->isEmpty() ? [self::note(__('No savings goals yet.'))] : [
            self::bars($goals->map(fn (SavingsGoal $goal) => ['label' => $goal->name, 'value' => min(100, $goal->progress()), 'text' => self::euro($goal->savedSoFar()).' / '.self::euro($goal->target_amount), 'hint' => self::percent($goal->progress(), 0).($goal->monthlyNeeded() ? ' · '.__(':amount per month needed', ['amount' => self::euro($goal->monthlyNeeded())]) : '')])->all(), null, 100),
        ];
    }

    private function realEstate(): array
    {
        $properties = RealEstateLink::properties($this->user, $this->householdId);

        if ($properties->isEmpty()) {
            return [self::note(__('No properties yet.'))];
        }

        $groups = collect(NetWorth::for($this->user)['groups']);
        $debts = collect(FinancingOverview::for($this->user)['property'])->groupBy('label')->map(fn (Collection $rows) => (float) $rows->sum('debt'));
        $values = collect($groups->firstWhere('key', 'real_estate')['rows'] ?? []);
        $rows = $values->map(fn (array $row) => [$row['label'], $row['hint'] ?? '', self::euro((float) $row['value']), self::euro($debts[$row['label']] ?? 0), self::euro((float) $row['value'] - ($debts[$row['label']] ?? 0))])->all();

        return [self::table([__('Property (real estate)'), __('Basis'), '#'.__('Value'), '#'.__('Debt'), '#'.__('Equity')], $rows, [__('Total'), '', self::euro((float) $values->sum('value')), self::euro((float) $debts->sum()), self::euro((float) $values->sum('value') - (float) $debts->sum())])];
    }

    private function retirement(): array
    {
        $inputs = RetirementPlan::inputs($this->user);
        $result = RetirementPlan::calculate($inputs);

        return [
            self::kpis([
                [__('Pension gap per month'), self::euro($result['gap']), __('in today’s money')],
                [__('Gap covered at :age', ['age' => $inputs['retirement_age']]), self::percent(min(100, $result['coverage']), 0), null],
                [__('Financially free at'), $result['freedom_age'] !== null ? __(':age years', ['age' => $result['freedom_age']]) : '–', null],
            ]),
            self::text(__(':projected of :needed capital', ['projected' => self::euro($result['capital_projected']), 'needed' => self::euro($result['capital_needed'])])),
        ];
    }

    private function checks(): array
    {
        $checks = $this->overview->checks(CashflowStatement::for($this->user), FinancingOverview::for($this->user), Insurances::for($this->user), $this->overview->portfolio($this->user));
        $words = ['good' => __('good'), 'fair' => __('could be better'), 'bad' => __('act')];

        return [self::table([__('Check'), __('Value'), __('Rating'), __('What it means')], array_map(fn (array $check) => [$check['label'], $check['value'], $words[$check['status']], $check['text']], $checks))];
    }

    // ── Portfolio ────────────────────────────────────────────────────────

    private function portfolio(): array
    {
        $rows = $this->positionRows();

        if ($rows === []) {
            return [self::note(__('No positions in the portfolio.'))];
        }

        $summary = $this->valuation->summary($rows);
        $chart = $this->valuation->chart($this->portfolioIds(), $this->from->copy()->min(now()->subMonths(3)));
        $chart = array_values(array_filter($chart, fn (array $point) => $point['at'] <= $this->to->toDateString()));

        return array_values(array_filter([
            self::kpis([
                [__('Value today'), self::euro($summary['value']), trans_choice(':count position|:count positions', $summary['count'])],
                [__('Invested'), self::euro($summary['cost']), null],
                [__('Gain'), self::signed($summary['gain']), $summary['gain_percent'] !== null ? self::percent($summary['gain_percent']) : null],
            ]),
            count($chart) > 1 ? self::line(array_map(fn (array $point) => ['label' => Carbon::parse($point['at'])->format('d.m.Y'), 'value' => $point['value']], $chart)) : null,
        ]));
    }

    private function positions(): array
    {
        $rows = $this->positionRows();
        $summary = $this->valuation->summary($rows);

        return $rows === [] ? [self::note(__('No positions in the portfolio.'))] : [self::table(
            [__('Security'), '#'.__('Quantity'), '#'.__('Price'), '#'.__('Value'), '#'.__('Share of total'), '#'.__('Gain')],
            array_map(fn (array $row) => [$row['position']->name ?: $row['position']->symbol, rtrim(rtrim(number_format($row['position']->quantity, 4, ',', '.'), '0'), ','), $row['price'] !== null ? self::euro($row['price'], 2) : '–', self::euro($row['value']), self::percent($row['weight']), self::signed($row['gain']).($row['gain_percent'] !== null ? ' ('.self::percent($row['gain_percent']).')' : '')], $rows),
            [__('Total'), '', '', self::euro($summary['value']), '', self::signed($summary['gain'])],
        )];
    }

    private function allocation(): array
    {
        $rows = $this->positionRows();

        if ($rows === []) {
            return [self::note(__('No positions in the portfolio.'))];
        }

        $types = ['stock' => __('Stock'), 'etf' => 'ETF', 'fund' => __('Fund'), 'crypto' => __('Crypto'), 'bond' => __('Bond'), 'other' => __('Other')];
        $blocks = [];

        foreach (['type' => __('By kind'), 'sector' => __('By sector'), 'country' => __('By country')] as $by => $heading) {
            $shares = array_slice($this->analytics->allocation($rows, $by), 0, self::TOP);

            // Nothing is known about sector or country: the heading alone says nothing.
            if (count($shares) === 1 && $shares[0]['label'] === '—') {
                continue;
            }

            $blocks[] = self::bars(array_map(fn (array $share) => ['label' => $share['label'] === '—' ? __('unknown') : ($by === 'type' ? ($types[$share['label']] ?? $share['label']) : $share['label']), 'value' => $share['value'], 'text' => self::euro($share['value']), 'hint' => self::percent($share['percent'])], $shares), $heading);
        }

        return $blocks;
    }

    private function dividends(): array
    {
        $dividends = $this->portfolioTransactions()->where('type', 'dividend')->values();

        if ($dividends->isEmpty()) {
            return [self::note(__('No dividends in this period.'))];
        }

        $net = fn (PortfolioTransaction $transaction): float => $transaction->cashFlow() / ($transaction->currency !== 'EUR' && $transaction->exchange_rate > 0 ? $transaction->exchange_rate : 1.0);

        return [self::table([__('Date'), __('Security'), '#'.__('Net amount')], $dividends->map(fn (PortfolioTransaction $transaction) => [Carbon::parse($transaction->executed_on)->format('d.m.Y'), $transaction->name ?: $transaction->symbol, self::euro($net($transaction), 2)])->all(), [__('Total'), '', self::euro((float) $dividends->sum($net), 2)])];
    }

    private function trades(): array
    {
        $labels = ['buy' => __('Purchase'), 'sell' => __('Sale')];
        $trades = $this->portfolioTransactions()->whereIn('type', array_keys($labels))->values();

        return $trades->isEmpty() ? [self::note(__('No trades in this period.'))] : [self::table([__('Date'), __('Kind'), __('Security'), '#'.__('Quantity'), '#'.__('Price')], $trades->map(fn (PortfolioTransaction $trade) => [Carbon::parse($trade->executed_on)->format('d.m.Y'), $labels[$trade->type], $trade->name ?: $trade->symbol, rtrim(rtrim(number_format($trade->quantity, 4, ',', '.'), '0'), ','), number_format($trade->price, 2, ',', '.').' '.($trade->currency === 'EUR' ? '€' : $trade->currency)])->all())];
    }

    // ── Loans, insurances, contracts ─────────────────────────────────────

    private function loans(): array
    {
        $overview = FinancingOverview::for($this->user);
        $rows = $overview['loans']->map(function (Financing $loan) {
            $paid = $loan->schedule()->totalsBetween($this->from, $this->to);

            return [$loan->name, $loan->lender ?? '', self::percent($loan->effectiveRate(), 2), self::euro($loan->monthly_rate), self::euro($paid['interest']), $loan->endsOn()?->format('m/Y') ?? '–', self::euro($loan->remainingDebt())];
        })->concat(array_map(fn (array $loan) => [$loan['label'], $loan['lender'] ?? $loan['kind'], self::percent($loan['rate'], 2), self::euro($loan['monthly']), '', $loan['ends_on']?->format('m/Y') ?? '–', self::euro($loan['debt'])], $overview['property']))->all();

        return $rows === [] ? [self::note(__('No loans.'))] : [
            self::kpis([
                [__('Debt today'), self::euro($overview['debt']), null],
                [__('Per month'), self::euro($overview['monthly']), null],
                [__('Interest still to pay'), self::euro($overview['interest_left']), null],
                [__('Debt-free'), $overview['debt_free_on']?->translatedFormat('M Y') ?? '–', null],
            ]),
            self::table([__('Loan'), __('Bank / lender'), '#'.__('Interest rate'), '#'.__('Instalment'), '#'.__('Interest in the period'), '#'.__('Until'), '#'.__('Debt left')], $rows, [__('Total'), '', '', self::euro($overview['monthly']), '', '', self::euro($overview['debt'])]),
        ];
    }

    private function leasing(): array
    {
        $leasing = FinancingOverview::for($this->user)['leasing'];

        return $leasing->isEmpty() ? [self::note(__('No leasing contracts.'))] : [
            self::table([__('Contract'), __('Leasing company'), '#'.__('Instalment'), '#'.__('Until'), '#'.__('Instalments left'), '#'.__('Still to be paid'), '#'.__('Kilometres')], $leasing->map(function (Financing $contract) {
                $mileage = $contract->mileage();

                return [$contract->name, $contract->lender ?? '', self::euro($contract->monthly_rate, 2), $contract->endsOn()?->format('d.m.Y') ?? '–', (string) $contract->monthsLeft(), self::euro($contract->remainingPayments()), $mileage ? ($mileage['driven'] !== null ? number_format($mileage['driven'], 0, ',', '.').' / ' : '').number_format($mileage['allowed_total'], 0, ',', '.') : '–'];
            })->all()),
        ];
    }

    private function loanPlan(): array
    {
        $blocks = [];

        foreach (FinancingOverview::for($this->user)['loans'] as $loan) {
            $years = $loan->schedule()->years();

            if ($years !== []) {
                $blocks[] = self::table([__('Year'), '#'.__('Paid'), '#'.__('Interest'), '#'.__('Repayment'), '#'.__('Debt left')], array_map(fn (array $year) => [(string) $year['year'], self::euro($year['payments'], 2), self::euro($year['interest'], 2), self::euro($year['principal'], 2), self::euro($year['balance'], 2)], $years), null, $loan->name);
            }
        }

        return $blocks === [] ? [self::note(__('No loans.'))] : $blocks;
    }

    private function insurances(): array
    {
        $folder = Insurances::for($this->user);

        return $folder['rows'] === [] ? [self::note(__('No insurances yet.'))] : [
            self::table([__('Insurance'), __('Policy number'), '#'.__('Sum insured'), '#'.__('Premium'), '#'.__('Per year'), '#'.__('Cancel by')],
                array_map(fn (array $row) => [$row['title'].($row['provider'] && ! str_contains($row['title'], $row['provider']) ? ' ('.$row['provider'].')' : ''), $row['policy_number'] ?? '', $row['sum_insured'] !== null ? self::euro($row['sum_insured']) : '–', self::euro($row['premium'], 2).' '.(Insurances::intervals()[$row['interval']] ?? ''), self::euro($row['monthly'] * 12), $row['cancelled_to'] ? __('cancelled') : ($row['cancel_by'] && $row['days_left'] >= 0 ? Carbon::parse($row['cancel_by'])->format('d.m.Y') : '–')], $folder['rows']),
                [__('Total'), '', '', '', self::euro($folder['yearly']), '']),
            ...($folder['gaps'] !== [] ? [self::note(__('Essential insurances not found: :names', ['names' => implode(', ', array_column($folder['gaps'], 'label'))]))] : []),
        ];
    }

    private function contracts(): array
    {
        $overview = ContractOverview::for($this->user, $this->householdId);

        return $overview['contracts'] === [] ? [self::note(__('No contracts yet.'))] : [
            self::table([__('Contract'), __('Provider'), __('Category'), '#'.__('Per month'), '#'.__('Per year'), '#'.__('Cancel by')],
                array_map(fn (array $contract) => [$contract['item']->title, $contract['provider'] ?? '', $contract['category'] ?? '', self::euro($contract['monthly'], 2), self::euro($contract['monthly'] * 12), $contract['cancel_by'] ? Carbon::parse($contract['cancel_by'])->format('d.m.Y') : '–'], $overview['contracts']),
                [__('Total'), '', '', self::euro($overview['monthly'], 2), self::euro($overview['yearly']), '']),
        ];
    }

    private function deadlines(): array
    {
        $dates = $this->overview->dates(ContractOverview::for($this->user, $this->householdId), Insurances::for($this->user), FinancingOverview::for($this->user), 30);

        return $dates === [] ? [self::note(__('Nothing due in the next six months.'))] : [self::table([__('Date'), __('What')], array_map(fn (array $date) => [$date['date']->format('d.m.Y'), $date['title']], $dates))];
    }

    private function taxes(): array
    {
        $tax = TaxYear::build($this->user, $this->householdId, $this->to->year);
        $rows = [];

        foreach ($tax['deductions'] as $key => $row) {
            if ($row['spent'] > 0) {
                $rows[] = [TaxCategories::label($key), TaxCategories::all()[$key]['form'], self::euro($row['spent'], 2), self::euro($row['deductible'], 2)];
            }
        }

        foreach (['household_services', 'craftsman'] as $key) {
            if ($tax['credits'][$key]['spent'] > 0) {
                $rows[] = [TaxCategories::label($key), TaxCategories::all()[$key]['form'], self::euro($tax['credits'][$key]['spent'], 2), __(':amount tax credit', ['amount' => self::euro($tax['credits'][$key]['credit'], 2)])];
            }
        }

        $blocks = [self::text(__('Tax year :year', ['year' => $tax['year']]))];
        $blocks[] = $rows === [] ? self::note(__('No bookings are marked as tax-relevant this year.')) : self::table([__('Category'), __('Form'), '#'.__('Spent'), '#'.__('Deductible amount')], $rows);

        if ($tax['portfolio']) {
            $blocks[] = self::table([__('Investments'), '#'.__('Amount (€)')], [[__('Dividends'), self::euro($tax['portfolio']['dividends'], 2)], [__('Taxes already paid'), self::euro($tax['portfolio']['taxes_paid'], 2)], [__('Saver’s allowance used'), self::euro($tax['portfolio']['allowance_used'], 2)]]);
        }

        $blocks[] = self::note(__('An overview for your tax return, no tax advice.'));

        return $blocks;
    }

    // ── Data ─────────────────────────────────────────────────────────────

    /**
     * @return Collection<int, Transaction>
     */
    private function transactions(): Collection
    {
        return $this->memo('transactions', fn () => $this->transactionsBetween($this->from, $this->to));
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function transactionsBetween(Carbon $from, Carbon $to): Collection
    {
        return FinancePeriod::queryFor($this->user, $this->householdId, $from, $to)
            ->when($this->accountIds !== [], fn ($query) => $query->whereIn('bank_account_id', $this->accountIds))
            ->with('account')->get()->toBase();
    }

    /**
     * @return array<string, mixed>
     */
    private function finance(): array
    {
        return $this->memo('finance', fn () => FinanceReport::build($this->transactions(), $this->from, $this->to));
    }

    /**
     * @return array<string, mixed>
     */
    private function financeBefore(): array
    {
        return $this->memo('before', function () {
            [$from, $to] = ReportPeriod::previous($this->from, $this->to);

            return FinanceReport::build($this->transactionsBetween($from, $to), $from, $to);
        });
    }

    /**
     * @return list<int>
     */
    private function portfolioIds(): array
    {
        return $this->user->canUseAddon(Addons::PORTFOLIO) ? Portfolio::where('user_id', $this->user->id)->pluck('id')->all() : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function positionRows(): array
    {
        return $this->memo('positions', fn () => $this->valuation->rows(PortfolioPosition::whereIn('portfolio_id', $this->portfolioIds())->with('portfolio')->get(), storedOnly: true));
    }

    /**
     * @return Collection<int, PortfolioTransaction>
     */
    private function portfolioTransactions(): Collection
    {
        return $this->memo('trades', fn () => PortfolioTransaction::whereIn('portfolio_id', $this->portfolioIds())->whereBetween('executed_on', [$this->from->toDateString(), $this->to->toDateString().' 23:59:59'])->orderBy('executed_on')->get()->toBase());
    }

    private function memo(string $key, Closure $value): mixed
    {
        return $this->memo[$key] ??= $value();
    }

    // ── Blocks ───────────────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private function bookingRow(Transaction $transaction): array
    {
        return [$transaction->booked_on->format('d.m.Y'), mb_strimwidth((string) ($transaction->counterparty ?: $transaction->purpose ?: '–'), 0, 60, '…'), FinanceCategories::label((string) $transaction->category), self::euro((float) $transaction->amount, 2)];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: ?string}>  $items
     */
    private static function kpis(array $items): array
    {
        return ['type' => 'kpis', 'items' => $items];
    }

    /**
     * @param  list<string>  $columns  numeric (right-aligned) ones start with "#"
     * @param  array<int, mixed>  $rows  cells, or ['cells' => …, 'strong' => true, 'indent' => true]
     * @param  ?list<string>  $total
     */
    private static function table(array $columns, array $rows, ?array $total = null, ?string $caption = null): array
    {
        return [
            'type' => 'table',
            'caption' => $caption,
            'columns' => array_map(fn (string $column) => ['label' => ltrim($column, '#'), 'number' => str_starts_with($column, '#')], $columns),
            'rows' => array_map(fn (array $row) => isset($row['cells']) ? $row + ['strong' => false, 'indent' => false] : ['cells' => $row, 'strong' => false, 'indent' => false], array_values($rows)),
            'total' => $total,
        ];
    }

    /**
     * @param  array<int, array{label: string, value: float, text: string, hint: ?string}>  $rows
     */
    private static function bars(array $rows, ?string $caption = null, ?float $max = null): array
    {
        return ['type' => 'bars', 'caption' => $caption, 'rows' => $rows, 'max' => $max ?? max(0.01, (float) (collect($rows)->max('value') ?? 0))];
    }

    /**
     * @param  array<int, array{label: string, value: float}>  $points
     */
    private static function line(array $points): array
    {
        $step = max(1, (int) ceil(count($points) / 90));
        $last = count($points) - 1;
        $points = array_values(array_filter($points, fn (int $index) => $index % $step === 0 || $index === $last, ARRAY_FILTER_USE_KEY));
        $values = array_column($points, 'value');

        return ['type' => 'line', 'points' => $points, 'min' => self::euro((float) min($values)), 'max' => self::euro((float) max($values))];
    }

    private static function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    private static function note(string $text): array
    {
        return ['type' => 'note', 'text' => $text];
    }

    private static function euro(float $value, int $decimals = 0): string
    {
        $rounded = round($value, $decimals);

        return ($rounded < 0 ? '−' : '').number_format(abs($rounded), $decimals, ',', '.').' €';
    }

    private static function signed(float $value): string
    {
        return ($value > 0 ? '+' : '').self::euro($value);
    }

    private static function percent(float $value, int $decimals = 1): string
    {
        return ($value < 0 ? '−' : '').number_format(abs($value), $decimals, ',', '.').' %';
    }
}
