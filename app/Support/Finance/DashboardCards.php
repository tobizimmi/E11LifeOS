<?php

namespace App\Support\Finance;

use App\Models\FinanceDashboard;
use App\Models\User;
use App\Support\Addons;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The cards a finance dashboard can show and ready-made dashboards to start from.
 */
class DashboardCards
{
    public const SIZES = ['half', 'full'];

    /**
     * @return array<string, array{icon: string, label: string, text: string, size: string, addon: ?string, module: ?string}>
     */
    public static function all(): array
    {
        $card = fn (string $icon, string $label, string $text, string $size = 'half', ?string $addon = null, ?string $module = null) => ['icon' => $icon, 'label' => $label, 'text' => $text, 'size' => $size, 'addon' => $addon, 'module' => $module];

        return [
            'net_worth' => $card('📈', __('Wealth over time'), __('Total with chart and change'), 'full'),
            'composition' => $card('🧩', __('Composition'), __('What your wealth is made of')),
            'wealth_list' => $card('📋', __('All accounts and assets'), __('Every single item with its value')),
            'coach' => $card('🧑‍💼', __('Finance manager'), __('What stands out and what to do now'), 'full'),
            'month' => $card('🎯', __('This month'), __('What is left to spend until the end of the month'), 'half', Addons::FINANCE),
            'until_salary' => $card('🗓️', __('Free until the next salary'), __('Balance minus all debits that come before it'), 'half', Addons::FINANCE),
            'net_pay' => $card('🎚️', __('My net pay'), __('Goals from your salary and whether you reach them'), 'half', Addons::FINANCE),
            'cashflow' => $card('💶', __('Income and expenses'), __('Average and the last months'), 'half', Addons::FINANCE),
            'categories' => $card('🍰', __('Expenses by category'), __('This month compared to usual'), 'half', Addons::FINANCE),
            'payees' => $card('🏪', __('Largest payees'), __('Where the money went this month'), 'half', Addons::FINANCE),
            'upcoming' => $card('📅', __('Upcoming debits'), __('What will be booked in the next weeks'), 'half', Addons::FINANCE),
            'bookings' => $card('🧾', __('Latest bookings'), __('The newest entries of your accounts'), 'half', Addons::FINANCE),
            'budgets' => $card('⚖️', __('Budgets'), __('Spent and left this month'), 'half', Addons::FINANCE),
            'tax' => $card('🏛️', __('Tax'), __('Recognised bookings and missing documents'), 'half', Addons::FINANCE),
            'portfolio' => $card('📊', __('Portfolio'), __('Value, gain and largest positions'), 'half', Addons::PORTFOLIO),
            'positions' => $card('🗂️', __('All positions'), __('Every security with value and gain'), 'half', Addons::PORTFOLIO),
            'loans' => $card('💳', __('Loans & leasing'), __('Debt, instalments and progress'), 'half', null, 'financing'),
            'insurances' => $card('🛡️', __('Insurances'), __('Policies and premiums'), 'half', null, 'insurance'),
            'fixed_costs' => $card('📄', __('Fixed costs'), __('Contracts, insurances and instalments')),
            'deadlines' => $card('⏰', __('Next deadlines'), __('Cancellation dates and contract ends')),
            'goals' => $card('🏝️', __('Savings goals'), __('Progress of your goals')),
            'checks' => $card('🚦', __('Financial health'), __('Rules of thumb with a traffic light'), 'full'),
            'reports' => $card('📑', __('Latest reports'), __('Your last finance reports')),
        ];
    }

    /**
     * @return array<string, array{icon: string, label: string, text: string, size: string, addon: ?string, module: ?string}>
     */
    public static function availableTo(User $user): array
    {
        return array_filter(self::all(), fn (array $card) => ($card['addon'] === null || $user->canUseAddon($card['addon'])) && ($card['module'] === null || ModuleAccess::allows($user, $card['module'])));
    }

