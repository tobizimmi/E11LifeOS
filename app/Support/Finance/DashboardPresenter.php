<?php

namespace App\Support\Finance;

use App\Models\FinancialReportRun;
use App\Models\Financing;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Turns the data of the finance cards into plain values for the app (no models, dates as text).
 */
class DashboardPresenter
{
    /**
     * @param  array<string, array<string, mixed>>  $cards  see DashboardData::for()
     * @return array<string, array<string, mixed>>
     */
    public static function cards(array $cards): array
    {
        $data = [];

        foreach ($cards as $key => $card) {
            $data[$key] = self::card($key, $card);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private static function card(string $key, array $card): array
    {
        return match ($key) {
            'net_worth' => ['assets' => $card['assets'], 'liabilities' => $card['liabilities'], 'net' => $card['net'], 'change_month' => $card['change_month'], 'change_year' => $card['change_year'], 'points' => $card['points'], 'ranges' => $card['ranges']],
            'composition' => ['slices' => $card['slices'], 'liabilities' => $card['liabilities']],
            'wealth_list' => ['groups' => array_values(array_map(fn (array $group): array => [
                'icon' => $group['icon'], 'label' => $group['label'], 'liability' => $group['liability'], 'total' => $group['total'],
                'rows' => array_map(fn (array $row): array => ['label' => $row['label'], 'value' => $row['value']], $group['rows']),
            ], array_filter($card['groups'], fn (array $group): bool => $group['rows'] !== [])))],
            'bookings' => ['bookings' => $card['bookings']->map(fn (Transaction $booking): array => self::booking($booking))->values()->all()],
            'budgets' => ['budgets' => array_map(fn (array $row): array => ['label' => $row['label'], 'icon' => $row['icon'], 'spent' => $row['spent'], 'available' => $row['available'], 'percent' => $row['percent']], $card['budgets'])],
            'tax' => ['suggestions' => array_map(fn (array $row): array => self::booking($row['transaction']) + ['suggested' => $row['category'], 'suggested_label' => TaxCategories::all()[$row['category']]['label'] ?? $row['category'], 'learned' => $row['learned']], $card['suggestions'])] + $card,
            'upcoming' => ['payments' => array_map(fn (array $row): array => ['date' => self::day($row['date']), 'name' => $row['name'], 'amount' => $row['amount']], $card['payments'])],
            'loans' => ['financing' => self::financing($card['financing'])],
            'insurances' => ['insurance' => [
                'monthly' => $card['insurance']['monthly'],
                'gaps' => array_column($card['insurance']['gaps'], 'label'),
                'rows' => array_map(fn (array $row): array => ['id' => $row['item_id'], 'icon' => $row['icon'], 'title' => $row['title'], 'monthly' => $row['monthly']], $card['insurance']['rows']),
            ]],
            'deadlines' => ['dates' => array_map(fn (array $row): array => ['date' => self::day($row['date']), 'icon' => $row['icon'], 'title' => $row['title'], 'url' => $row['url']], $card['dates'])],
            'goals' => ['goals' => $card['goals']->map(fn (SavingsGoal $goal): array => self::goal($goal))->values()->all()],
            'reports' => ['runs' => $card['runs']->map(fn (FinancialReportRun $run): array => ['id' => $run->id, 'title' => $run->title, 'date' => self::day($run->created_at)])->values()->all()],
            default => $card,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function goal(SavingsGoal $goal): array
    {
        return [
            'id' => $goal->id, 'name' => $goal->name, 'icon' => $goal->icon, 'target_amount' => $goal->target_amount, 'saved' => $goal->savedSoFar(), 'progress' => $goal->progress(),
            'target_date' => self::day($goal->target_date), 'monthly_needed' => $goal->monthlyNeeded(), 'bank_account_id' => $goal->bank_account_id, 'account' => data_get($goal->bankAccount, 'name'),
        ];
    }

    /**
     * What can be ticked, as lists in a fixed order.
     *
     * @return array<string, list<array{key: string, label: string, icon: ?string, group?: string}>>
     */
    public static function choices(User $user, int $householdId): array
    {
        $choices = ScopeChoices::for($user, $householdId);
        $named = fn (array $rows): array => array_map(fn (int|string $id, string $name): array => ['key' => (string) $id, 'label' => $name, 'icon' => null], array_keys($rows), $rows);

        return [
            'groups' => array_map(fn (string $key, array $group): array => ['key' => $key, 'label' => $group['label'], 'icon' => $group['icon']], array_keys($choices['groups']), $choices['groups']),
            'account_ids' => $named($choices['accounts']),
            'portfolio_ids' => $named($choices['portfolios']),
            'item_ids' => $named($choices['items']),
            'categories' => array_map(fn (int|string $key, array $category): array => ['key' => (string) $key, 'label' => $category['label'], 'icon' => $category['icon'], 'group' => $category['group']], array_keys($choices['categories']), $choices['categories']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function booking(Transaction $booking): array
    {
        return [
            'id' => $booking->id, 'booked_on' => self::day($booking->booked_on), 'name' => $booking->counterparty ?: ($booking->purpose ?: '–'), 'amount' => (float) $booking->amount,
            'category_label' => $booking->category !== null ? FinanceCategories::label($booking->category) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $overview  see FinancingOverview::for()
     * @return array<string, mixed>
     */
    private static function financing(array $overview): array
    {
        return [
            'debt' => $overview['debt'],
            'monthly' => round($overview['monthly'] + $overview['leasing_monthly'], 2),
            'debt_free_on' => self::day($overview['debt_free_on']),
            'contracts' => $overview['loans']->concat($overview['leasing'])->map(fn (Financing $financing): array => [
                'id' => $financing->id, 'icon' => $financing->icon(), 'name' => $financing->name, 'leasing' => $financing->isLeasing(), 'progress' => $financing->progress(),
                'amount' => $financing->isLeasing() ? $financing->monthly_rate : $financing->remainingDebt(),
            ])->values()->all(),
            'property' => array_map(fn (array $row): array => ['label' => $row['label'], 'debt' => $row['debt']], $overview['property']),
        ];
    }

    private static function day(mixed $date): ?string
    {
        return $date === null ? null : Carbon::parse($date)->toDateString();
    }
}
