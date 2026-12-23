<?php

namespace App\Support\Finance;

use App\Models\NetWorthSnapshot;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\Addons;
use App\Support\ContractOverview;
use App\Support\Portfolio\Valuation;
use Illuminate\Support\Carbon;

/**
 * Everything about the member's money on one page: net worth and how it is made up, cash flow, portfolio,
 * debts, insurances, fixed costs, goals, the next deadlines and a few checks on how healthy it all is.
 */
class FinanceOverview
{
    /** Ranges of the net worth chart in days (0: everything). */
    public const RANGES = ['3m' => 92, '1y' => 366, 'all' => 0];

    /** Groups of the net worth shown as one slice each; property loans are deducted as debt. */
    private const SLICES = ['accounts', 'portfolio', 'real_estate', 'other_assets'];

    public function __construct(private Valuation $valuation) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, string $range = '1y'): array
    {
        $household = $user->currentHousehold();
        $statement = CashflowStatement::for($user);
        $financing = FinancingOverview::for($user);
        $insurance = Insurances::for($user);
        $contracts = $household ? ContractOverview::for($user, $household->id) : null;
        $netWorth = NetWorth::for($user);
        $portfolio = $this->portfolio($user);

        return [
            'net_worth' => $netWorth + $this->development($user, $netWorth['net'], $range),
            'slices' => $this->slices($netWorth),
            'cashflow' => [
                'income' => $statement['income']['total'],
                'expenses' => $statement['expenses']['total'],
                'left' => $statement['cashflow'],
                'rate' => $statement['income']['total'] > 0 ? round($statement['cashflow'] / $statement['income']['total'] * 100, 1) : null,
                'reserve_months' => $statement['reserve_months'],
                'has_data' => $statement['income']['total'] > 0 || $statement['expenses']['total'] > 0,
                'months' => array_slice(CashflowStatement::history($user, 6), -6),
            ],
            'portfolio' => $portfolio,
            'financing' => $financing,
            'insurance' => $insurance,
            'contracts' => ['monthly' => $contracts['monthly'] ?? 0.0, 'count' => count($contracts['contracts'] ?? [])],
            'fixed_costs' => round(($contracts['monthly'] ?? 0.0) + $financing['monthly'] + $financing['leasing_monthly'], 2),
            'goals' => SavingsGoal::where('user_id', $user->id)->with('bankAccount')->orderBy('position')->get(),
            'budgets' => $household && $user->canUseAddon(Addons::FINANCE) ? array_slice(Budgets::status($user, $household->id), 0, 5) : [],
            'dates' => $this->dates($contracts, $insurance, $financing),
            'checks' => $this->checks($statement, $financing, $insurance, $portfolio),
        ];
    }

    /**
     * Net worth over time and how it changed in 30 days and in a year.
     *
     * @return array{points: list<array{label: string, value: float}>, change_month: ?float, change_year: ?float}
     */
    public function development(User $user, float $net, string $range = '1y'): array
    {
        $days = self::RANGES[$range] ?? self::RANGES['1y'];
        $history = NetWorthSnapshot::where('user_id', $user->id)->orderBy('taken_on')->get();
        $before = fn (Carbon $day): ?float => $history->last(fn (NetWorthSnapshot $snapshot) => $snapshot->taken_on->lte($day))?->netWorth();
        $month = $before(today()->subDays(30));
        $year = $before(today()->subYear());
        $shown = $days > 0 ? $history->filter(fn (NetWorthSnapshot $snapshot) => $snapshot->taken_on->gte(today()->subDays($days)))->values() : $history;
        // Enough points for a smooth line, always with the latest one.
        $step = max(1, (int) ceil($shown->count() / 120));

        return [
            'points' => $shown->filter(fn (NetWorthSnapshot $snapshot, int $index) => $index % $step === 0 || $index === $shown->count() - 1)
                ->map(fn (NetWorthSnapshot $snapshot) => ['label' => $snapshot->taken_on->translatedFormat('j. M Y'), 'value' => $snapshot->netWorth()])->values()->all(),
            'change_month' => $month !== null ? round($net - $month, 2) : null,
            'change_year' => $year !== null ? round($net - $year, 2) : null,
        ];
    }

    /**
     * @param  array{groups: list<array<string, mixed>>}  $netWorth
     * @return list<array{key: string, label: string, icon: string, value: float, percent: float}>
     */
    private function slices(array $netWorth): array
    {
        $groups = collect($netWorth['groups'])->filter(fn (array $group) => in_array($group['key'], self::SLICES, true) && $group['total'] > 0);
        $total = (float) $groups->sum('total');

        return $groups->map(fn (array $group) => ['key' => $group['key'], 'label' => $group['label'], 'icon' => $group['icon'], 'value' => $group['total'], 'percent' => round($group['total'] / $total * 100, 1)])->values()->all();
    }

    /**
     * Value and gain of all portfolios with the largest positions; null without the module or any position.
     *
     * @return ?array{value: float, cost: float, gain: float, gain_percent: ?float, day_change: float, day_change_percent: ?float, count: int, top: list<array<string, mixed>>, points: list<array{label: string, value: float}>, largest: float}
     */
    public function portfolio(User $user): ?array
    {
        if (! $user->canUseAddon(Addons::PORTFOLIO)) {
            return null;
        }

        $ids = Portfolio::where('user_id', $user->id)->pluck('id')->all();
        $positions = PortfolioPosition::whereIn('portfolio_id', $ids)->get();

        if ($positions->isEmpty()) {
            return null;
        }

        $rows = $this->valuation->rows($positions, storedOnly: true);
        $bySecurity = collect($rows)->groupBy(fn (array $row) => $row['position']->symbol)->map(fn ($group) => [
            'name' => $group->first()['position']->name ?: $group->first()['position']->symbol,
            'value' => round($group->sum('value'), 2),
            'gain' => round($group->sum('gain'), 2),
            'weight' => round($group->sum('weight'), 1),
        ])->sortByDesc('value')->values();

        return $this->valuation->summary($rows) + [
            'top' => $bySecurity->take(5)->all(),
            'largest' => (float) $bySecurity->max('weight'),
            'points' => array_map(fn (array $point) => ['label' => Carbon::parse($point['at'])->translatedFormat('j. M Y'), 'value' => $point['value']], $this->valuation->chart($ids, now()->subMonths(6))),
        ];
    }

    /**
     * Deadlines of contracts, insurances, loans and leasing in the next months, the earliest first.
     *
     * @param  ?array<string, mixed>  $contracts
     * @param  array<string, mixed>  $insurance
     * @param  array<string, mixed>  $financing
     * @return list<array{date: Carbon, icon: string, title: string, url: string}>
     */
    public function dates(?array $contracts, array $insurance, array $financing, int $limit = 8): array
    {
        $until = today()->addMonths(6);
        $dates = [];
        $insured = array_column($insurance['rows'], 'item_id');

        foreach ($contracts['contracts'] ?? [] as $contract) {
            if ($contract['cancel_by'] && ! in_array($contract['item']->id, $insured, true)) {
                $dates[] = ['date' => Carbon::parse($contract['cancel_by']), 'icon' => '📄', 'title' => __(':name: last day to cancel', ['name' => $contract['item']->title]), 'url' => $contract['url']];
            }
        }

        foreach ($insurance['rows'] as $row) {
            if ($row['cancel_by'] && $row['cancelled_to'] === null) {
                $dates[] = ['date' => Carbon::parse($row['cancel_by']), 'icon' => $row['icon'], 'title' => __(':name: last day to cancel', ['name' => $row['title']]), 'url' => route('insurance.index', ['open' => $row['item_id']])];
            }
        }

        foreach ([...$financing['loans'], ...$financing['leasing']] as $contract) {
            $url = route('financing.index', ['open' => $contract->id]);

            if ($contract->cancel_by) {
                $dates[] = ['date' => $contract->cancel_by, 'icon' => $contract->icon(), 'title' => __('Deadline: :name', ['name' => $contract->name]), 'url' => $url];
            }

            if ($end = $contract->endsOn()) {
                $dates[] = ['date' => $end, 'icon' => $contract->icon(), 'title' => $contract->isLeasing() ? __('Leasing ends: :name', ['name' => $contract->name]) : __('Last instalment: :name', ['name' => $contract->name]), 'url' => $url];
            }
        }

        $dates = array_filter($dates, fn (array $date) => $date['date']->betweenIncluded(today(), $until));
        usort($dates, fn (array $a, array $b) => $a['date'] <=> $b['date']);

        return array_slice($dates, 0, $limit);
    }

    /**
     * Rules of thumb with a traffic light; those without data are left out.
     *
     * @param  array<string, mixed>  $statement
     * @param  array<string, mixed>  $financing
     * @param  array<string, mixed>  $insurance
     * @param  ?array<string, mixed>  $portfolio
     * @return list<array{status: string, label: string, value: string, text: string}>
     */
    public function checks(array $statement, array $financing, array $insurance, ?array $portfolio): array
    {
        $checks = [];
        $income = (float) $statement['income']['total'];
        $percent = fn (float $value): string => number_format($value, 0, ',', '.').' %';
        $status = fn (bool $good, bool $fair): string => $good ? 'good' : ($fair ? 'fair' : 'bad');

        if ($income > 0 && $statement['expenses']['total'] > 0) {
            $rate = $statement['cashflow'] / $income * 100;
            $checks[] = ['status' => $status($rate >= 15, $rate >= 5), 'label' => __('Savings rate'), 'value' => $percent($rate), 'text' => __('Share of your income that is left. 15 % or more is strong.')];
        }

        if ($statement['reserve_months'] !== null) {
            $months = $statement['reserve_months'];
            $checks[] = ['status' => $status($months >= 3, $months >= 1), 'label' => __('Emergency fund'), 'value' => trans_choice(':count month|:count months', (int) round($months), ['count' => number_format($months, 1, ',', '.')]), 'text' => __('So long your accounts cover your expenses. Aim for three months or more.')];
        }

        $burden = $financing['monthly'] + $financing['leasing_monthly'];

        if ($income > 0 && $burden > 0) {
            $share = $burden / $income * 100;
            $checks[] = ['status' => $status($share <= 30, $share <= 40), 'label' => __('Burden of instalments'), 'value' => $percent($share), 'text' => __('Loans and leasing compared to your income. Up to 30 % is comfortable, banks get cautious from 40 %.')];
        }

        $expensive = collect($financing['loans'])->filter(fn ($loan) => $loan->remainingDebt() > 0)->max(fn ($loan) => $loan->effectiveRate());

        if ($expensive !== null && $expensive > 0) {
            $checks[] = ['status' => $status($expensive < 5, $expensive < 9), 'label' => __('Most expensive loan'), 'value' => number_format($expensive, 2, ',', '.').' %', 'text' => __('Repaying expensive loans first is usually better than investing.')];
        }

        $gaps = count($insurance['gaps']);
        $checks[] = ['status' => $status($gaps === 0, false), 'label' => __('Essential insurances'), 'value' => $gaps === 0 ? __('complete') : trans_choice(':count is missing|:count are missing', $gaps), 'text' => $gaps === 0 ? __('Nothing essential is missing.') : implode(', ', array_column($insurance['gaps'], 'label'))];

        if ($portfolio && $portfolio['count'] > 1) {
            $checks[] = ['status' => $status($portfolio['largest'] <= 25, $portfolio['largest'] <= 50), 'label' => __('Largest position'), 'value' => $percent($portfolio['largest']), 'text' => __('Share of a single security in your portfolio. A broad ETF may well be more.')];
        }

        return $checks;
    }
}
