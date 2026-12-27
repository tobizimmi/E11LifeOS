<?php

namespace App\Support\Finance;

use App\Models\Transaction;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * "My net pay": what the salary should be enough for (shares for everyday life, fun, housing and later),
 * what it really was, and month by month whether the goals were reached.
 *
 * @phpstan-type Goal array{key: string, icon: string, label: string, share: float, target: float, atMost: bool, text: string, category: ?string}
 * @phpstan-type Cell array{amount: float, target: float, share: float, reached: bool, status: string}
 * @phpstan-type Month array{month: string, label: string, net: float, estimated: bool, unclear: float, cells: array<string, Cell>, reached: int}
 */
class SalaryPlan
{
    public const MONTHS = 12;

    /** Within this share beyond a goal it was close. */
    private const CLOSE = 0.1;

    /** The 4 % rule: 25 years' worth, so 300 months. */
    public const FREEDOM_FACTOR = 300;

    public const DEFAULTS = ['net' => null, 'needs' => 50.0, 'wants' => 30.0, 'savings' => 20.0, 'housing' => 35.0, 'fund_months' => 3.0];

    public const RULES = [
        'net' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
        'needs' => ['required', 'numeric', 'between:1,100'],
        'wants' => ['required', 'numeric', 'between:0,100'],
        'savings' => ['required', 'numeric', 'between:0,100'],
        'housing' => ['required', 'numeric', 'between:1,100'],
        'fund_months' => ['required', 'numeric', 'between:1,24'],
    ];

    public const MAX_EXTRA = 8;

    /**
     * Rules for the member's own goals ("holidays at most 10 %"): a spending category with a limit or a minimum.
     *
     * @return array<string, list<mixed>>
     */
    public static function extraRules(): array
    {
        return [
            'extra' => ['nullable', 'array', 'max:'.self::MAX_EXTRA],
            'extra.*.label' => ['required', 'string', 'max:40'],
            'extra.*.category' => ['required', 'string', Rule::in(array_keys(self::categories()))],
            'extra.*.kind' => ['required', 'in:max,min'],
            'extra.*.unit' => ['required', 'in:percent,euro'],
            'extra.*.value' => ['required', 'numeric', 'min:0', 'max:100000', function (string $attribute, mixed $value, Closure $fail, Validator $validator): void {
                if (data_get($validator->getData(), Str::beforeLast($attribute, '.').'.unit') === 'percent' && (float) $value > 100) {
                    $fail(__('At most 100 %.'));
                }
            }],
        ];
    }

    /**
     * Categories a goal can be about.
     *
     * @return array<string, string>
     */
    public static function categories(): array
    {
        return array_map(fn (array $category): string => $category['icon'].' '.$category['label'], array_filter(FinanceCategories::all(), fn (array $category): bool => ! in_array($category['group'], ['income', 'transfer'], true)));
    }

    /**
     * The member's own goals; one whose category was deleted is left out.
     *
     * @return list<array{label: string, category: string, kind: string, unit: string, value: float}>
     */
    public static function extras(User $user): array
    {
        return array_values(array_map(
            fn (array $row): array => ['label' => (string) $row['label'], 'category' => (string) $row['category'], 'kind' => (string) $row['kind'], 'unit' => (string) $row['unit'], 'value' => (float) $row['value']],
            array_filter((array) (($user->salary_plan ?? [])['extra'] ?? []), fn (mixed $row): bool => is_array($row) && FinanceCategories::exists((string) ($row['category'] ?? ''))),
        ));
    }

    /**
     * Ready-made shares to start from.
     *
     * @return array<string, array{label: string, text: string, values: array<string, float>}>
     */
    public static function templates(): array
    {
        return [
            'classic' => ['label' => '50 / 30 / 20', 'text' => __('The best-known rule: half for everyday life, 30 % for wishes, 20 % for later.'), 'values' => ['needs' => 50.0, 'wants' => 30.0, 'savings' => 20.0, 'housing' => 35.0, 'fund_months' => 3.0]],
            'strict' => ['label' => '50 / 5 / 20', 'text' => __('Strict: only 5 % for fun. The remaining 25 % are a buffer, first for the emergency fund.'), 'values' => ['needs' => 50.0, 'wants' => 5.0, 'savings' => 20.0, 'housing' => 35.0, 'fund_months' => 3.0]],
        ];
    }

    /**
     * @return array{net: ?float, needs: float, wants: float, savings: float, housing: float, fund_months: float}
     */
    public static function settings(User $user): array
    {
        $saved = array_intersect_key($user->salary_plan ?? [], self::DEFAULTS);

        return array_map(fn (mixed $value): ?float => $value === null ? null : (float) $value, $saved + self::DEFAULTS);
    }

