<?php

namespace App\Support\Finance;

use App\Models\FinanceRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Closing a month: the bookings nobody could sort are assigned one after the other, each answer
 * counts for the payee from then on, and at the end stands what the month brought.
 *
 * @phpstan-type Undo array{bookings: list<array{id: int, category: ?string, locked: bool}>, rule: ?array{pattern: string, before: ?string}}
 */
class MonthClosing
{
    /** Until this day of the month the last one is offered for closing. */
    private const OFFER_UNTIL = 15;

    private const HISTORY_MONTHS = 12;

    private const SUGGESTIONS = 3;

    /** Frequent, but always from the same few payees: no guess for an unknown one. */
    private const REGULAR = ['salary', 'housing', 'energy', 'telecom', 'insurance', 'subscriptions'];

    /** @var Collection<int, Transaction>|null */
    private ?Collection $history = null;

    public function __construct(private User $user, private int $householdId) {}

    /**
     * The month as its first day; anything unusable means the last full month.
     */
    public static function month(string $value = ''): Carbon
    {
        $month = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $value) === 1 ? Carbon::createFromFormat('!Y-m', $value) : null;

        return $month && $month->lte(today()) ? $month : today()->subMonthNoOverflow()->startOfMonth();
    }

    /**
     * Bookings of the month without a real category.
     *
     * @return Collection<int, Transaction>
     */
    public function unclear(Carbon $month): Collection
    {
        return $this->bookings()->with('account')
            ->whereBetween('booked_on', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->where($this->withoutCategory(...))->where('category_locked', false)
            ->orderBy('booked_on')->orderBy('id')->get();
    }

    /**
     * Likely categories, the best first: what this payee had before, then what the member uses most.
     *
     * @return list<string>
     */
    public function suggestions(Transaction $transaction): array
    {
        $key = FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose);
        $income = $transaction->amount > 0;
        $rank = fn (Collection $bookings): array => $bookings->countBy('category')->sortDesc()->keys()->all();
        $known = $this->history()->filter(fn (Transaction $booking): bool => ($booking->amount > 0) === $income);
        $same = $known->filter(fn (Transaction $booking): bool => FinanceReport::payeeKey($booking->counterparty, $booking->purpose) === $key);

        return array_slice(array_values(array_unique(array_filter(
            [...$rank($same), ...array_diff($rank($known), self::REGULAR), ...($income ? ['refunds', FinanceCategories::OTHER_INCOME] : ['shopping', 'groceries', 'leisure'])],
            FinanceCategories::exists(...),
        ))), 0, self::SUGGESTIONS);
    }

    /**
     * Assigns the category; with $remember also to every other unsorted booking of the payee, now
     * and in future imports.
     *
     * @return Undo
     */
    public function assign(Transaction $transaction, string $category, bool $remember): array
    {
        $key = FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose);
        $bookings = collect([$transaction]);
        $rule = null;

        // Keeping "other" is an answer for this one booking, not something to learn.
        if ($remember && $key !== '—' && ! in_array($category, [FinanceCategories::OTHER, FinanceCategories::OTHER_INCOME], true)) {
            $bookings = $bookings->merge($this->bookings()->where($this->withoutCategory(...))->where('category_locked', false)->whereKeyNot($transaction->id)->get()
                ->filter(fn (Transaction $booking): bool => ($booking->amount > 0) === ($transaction->amount > 0) && FinanceReport::payeeKey($booking->counterparty, $booking->purpose) === $key));
            $pattern = $this->pattern($transaction, $key);

            if ($pattern !== null) {
                $before = FinanceRule::where('user_id', $this->user->id)->where('pattern', $pattern)->value('category');
                FinanceRule::updateOrCreate(['user_id' => $this->user->id, 'pattern' => $pattern], ['category' => $category]);
                $rule = ['pattern' => $pattern, 'before' => $before];
            }
        }

        $undo = array_values($bookings->map(fn (Transaction $booking): array => ['id' => $booking->id, 'category' => $booking->category, 'locked' => (bool) $booking->category_locked])->all());
        Transaction::whereKey($bookings->pluck('id'))->update(['category' => $category, 'category_locked' => true]);
        $this->history = null;

        return ['bookings' => $undo, 'rule' => $rule];
    }

    /**
     * @param  Undo  $undo
     */
    public function undo(array $undo): void
    {
        foreach ($undo['bookings'] as $row) {
            $this->bookings()->whereKey($row['id'])->update(['category' => $row['category'], 'category_locked' => $row['locked']]);
        }

        if ($undo['rule'] !== null) {
            $rule = FinanceRule::where('user_id', $this->user->id)->where('pattern', $undo['rule']['pattern']);
            $undo['rule']['before'] === null ? $rule->delete() : $rule->update(['category' => $undo['rule']['before']]);
        }

        $this->history = null;
    }

    /**
     * What the month brought, against the average of the three months before.
     *
     * @return array{income: float, expenses: float, saved: float, usual: float, changes: list<array{key: string, label: string, icon: string, amount: float, usual: float}>}
     */
    public function summary(Carbon $month): array
    {
        $from = $month->copy()->subMonths(3);
        $bookings = $this->bookings()->where('category', '!=', FinanceCategories::TRANSFER)
            ->whereBetween('booked_on', [$from->toDateString(), $month->copy()->endOfMonth()->toDateString()])->get(['booked_on', 'amount', 'category']);
        [$current, $earlier] = $bookings->partition(fn (Transaction $booking): bool => $booking->booked_on->gte($month));
        $months = max(1, $earlier->map(fn (Transaction $booking): string => $booking->booked_on->format('Y-m'))->unique()->count());
        // Money put aside is not spent.
        $spending = fn (Collection $group): Collection => $group->filter(fn (Transaction $booking): bool => $booking->amount < 0 && FinanceCategories::group((string) $booking->category) !== 'savings');
        $sum = fn (Collection $group): float => round((float) -$group->sum('amount'), 2);
        $income = round((float) $current->where('amount', '>', 0)->sum('amount'), 2);
        $expenses = $sum($spending($current));
        $usual = $spending($earlier)->groupBy('category')->map(fn (Collection $group): float => round($sum($group) / $months, 2));

        return [
            'income' => $income,
            'expenses' => $expenses,
            'saved' => round($income - $expenses, 2),
            'usual' => round((float) $usual->sum(), 2),
            'changes' => $earlier->isEmpty() ? [] : array_values($spending($current)->groupBy('category')->map(fn (Collection $group, string $key): array => [
                'key' => $key, 'label' => FinanceCategories::label($key), 'icon' => FinanceCategories::icon($key), 'amount' => $sum($group), 'usual' => (float) ($usual[$key] ?? 0),
            ])->filter(fn (array $row): bool => abs($row['amount'] - $row['usual']) >= 20)->sortByDesc(fn (array $row): float => abs($row['amount'] - $row['usual']))->take(3)->all()),
        ];
    }

    public function close(Carbon $month): void
    {
        $this->user->forceFill(['nav_preferences' => ['finance_closed' => max($month->format('Y-m'), $this->closed())] + ($this->user->nav_preferences ?? [])])->save();
    }

    public function isClosed(Carbon $month): bool
    {
        return $this->closed() >= $month->format('Y-m');
    }

    /**
     * The last month in the first half of the running one, while it is not closed and has bookings.
     */
    public function due(): ?Carbon
    {
        $month = self::month();

        return today()->day <= self::OFFER_UNTIL && ! $this->isClosed($month)
            && $this->bookings()->whereBetween('booked_on', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->exists() ? $month : null;
    }

    private function closed(): string
    {
        return (string) (($this->user->nav_preferences ?? [])['finance_closed'] ?? '');
    }

    /**
     * Text the rule looks for in later bookings: it has to occur in this one as it stands.
     */
    private function pattern(Transaction $transaction, string $key): ?string
    {
        $text = mb_strtolower($transaction->counterparty.' '.$transaction->purpose);

        foreach ([$key, explode(' ', $key)[0]] as $pattern) {
            if (mb_strlen($pattern) >= 4 && str_contains($text, $pattern)) {
                return mb_substr($pattern, 0, 100);
            }
        }

        return null;
    }

    /**
     * Sorted bookings of the last year.
     *
     * @return Collection<int, Transaction>
     */
    private function history(): Collection
    {
        return $this->history ??= $this->bookings()->where('booked_on', '>=', today()->subMonths(self::HISTORY_MONTHS)->toDateString())
            ->whereNotNull('category')->whereNotIn('category', [FinanceCategories::OTHER, FinanceCategories::OTHER_INCOME, FinanceCategories::TRANSFER])
            ->get(['id', 'counterparty', 'purpose', 'amount', 'category']);
    }

    /**
     * @param  Builder<Transaction>  $query
     */
    private function withoutCategory(Builder $query): void
    {
        $query->whereNull('category')->orWhereIn('category', [FinanceCategories::OTHER, FinanceCategories::OTHER_INCOME]);
    }

    /**
     * @return Builder<Transaction>
     */
    private function bookings(): Builder
    {
        return Transaction::query()->where('user_id', $this->user->id)->where('household_id', $this->householdId)->whereNull('duplicate_of_id');
    }
}
