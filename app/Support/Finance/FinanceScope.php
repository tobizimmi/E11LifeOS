<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\NetWorthItem;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Addons;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a finance dashboard or report looks at: kinds of assets and debts, single accounts, portfolios and
 * assets, and the spending categories left out. An empty list always means "everything", so things added
 * later are included on their own.
 */
class FinanceScope
{
    /** Groups of NetWorth::for() that can be chosen. */
    public const GROUPS = ['accounts', 'portfolio', 'real_estate', 'other_assets', 'loans', 'financings', 'other_liabilities'];

    /** Stored when no kind of wealth is chosen at all. */
    public const NOTHING = 'nothing';

    public const DEBTS = ['loans', 'financings', 'other_liabilities'];

    /**
     * @param  list<string>  $groups
     * @param  list<int>  $accountIds
     * @param  list<int>  $portfolioIds
     * @param  list<int>  $itemIds  assets and debts entered by hand
     * @param  list<string>  $excludedCategories
     */
    public function __construct(
        public readonly array $groups = [],
        public readonly array $accountIds = [],
        public readonly array $portfolioIds = [],
        public readonly array $itemIds = [],
        public readonly array $excludedCategories = [],
    ) {}

    /**
     * @param  ?array<string, mixed>  $data
     */
    public static function fromArray(?array $data): self
    {
        $ids = fn (string $key): array => array_values(array_unique(array_filter(array_map('intval', (array) ($data[$key] ?? [])))));

        return new self(
            array_values(array_intersect([...self::GROUPS, self::NOTHING], array_filter((array) ($data['groups'] ?? []), 'is_string'))),
            $ids('account_ids'),
            $ids('portfolio_ids'),
            $ids('item_ids'),
            array_values(array_unique(array_filter((array) ($data['excluded_categories'] ?? []), 'is_string'))),
        );
    }

    /**
     * Only what belongs to the member (forged or deleted ids are dropped).
     */
    public function ownedBy(User $user): self
    {
        $own = fn (string $model, array $ids): array => $ids === [] ? [] : $model::where('user_id', $user->id)->whereIn('id', $ids)->pluck('id')->all();

        return new self($this->groups, $own(BankAccount::class, $this->accountIds), $own(Portfolio::class, $this->portfolioIds), $own(NetWorthItem::class, $this->itemIds), $this->excludedCategories);
    }

    /**
     * @return array{groups: list<string>, account_ids: list<int>, portfolio_ids: list<int>, item_ids: list<int>, excluded_categories: list<string>}
     */
    public function toArray(): array
    {
        return ['groups' => $this->groups, 'account_ids' => $this->accountIds, 'portfolio_ids' => $this->portfolioIds, 'item_ids' => $this->itemIds, 'excluded_categories' => $this->excludedCategories];
    }

    public function has(string $group): bool
    {
        return $this->groups === [] || in_array($group, $this->groups, true);
    }

    public function coversAllWealth(): bool
    {
        return ($this->groups === [] || count($this->groups) === count(self::GROUPS)) && $this->accountIds === [] && $this->portfolioIds === [] && $this->itemIds === [];
    }

    /**
     * Whether some bookings are left out (single accounts or categories).
     */
    public function limitsBookings(): bool
    {
        return $this->accountIds !== [] || $this->excludedCategories !== [];
    }

    /**
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function bookings(Builder $query): Builder
    {
        return $query
            ->when($this->accountIds !== [], fn (Builder $query) => $query->whereIn('bank_account_id', $this->accountIds))
            ->when($this->excludedCategories !== [], fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('category')->orWhereNotIn('category', $this->excludedCategories)));
    }

    /**
     * Portfolios in this scope (none without the module or when securities are left out).
     *
     * @return list<int>
     */
    public function portfolios(User $user): array
    {
        if (! $this->has('portfolio') || ! $user->canUseAddon(Addons::PORTFOLIO)) {
            return [];
        }

        return Portfolio::where('user_id', $user->id)->when($this->portfolioIds !== [], fn (Builder $query) => $query->whereIn('id', $this->portfolioIds))->pluck('id')->all();
    }

    /**
     * Net worth of the chosen parts only.
     *
     * @param  array{groups: list<array<string, mixed>>}  $netWorth  see NetWorth::for()
     * @return array{assets: float, liabilities: float, net: float, groups: list<array<string, mixed>>}
     */
    public function netWorth(array $netWorth): array
    {
        $ids = ['accounts' => $this->accountIds, 'portfolio' => $this->portfolioIds, 'other_assets' => $this->itemIds, 'other_liabilities' => $this->itemIds];
        $groups = [];

        foreach ($netWorth['groups'] as $group) {
            if (! $this->has($group['key'])) {
                continue;
            }

            if (($ids[$group['key']] ?? []) !== []) {
                $group['rows'] = array_values(array_filter($group['rows'], fn (array $row) => in_array($row['id'] ?? 0, $ids[$group['key']], true)));
                $group['total'] = round(array_sum(array_map(fn (array $row) => (float) ($row['value'] ?? 0), $group['rows'])), 2);
            }

            $groups[] = $group;
        }

        $sum = fn (bool $liability): float => round((float) collect($groups)->where('liability', $liability)->sum('total'), 2);

        return ['assets' => $sum(false), 'liabilities' => $sum(true), 'net' => round($sum(false) - $sum(true), 2), 'groups' => $groups];
    }

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public static function groupLabels(): array
    {
        return [
            'accounts' => ['label' => __('Bank accounts'), 'icon' => '🏦'],
            'portfolio' => ['label' => __('Portfolio'), 'icon' => '📈'],
            'real_estate' => ['label' => __('Real estate'), 'icon' => '🏠'],
            'other_assets' => ['label' => __('Other assets'), 'icon' => '💎'],
            'loans' => ['label' => __('Property loans'), 'icon' => '🏠'],
            'financings' => ['label' => __('Loans'), 'icon' => '💳'],
            'other_liabilities' => ['label' => __('Other debts'), 'icon' => '📉'],
        ];
    }
}