    /**
     * Why these shares do not work together, or null.
     *
     * @param  array<string, mixed>  $values
     */
    public static function conflict(array $values): ?string
    {
        return (float) $values['needs'] + (float) $values['wants'] + (float) $values['savings'] > 100
            ? __('Everyday life, fun and later may be 100 % together at most.') : null;
    }

    /**
     * @return array{
     *     net: ?float, own: bool, typical: ?float, next: ?array{date: string, amount: float}, settings: array<string, ?float>, buffer: float,
     *     goals: list<Goal>, current: ?Month, months: list<Month>, reached: array<string, int>,
     *     expenses: float, fund: array{target: float, saved: float, missing: float, reached: bool, months: ?int}, freedom: array{net: float, expenses: float}, unclear: bool
     * }
     */
    public static function for(User $user, int $householdId): array
    {
        $settings = self::settings($user);
        $extras = self::extras($user);
        $from = today()->startOfMonth()->subMonths(self::MONTHS);
        $byMonth = FinancePeriod::queryFor($user, $householdId, $from, today()->endOfDay())->get(['id', 'booked_on', 'amount', 'category'])->toBase()
            ->reject(fn (Transaction $booking): bool => $booking->category === FinanceCategories::TRANSFER)
            ->groupBy(fn (Transaction $booking): string => $booking->booked_on->format('Y-m'));
        $salaries = self::salaries($byMonth);
        $typical = self::typical($salaries->except(today()->format('Y-m')));
        $net = $settings['net'] ?? $typical;
        $until = UntilSalary::for($user, $householdId);
        $goals = self::goals($settings, $extras, (float) $net);
        $current = null;
        $months = [];

        foreach ($net ? $byMonth->sortKeysDesc() : [] as $month => $bookings) {
            $paid = $salaries[$month];
            $estimated = $settings['net'] === null && $paid < $net * 0.4;
            $row = self::month((string) $month, $bookings, self::goals($settings, $extras, $settings['net'] ?? ($estimated ? $net : $paid)), $settings['net'] ?? ($estimated ? $net : $paid), $estimated);

            if ($month === today()->format('Y-m')) {
                $current = $row;
            } else {
                $months[] = $row;
            }
        }

        $expenses = $months === [] ? 0.0 : round(array_sum(array_map(fn (array $row): float => $row['cells']['needs']['amount'] + $row['cells']['wants']['amount'], $months)) / count($months), 2);

        return [
            'net' => $net,
            'own' => $settings['net'] !== null,
            'typical' => $typical,
            'next' => $until ? ['date' => $until['date'], 'amount' => $until['salary']] : null,
            'settings' => $settings,
            'buffer' => max(0, 100 - $settings['needs'] - $settings['wants'] - $settings['savings']),
            'goals' => $goals,
            'current' => $current,
            'months' => $months,
            'reached' => collect($goals)->mapWithKeys(fn (array $goal): array => [$goal['key'] => count(array_filter($months, fn (array $row): bool => $row['cells'][$goal['key']]['reached']))])->all(),
            'expenses' => $expenses,
            'fund' => self::fund($user, $settings, $expenses, (float) $net),
            'freedom' => ['net' => round((float) $net * self::FREEDOM_FACTOR, 2), 'expenses' => round($expenses * self::FREEDOM_FACTOR, 2)],
            'unclear' => collect($months)->take(3)->contains(fn (array $row): bool => $row['unclear'] > $row['net'] * 0.05),
        ];
    }

    /**
     * Salary per month. One that came a few days early (the weekend before the first) belongs to the
     * month after, if that one would have none.
     *
     * @param  Collection<array-key, Collection<int, Transaction>>  $byMonth
     * @return Collection<array-key, float>
     */
    private static function salaries(Collection $byMonth): Collection
    {
        $paid = $byMonth->sortKeys()->map(fn (Collection $bookings): Collection => $bookings->where('category', 'salary')->where('amount', '>', 0)->sortBy('booked_on')->values());

        foreach ($paid->keys() as $month) {
            $next = Carbon::createFromFormat('!Y-m', (string) $month)->addMonth()->format('Y-m');
            $last = $paid[$month]->last();

            if ($last && $paid[$month]->count() > 1 && $last->booked_on->day >= 25 && isset($paid[$next]) && $paid[$next]->isEmpty()) {
                $paid[$month] = $paid[$month]->slice(0, -1);
                $paid[$next] = collect([$last]);
            }
        }

        return $paid->map(fn (Collection $bookings): float => round((float) $bookings->sum('amount'), 2));
    }

    /**
     * The median of the last months with a salary, so that a bonus does not raise every goal.
     *
     * @param  Collection<array-key, float>  $salaries
     */
    private static function typical(Collection $salaries): ?float
    {
        $paid = $salaries->filter(fn (float $amount): bool => $amount > 0)->sortKeysDesc()->take(6);

        return $paid->isEmpty() ? null : round((float) $paid->median(), 2);
    }

