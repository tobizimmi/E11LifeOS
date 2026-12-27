<?php

namespace App\Support\Finance;

use App\Models\FinanceDashboard;
use App\Models\FinancialReportRun;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\ContractOverview;
use Closure;

/**
 * The figures of the cards on one finance dashboard. Only what the chosen cards need is worked out, and
 * everything respects the scope of the dashboard.
 */
class DashboardData
{
    private User $user;

    private int $householdId;

    private FinanceScope $scope;

    private string $range = '1y';

    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(private FinanceOverview $overview) {}

    /**
     * @return array<string, array<string, mixed>> card key => data
     */
    public function for(User $user, int $householdId, FinanceDashboard $dashboard): array
    {
        $this->user = $user;
        $this->householdId = $householdId;
        $this->scope = $dashboard->financeScope()->ownedBy($user);
        $this->range = array_key_exists($dashboard->range, FinanceOverview::RANGES) ? $dashboard->range : '1y';
        $this->memo = [];
        $data = [];

        foreach ($dashboard->cards($user) as $card) {
            $data[$card['key']] = $this->card($card['key']);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function card(string $key): array
    {
        return match ($key) {
            'net_worth' => $this->wealth() + $this->overview->development($this->user, $this->scope, $this->wealth()['net'], $this->range),
            'composition', 'wealth_list' => $this->wealth() + ['slices' => $this->overview->slices($this->wealth())],
            'coach' => ['hints' => FinanceCoach::hints($this->user, $this->scope)],
            'month', 'categories', 'payees' => ['month' => $this->memo('month', fn () => FinanceCoach::month($this->user, $this->scope))],
            'cashflow' => $this->cashflow(),
            'until_salary' => ['until' => UntilSalary::for($this->user, $this->householdId)],
            'net_pay' => ['plan' => SalaryPlan::for($this->user, $this->householdId)],
            'upcoming' => ['payments' => FinanceCoach::upcoming($this->user, $this->householdId, $this->scope)],
            'bookings' => ['bookings' => $this->scope->bookings(FinancePeriod::queryFor($this->user, $this->householdId, today()->subMonths(3), today()->endOfDay()))->with('account')->orderByDesc('booked_on')->orderByDesc('id')->limit(8)->get()],
            'budgets' => ['budgets' => array_values(array_filter(Budgets::status($this->user, $this->householdId), fn (array $row) => ! in_array($row['budget']->category, $this->scope->excludedCategories, true)))],
            'tax' => $this->tax(),
            'portfolio', 'positions' => ['portfolio' => $this->portfolio()],
            'loans' => ['financing' => $this->financing()],
            'insurances' => ['insurance' => $this->insurance()],
            'fixed_costs' => $this->fixedCosts(),
            'deadlines' => ['dates' => $this->overview->dates($this->contracts(), $this->insurance(), $this->financing())],
            'goals' => ['goals' => SavingsGoal::where('user_id', $this->user->id)->with('bankAccount')->orderBy('position')->get()],
            'checks' => ['checks' => $this->overview->checks($this->statement(), $this->financing(), $this->insurance(), $this->portfolio())],
            'reports' => ['runs' => FinancialReportRun::where('user_id', $this->user->id)->whereNotNull('path')->orderByDesc('id')->limit(5)->get()],
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function wealth(): array
    {
        return $this->memo('wealth', fn () => $this->scope->netWorth(NetWorth::for($this->user)));
    }

    /**
     * Average income and expenses. With all bookings this is the cashflow analysis (own entries, rent and
     * dividends included); as soon as accounts or categories are left out, only the chosen bookings count.
     *
     * @return array<string, mixed>
     */
    private function cashflow(): array
    {
        if (! $this->scope->limitsBookings()) {
            $statement = $this->statement();
            $income = (float) $statement['income']['total'];
            $expenses = (float) $statement['expenses']['total'];
            $months = array_slice(CashflowStatement::history($this->user, 6), -6);
        } else {
            [$from, $to] = FinancePeriod::range('6m');
            $transactions = $this->scope->bookings(FinancePeriod::queryFor($this->user, $this->householdId, $from, $to))->get();
            $report = FinanceReport::build($transactions, $from, $to);
            $months = array_values(array_filter($report['monthly'], fn (array $month) => $month['income'] > 0 || $month['expenses'] > 0));
            $count = max(1, count($months));
            $income = round($report['income'] / $count, 2);
            $expenses = round($report['expenses'] / $count, 2);
        }

        return ['income' => $income, 'expenses' => $expenses, 'left' => round($income - $expenses, 2), 'rate' => $income > 0 ? round(($income - $expenses) / $income * 100, 1) : null, 'months' => $months, 'limited' => $this->scope->limitsBookings()];
    }

    /**
     * @return array<string, mixed>
     */
    private function tax(): array
    {
        $year = (int) now()->year;
        $suggestions = TaxSuggestions::between($this->user, $this->householdId, now()->startOfYear(), now()->endOfYear());

        return ['year' => $year, 'suggestions' => array_slice(array_reverse($suggestions), 0, 4), 'open' => count($suggestions), 'marked' => TaxYear::bookings($this->user, $this->householdId, $year)->count(), 'missing' => TaxSuggestions::withoutDocument($this->user, $this->householdId, $year)->count()];
    }

    /**
     * @return array<string, mixed>
     */
    private function fixedCosts(): array
    {
        $contracts = (float) ($this->contracts()['monthly'] ?? 0);
        $instalments = round($this->financing()['monthly'] + $this->financing()['leasing_monthly'], 2);
        $insurances = (float) $this->insurance()['monthly'];

        return ['total' => round($contracts + $instalments, 2), 'insurances' => $insurances, 'contracts' => max(0, round($contracts - $insurances, 2)), 'instalments' => $instalments];
    }

    /**
     * @return array<string, mixed>
     */
    private function statement(): array
    {
        return $this->memo('statement', fn () => CashflowStatement::for($this->user));
    }

    /**
     * @return array<string, mixed>
     */
    private function financing(): array
    {
        return $this->memo('financing', fn () => FinancingOverview::for($this->user));
    }

    /**
     * @return array<string, mixed>
     */
    private function insurance(): array
    {
        return $this->memo('insurance', fn () => Insurances::for($this->user));
    }

    /**
     * @return array<string, mixed>
     */
    private function contracts(): array
    {
        return $this->memo('contracts', fn () => ContractOverview::for($this->user, $this->householdId));
    }

    /**
     * @return ?array<string, mixed>
     */
    private function portfolio(): ?array
    {
        return $this->memo('portfolio', fn () => $this->overview->portfolio($this->user, $this->scope));
    }

    private function memo(string $key, Closure $value): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $value();
        }

        return $this->memo[$key];
    }
}
