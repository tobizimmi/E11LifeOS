<?php

namespace App\Support\Finance;

use App\Models\BankAccount;
use App\Models\NetWorthItem;
use App\Models\Portfolio;
use App\Models\User;
use App\Support\Addons;

/**
 * Translates a FinanceScope into tick boxes ("ticked = counts") and back, for dashboards and reports.
 */
class ScopeChoices
{
    /**
     * Everything that can be ticked.
     *
     * @return array{groups: array<string, array{label: string, icon: string}>, accounts: array<int, string>, portfolios: array<int, string>, items: array<int, string>, categories: array<string, array{label: string, icon: string, group: string}>}
     */
    public static function for(User $user, int $householdId): array
    {
        $finance = $user->canUseAddon(Addons::FINANCE);
        $groups = FinanceScope::groupLabels();

        foreach (['accounts' => Addons::FINANCE, 'portfolio' => Addons::PORTFOLIO, 'real_estate' => Addons::REAL_ESTATE, 'loans' => Addons::REAL_ESTATE] as $group => $addon) {
            if (! $user->canUseAddon($addon)) {
                unset($groups[$group]);
            }
        }

        return [
            'groups' => $groups,
            'accounts' => $finance ? BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->orderBy('name')->pluck('name', 'id')->all() : [],
            'portfolios' => $user->canUseAddon(Addons::PORTFOLIO) ? Portfolio::where('user_id', $user->id)->orderBy('name')->pluck('name', 'id')->all() : [],
            'items' => NetWorthItem::where('user_id', $user->id)->orderBy('position')->orderBy('id')->pluck('name', 'id')->all(),
            'categories' => $finance ? array_filter(FinanceCategories::all(), fn (array $category) => $category['group'] !== 'transfer') : [],
        ];
    }

    /**
     * @return array{groups: list<string>, account_ids: list<string>, portfolio_ids: list<string>, item_ids: list<string>, categories: list<string>}
     */
    public static function ticked(User $user, FinanceScope $scope): array
    {
        $choices = self::for($user, (int) $user->currentHousehold()?->id);
        $ids = fn (array $all, array $chosen): array => array_map('strval', $chosen === [] ? array_keys($all) : array_values(array_intersect(array_keys($all), $chosen)));

        return [
            'groups' => array_values(array_filter(array_keys($choices['groups']), fn (string $group) => $scope->has($group))),
            'account_ids' => $ids($choices['accounts'], $scope->accountIds),
            'portfolio_ids' => $ids($choices['portfolios'], $scope->portfolioIds),
            'item_ids' => $ids($choices['items'], $scope->itemIds),
            'categories' => array_values(array_diff(array_map('strval', array_keys($choices['categories'])), $scope->excludedCategories)),
        ];
    }

    /**
     * All ticked is stored as "no limit". Unticking every single entry of a kind takes the whole kind out.
     *
     * @param  array<string, mixed>  $ticked
     */
    public static function fromTicked(User $user, array $ticked): FinanceScope
    {
        $choices = self::for($user, (int) $user->currentHousehold()?->id);
        $list = fn (string $key): array => array_map('strval', array_filter((array) ($ticked[$key] ?? []), 'is_scalar'));
        $groups = array_values(array_intersect(array_keys($choices['groups']), $list('groups')));
        $limits = [];

        foreach (['accounts' => ['account_ids', ['accounts']], 'portfolios' => ['portfolio_ids', ['portfolio']], 'items' => ['item_ids', ['other_assets', 'other_liabilities']]] as $kind => [$key, $kindGroups]) {
            $all = array_map('strval', array_keys($choices[$kind]));
            $chosen = array_values(array_intersect($all, $list($key)));

            if ($all !== [] && $chosen === []) {
                $groups = array_values(array_diff($groups, $kindGroups));
            }

            $limits[$key] = count($chosen) === count($all) ? [] : $chosen;
        }

        // Nothing ticked would mean "everything": keep an impossible-to-miss, empty selection instead.
        return FinanceScope::fromArray($limits + [
            'groups' => count($groups) === count($choices['groups']) ? [] : ($groups === [] ? [FinanceScope::NOTHING] : $groups),
            'excluded_categories' => array_values(array_diff(array_map('strval', array_keys($choices['categories'])), $list('categories'))),
        ]);
    }
}