    /**
     * @param  array<string, ?float>  $settings
     * @param  list<array{label: string, category: string, kind: string, unit: string, value: float}>  $extras
     * @return list<Goal>
     */
    private static function goals(array $settings, array $extras, float $net): array
    {
        $goal = fn (string $key, string $icon, string $label, bool $atMost, string $text): array => [
            'key' => $key, 'icon' => $icon, 'label' => $label, 'share' => (float) $settings[$key], 'target' => round($net * $settings[$key] / 100, 2), 'atMost' => $atMost, 'text' => $text, 'category' => null,
        ];
        $own = array_map(fn (array $row, int $index): array => [
            'key' => 'extra_'.$index,
            'icon' => FinanceCategories::icon($row['category']),
            'label' => $row['label'],
            'share' => $row['unit'] === 'percent' ? $row['value'] : ($net > 0 ? round($row['value'] / $net * 100, 1) : 0.0),
            'target' => $row['unit'] === 'percent' ? round($net * $row['value'] / 100, 2) : $row['value'],
            'atMost' => $row['kind'] === 'max',
            'text' => __('Own goal: :category', ['category' => FinanceCategories::label($row['category'])]),
            'category' => $row['category'],
        ], $extras, array_keys($extras));

        return [
            $goal('needs', '🧺', __('Everyday life'), true, __('Housing, food, energy, insurance, mobility')),
            $goal('housing', '🏠', __('Housing'), true, __('Rent or housing costs, part of everyday life')),
            $goal('wants', '🎉', __('Fun and wishes'), true, __('Restaurants, leisure, shopping, travel, subscriptions')),
            $goal('savings', '🌱', __('For later'), false, __('Put aside or simply left over')),
            ...$own,
        ];
    }

    /**
     * @param  Collection<int, Transaction>  $bookings
     * @param  list<Goal>  $goals
     * @return Month
     */
    private static function month(string $month, Collection $bookings, array $goals, float $net, bool $estimated): array
    {
        $spent = $bookings->where('amount', '<', 0);
        $sum = fn (Collection $some): float => round((float) -$some->sum('amount'), 2);
        $groups = $spent->groupBy(fn (Transaction $booking): string => match (FinanceCategories::group((string) $booking->category)) {
            'needs' => 'needs', 'savings' => 'savings', default => 'wants',
        });
        $needs = $sum($groups->get('needs', collect()));
        $wants = $sum($groups->get('wants', collect()));
        $amounts = [
            'needs' => $needs,
            'housing' => $sum($spent->where('category', 'housing')),
            'wants' => $wants,
            'savings' => round((float) $bookings->where('amount', '>', 0)->sum('amount') - $needs - $wants, 2),
        ];
        $cells = [];

        foreach ($goals as $goal) {
            $amount = $goal['category'] !== null ? $sum($spent->where('category', $goal['category'])) : $amounts[$goal['key']];
            $reached = $goal['atMost'] ? $amount <= $goal['target'] : $amount >= $goal['target'];
            $close = $goal['atMost'] ? $amount <= $goal['target'] * (1 + self::CLOSE) : $amount >= $goal['target'] * (1 - self::CLOSE);
            $cells[$goal['key']] = ['amount' => $amount, 'target' => $goal['target'], 'share' => $net > 0 ? round($amount / $net * 100, 1) : 0.0, 'reached' => $reached, 'status' => $reached ? 'good' : ($close ? 'fair' : 'bad')];
        }

        return [
            'month' => $month,
            'label' => Carbon::createFromFormat('!Y-m', $month)->translatedFormat('M Y'),
            'net' => $net,
            'estimated' => $estimated,
            'unclear' => $sum($spent->filter(fn (Transaction $booking): bool => in_array((string) $booking->category, ['', FinanceCategories::OTHER], true))),
            'cells' => $cells,
            'reached' => count(array_filter($cells, fn (array $cell): bool => $cell['reached'])),
        ];
    }

    /**
     * @param  array<string, ?float>  $settings
     * @return array{target: float, saved: float, missing: float, reached: bool, months: ?int}
     */
    private static function fund(User $user, array $settings, float $expenses, float $net): array
    {
        $target = round($expenses * $settings['fund_months'], 2);
        $saved = round((float) CashflowStatement::for($user)['liquid'], 2);
        $missing = round(max(0, $target - $saved), 2);
        $perMonth = $net * $settings['savings'] / 100;

        return ['target' => $target, 'saved' => $saved, 'missing' => $missing, 'reached' => $target > 0 && $missing <= 0.0, 'months' => $missing > 0 && $perMonth > 0 ? (int) ceil($missing / $perMonth) : null];
    }
}
