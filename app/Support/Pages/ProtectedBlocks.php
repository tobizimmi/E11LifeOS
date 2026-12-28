<?php

namespace App\Support\Pages;

use App\Models\HealthEntry;
use App\Models\HealthProfile;
use App\Models\Item;
use App\Models\User;
use App\Support\Addons;
use App\Support\ContractOverview;
use App\Support\Finance\Budgets;
use App\Support\Finance\FinancePeriod;
use App\Support\Finance\FinanceReport;
use App\Support\Finance\NetWorth;
use App\Support\Modules\ModuleAccess;
use App\Support\Portfolio\PortfolioLink;
use App\Support\PropertyDisplay;
use App\Support\Security\Vault;
use Illuminate\Support\Carbon;

/**
 * Money, portfolio and health inside a page: only in private pages, which nobody but their author can
 * open, and only while the protected areas are open. Public links and groups never get them.
 *
 * @phpstan-type Block array{title: string, icon: string, url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
 */
class ProtectedBlocks
{
    /** Kind => area of the vault. */
    public const KINDS = [
        'net_worth' => Vault::FINANCE,
        'month' => Vault::FINANCE,
        'budgets' => Vault::FINANCE,
        'portfolio' => Vault::FINANCE,
        'contracts' => Vault::FINANCE,
        'health' => Vault::HEALTH,
    ];

    private const ROWS = 8;

    /**
     * The blocks the member can use, with their names.
     *
     * @return array<string, array{icon: string, title: string}>
     */
    public static function choices(User $user): array
    {
        $all = [
            'net_worth' => ['icon' => '💎', 'title' => __('Net worth')],
            'month' => ['icon' => '💶', 'title' => __('Income and expenses this month')],
            'budgets' => ['icon' => '🎯', 'title' => __('Budgets this month')],
            'portfolio' => ['icon' => '📈', 'title' => __('Portfolio')],
            'contracts' => ['icon' => '📑', 'title' => __('Contracts and fixed costs')],
            'health' => ['icon' => '❤️', 'title' => __('Next health appointments')],
        ];

        return array_filter($all, fn (string $kind): bool => match ($kind) {
            'month', 'budgets' => $user->canUseAddon(Addons::FINANCE),
            'portfolio' => PortfolioLink::enabledFor($user),
            'health' => ModuleAccess::allows($user, 'health'),
            default => true,
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether the page is the member's own private one. A page with a public link counts as shown to others.
     */
    public static function fits(Item $page, User $user): bool
    {
        return $page->isPrivate() && $page->created_by === $user->id && $page->public_token === null;
    }

    /**
     * @return Block|null null when the member cannot use this block
     */
    public static function data(User $user, int $householdId, string $kind): ?array
    {
        $choice = self::choices($user)[$kind] ?? null;

        if ($choice === null || ! Vault::allows($user, self::KINDS[$kind])) {
            return null;
        }

        return $choice + match ($kind) {
            'net_worth' => self::netWorth($user),
            'month' => self::month($user, $householdId),
            'budgets' => self::budgets($user, $householdId),
            'portfolio' => self::portfolio($user),
            'contracts' => self::contracts($user, $householdId),
            default => self::health($user),
        };
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function netWorth(User $user): array
    {
        $worth = NetWorth::for($user);
        $rows = array_filter($worth['groups'], fn (array $group): bool => $group['rows'] !== []);

        return ['url' => route('net-worth.index'), 'value' => self::euro($worth['net']), 'rows' => array_values(array_map(fn (array $group): array => self::row($group['icon'].' '.$group['label'], self::euro($group['liability'] ? -$group['total'] : $group['total'])), $rows))];
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function month(User $user, int $householdId): array
    {
        [$from, $to] = [now()->startOfMonth(), now()->endOfMonth()];
        $report = FinanceReport::build(FinancePeriod::queryFor($user, $householdId, $from, $to)->get(), $from, $to);

        return ['url' => route('finance.index'), 'value' => null, 'rows' => [
            self::row(__('Income'), self::euro((float) $report['income'])),
            self::row(__('Expenses'), self::euro((float) $report['expenses'])),
            self::row(__('Left over'), self::euro((float) $report['balance'])),
        ]];
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function budgets(User $user, int $householdId): array
    {
        $rows = array_map(fn (array $budget): array => self::row($budget['icon'].' '.$budget['label'], __(':amount left', ['amount' => self::euro($budget['remaining'])]), __(':percent % used', ['percent' => (int) round($budget['percent'])])), array_slice(Budgets::status($user, $householdId), 0, self::ROWS));

        return ['url' => route('finance.index'), 'value' => null, 'rows' => $rows];
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function portfolio(User $user): array
    {
        $summary = PortfolioLink::summary($user);

        return ['url' => route('portfolio.index'), 'value' => $summary ? self::euro($summary['value']) : null, 'rows' => $summary === null ? [] : [
            ...($summary['day_change'] === null ? [] : [self::row(__('Today'), self::signed($summary['day_change']))]),
            self::row(__('Gain in total'), self::signed($summary['gain'])),
            ...array_map(fn (array $mover): array => self::row($mover['name'], ($mover['change'] >= 0 ? '+' : '').number_format($mover['change'], 2, ',', '.').' %'), $summary['movers']),
        ]];
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function contracts(User $user, int $householdId): array
    {
        $overview = ContractOverview::for($user, $householdId);

        return ['url' => route('contracts.index'), 'value' => __(':amount per month', ['amount' => self::euro($overview['monthly'])]), 'rows' => array_map(
            fn (array $contract): array => self::row($contract['item']->title, self::euro($contract['monthly']), $contract['cancel_by'] ? __('Cancel by :date', ['date' => Carbon::parse($contract['cancel_by'])->format('d.m.Y')]) : null),
            array_slice($overview['contracts'], 0, self::ROWS),
        )];
    }

    /**
     * @return array{url: string, value: ?string, rows: list<array{label: string, value: string, hint: ?string}>}
     */
    private static function health(User $user): array
    {
        $profiles = HealthProfile::where('user_id', $user->id)->get()->keyBy('id');
        $entries = HealthEntry::whereIn('health_profile_id', $profiles->keys())->where('active', true)->whereNotNull('next_due_on')->orderBy('next_due_on')->limit(self::ROWS)->get();

        return ['url' => route('health.index'), 'value' => null, 'rows' => $entries->map(fn (HealthEntry $entry): array => self::row(
            (string) $entry->title,
            $entry->next_due_on ? Carbon::parse($entry->next_due_on)->translatedFormat('j. M Y') : '',
            trim(($profiles->count() > 1 ? $profiles->get($entry->health_profile_id)?->name.' ' : '').($entry->isOverdue() ? '· '.__('Overdue') : ''), ' ·') ?: null,
        ))->values()->all()];
    }

    /**
     * @return array{label: string, value: string, hint: ?string}
     */
    private static function row(string $label, string $value, ?string $hint = null): array
    {
        return ['label' => $label, 'value' => $value, 'hint' => $hint];
    }

    private static function euro(float $amount): string
    {
        return PropertyDisplay::number($amount, true);
    }

    private static function signed(float $amount): string
    {
        return ($amount >= 0 ? '+' : '').self::euro($amount);
    }
}