    /**
     * Known cards the member may see, each once, in the given order.
     *
     * @param  mixed  $cards  [{key, size}] or plain keys
     * @return list<array{key: string, size: string}>
     */
    public static function clean(User $user, mixed $cards): array
    {
        $available = self::availableTo($user);
        $clean = [];

        foreach (is_array($cards) ? $cards : [] as $card) {
            $key = is_array($card) ? ($card['key'] ?? null) : $card;

            if (! is_string($key) || ! isset($available[$key]) || isset($clean[$key])) {
                continue;
            }

            $size = is_array($card) ? ($card['size'] ?? null) : null;
            $clean[$key] = ['key' => $key, 'size' => in_array($size, self::SIZES, true) ? $size : $available[$key]['size']];
        }

        return array_values($clean);
    }

    /**
     * @return array<string, array{icon: string, name: string, text: string, cards: list<string>, scope: array<string, mixed>, addon: ?string}>
     */
    public static function templates(): array
    {
        return [
            'total' => ['icon' => '🧭', 'name' => __('Total wealth'), 'text' => __('Everything: accounts, portfolio, properties and debts'), 'addon' => null, 'scope' => [],
                'cards' => ['net_worth', 'coach', 'composition', 'month', 'cashflow', 'portfolio', 'loans', 'fixed_costs', 'deadlines', 'goals', 'checks']],
            'cash' => ['icon' => '💶', 'name' => __('Cash and bank'), 'text' => __('Only money at hand, without properties and securities'), 'addon' => Addons::FINANCE, 'scope' => ['groups' => ['accounts']],
                'cards' => ['net_worth', 'wealth_list', 'month', 'upcoming', 'bookings', 'categories']],
            'securities' => ['icon' => '📈', 'name' => __('Stocks and funds'), 'text' => __('Only your portfolios'), 'addon' => Addons::PORTFOLIO, 'scope' => ['groups' => ['portfolio']],
                'cards' => ['net_worth', 'portfolio', 'positions']],
            'spending' => ['icon' => '🛒', 'name' => __('Expenses in view'), 'text' => __('Spending, budgets and what stands out'), 'addon' => Addons::FINANCE, 'scope' => ['groups' => ['accounts']],
                'cards' => ['coach', 'month', 'categories', 'payees', 'budgets', 'cashflow', 'upcoming', 'bookings']],
            'obligations' => ['icon' => '🛡️', 'name' => __('Debts and contracts'), 'text' => __('Loans, leasing, insurances and deadlines'), 'addon' => null, 'scope' => ['groups' => ['loans', 'financings', 'other_liabilities']],
                'cards' => ['loans', 'insurances', 'fixed_costs', 'deadlines']],
        ];
    }

    /**
     * The member's dashboards; three are set up at the first visit.
     *
     * @return Collection<int, FinanceDashboard>
     */
    public static function dashboards(User $user): Collection
    {
        $dashboards = FinanceDashboard::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get();

        if ($dashboards->isNotEmpty()) {
            return $dashboards;
        }

        // Two devices opening the page at the same time must not set them up twice.
        Cache::lock('finance-dashboards:'.$user->id, 10)->block(5, function () use ($user): void {
            if (FinanceDashboard::where('user_id', $user->id)->exists()) {
                return;
            }

            foreach (['total', 'cash', 'securities'] as $key) {
                $addon = self::templates()[$key]['addon'];

                if ($addon === null || $user->canUseAddon($addon)) {
                    self::create($user, $key);
                }
            }
        });

        return FinanceDashboard::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * A new dashboard from a template, or an almost empty one.
     */
    public static function create(User $user, ?string $template = null): FinanceDashboard
    {
        $chosen = self::templates()[$template] ?? ['icon' => '📊', 'name' => __('New dashboard'), 'cards' => ['net_worth'], 'scope' => []];

        return FinanceDashboard::create([
            'user_id' => $user->id,
            'name' => $chosen['name'],
            'icon' => $chosen['icon'],
            'widgets' => self::clean($user, $chosen['cards']),
            'scope' => $chosen['scope'] === [] ? null : FinanceScope::fromArray($chosen['scope'])->toArray(),
            'range' => '1y',
            'position' => (int) FinanceDashboard::where('user_id', $user->id)->max('position') + 1,
        ]);
    }
}
