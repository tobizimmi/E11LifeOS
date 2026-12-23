<?php

namespace App\Support\Finance\Reports;

use App\Models\User;
use App\Support\Addons;

/**
 * The building blocks of a finance report and ready-made selections to start from.
 */
class ReportSections
{
    /**
     * @return array<string, array{group: string, label: string, text: string, addon: ?string}>
     */
    public static function all(): array
    {
        $section = fn (string $group, string $label, string $text, ?string $addon = null) => ['group' => $group, 'label' => $label, 'text' => $text, 'addon' => $addon];

        return [
            'summary' => $section('cashflow', __('Key figures'), __('Income, expenses, what is left and the savings rate'), Addons::FINANCE),
            'months' => $section('cashflow', __('Income and expenses per month'), __('Month by month as bars'), Addons::FINANCE),
            'categories' => $section('cashflow', __('Expenses by category'), __('Where the money went, with share and change'), Addons::FINANCE),
            'income' => $section('cashflow', __('Income by source'), __('Salary, refunds and other income'), Addons::FINANCE),
            'split' => $section('cashflow', __('50/30/20 check'), __('Needs, wishes and saving compared to the guideline'), Addons::FINANCE),
            'recurring' => $section('cashflow', __('Recurring payments'), __('Regular debits with yearly cost and price increases'), Addons::FINANCE),
            'payees' => $section('cashflow', __('Largest payees'), __('Who received most of your money'), Addons::FINANCE),
            'largest' => $section('cashflow', __('Largest single expenses'), __('The biggest bookings of the period'), Addons::FINANCE),
            'budgets' => $section('cashflow', __('Budgets'), __('Spent and left per budget'), Addons::FINANCE),
            'tips' => $section('cashflow', __('Savings potential'), __('What could be saved'), Addons::FINANCE),
            'bookings' => $section('cashflow', __('List of all bookings'), __('Every booking of the period (can get long)'), Addons::FINANCE),

            'net_worth' => $section('wealth', __('Net worth'), __('Assets and debts with all entries')),
            'net_worth_history' => $section('wealth', __('Net worth over time'), __('Chart and change in the period')),
            'accounts' => $section('wealth', __('Bank accounts'), __('Balance and movement per account'), Addons::FINANCE),
            'goals' => $section('wealth', __('Savings goals'), __('Progress and what is needed per month')),
            'real_estate' => $section('wealth', __('Real estate'), __('Value, debt and equity per property'), Addons::REAL_ESTATE),
            'retirement' => $section('wealth', __('Pension & freedom'), __('Pension gap and the way to financial freedom')),
            'checks' => $section('wealth', __('Financial health'), __('Rules of thumb with a traffic light')),

            'portfolio' => $section('portfolio', __('Portfolio at a glance'), __('Value, gain and development'), Addons::PORTFOLIO),
            'positions' => $section('portfolio', __('Positions'), __('All securities with value, share and gain'), Addons::PORTFOLIO),
            'allocation' => $section('portfolio', __('Allocation'), __('By kind of security, sector and country'), Addons::PORTFOLIO),
            'dividends' => $section('portfolio', __('Dividends'), __('Dividends received in the period'), Addons::PORTFOLIO),
            'trades' => $section('portfolio', __('Trades'), __('Purchases and sales in the period'), Addons::PORTFOLIO),

            'loans' => $section('obligations', __('Loans'), __('Debt, interest and repayment, including property loans')),
            'leasing' => $section('obligations', __('Leasing'), __('Instalments, term and kilometres')),
            'loan_plan' => $section('obligations', __('Repayment plan'), __('Year by year until the last instalment')),
            'insurances' => $section('obligations', __('Insurances'), __('Policies with number, premium, cover and deadline')),
            'contracts' => $section('obligations', __('Contracts'), __('Cost and cancellation deadline of all contracts')),
            'deadlines' => $section('obligations', __('Next deadlines'), __('What needs a decision in the next six months')),

            'taxes' => $section('tax', __('Tax-relevant amounts'), __('Deductible expenses and credits of the year'), Addons::FINANCE),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function groups(): array
    {
        return [
            'cashflow' => __('Income & expenses'),
            'wealth' => __('Wealth'),
            'portfolio' => __('Portfolio'),
            'obligations' => __('Loans, insurances & contracts'),
            'tax' => __('Taxes'),
        ];
    }

    /**
     * The sections a member may use.
     *
     * @return array<string, array{group: string, label: string, text: string, addon: ?string}>
     */
    public static function availableTo(User $user): array
    {
        return array_filter(self::all(), fn (array $section) => $section['addon'] === null || $user->canUseAddon($section['addon']));
    }

    /**
     * @return array<string, array{icon: string, name: string, text: string, period: string, sections: list<string>}>
     */
    public static function presets(): array
    {
        return [
            'month' => ['icon' => '🗓️', 'name' => __('Monthly report'), 'text' => __('What came in, what went out and what changed'), 'period' => 'last_month', 'sections' => ['summary', 'categories', 'income', 'budgets', 'largest', 'net_worth_history', 'deadlines']],
            'wealth' => ['icon' => '💎', 'name' => __('Wealth report'), 'text' => __('Net worth, portfolio, properties and debts'), 'period' => 'last_quarter', 'sections' => ['net_worth_history', 'net_worth', 'accounts', 'portfolio', 'positions', 'real_estate', 'loans', 'goals', 'checks']],
            'year' => ['icon' => '🎆', 'name' => __('Annual accounts'), 'text' => __('The whole year with taxes and dividends'), 'period' => 'last_year', 'sections' => ['summary', 'months', 'categories', 'income', 'recurring', 'net_worth_history', 'net_worth', 'portfolio', 'dividends', 'loans', 'insurances', 'taxes']],
            'portfolio' => ['icon' => '📈', 'name' => __('Portfolio report'), 'text' => __('Positions, allocation, dividends and trades'), 'period' => 'last_quarter', 'sections' => ['portfolio', 'positions', 'allocation', 'dividends', 'trades']],
            'bank' => ['icon' => '🏦', 'name' => __('Self-disclosure for the bank'), 'text' => __('Everything a bank asks for a loan'), 'period' => '12m', 'sections' => ['summary', 'net_worth', 'accounts', 'portfolio', 'real_estate', 'loans', 'leasing', 'insurances']],
            'obligations' => ['icon' => '🛡️', 'name' => __('Contracts & insurances'), 'text' => __('Policies, loans, leasing and deadlines'), 'period' => 'ytd', 'sections' => ['insurances', 'loans', 'leasing', 'contracts', 'deadlines']],
        ];
    }

    /**
     * Keeps known sections the member may use, each once, in the given order.
     *
     * @param  array<int, mixed>  $keys
     * @return list<string>
     */
    public static function clean(User $user, array $keys): array
    {
        $available = self::availableTo($user);

        return array_values(array_unique(array_filter($keys, fn ($key) => is_string($key) && isset($available[$key]))));
    }
}
