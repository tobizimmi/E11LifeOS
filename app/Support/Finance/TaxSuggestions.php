<?php

namespace App\Support\Finance;

use App\Models\ExternalLink;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Recognises tax-relevant bookings: first by what the member marked before for the same payee, then by
 * typical words. Nothing is marked without a click, unless automatic marking of known payees is on.
 */
class TaxSuggestions
{
    /**
     * Unmarked expenses that look tax-relevant.
     *
     * @return list<array{transaction: Transaction, category: string, learned: bool}>
     */
    public static function between(User $user, int $householdId, Carbon $from, Carbon $to): array
    {
        $learned = self::learned($user, $householdId);

        return Transaction::where('user_id', $user->id)->where('household_id', $householdId)
            ->whereNull('tax_category')->where('tax_ignored', false)->whereNull('duplicate_of_id')->where('amount', '<', 0)
            ->whereBetween('booked_on', [$from->toDateString(), $to->toDateString().' 23:59:59'])
            ->orderBy('booked_on')->get()
            ->map(function (Transaction $transaction) use ($learned) {
                $known = $learned[FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose)] ?? null;

                return ['transaction' => $transaction, 'category' => $known ?? TaxCategories::suggest($transaction), 'learned' => $known !== null];
            })
            ->filter(fn (array $row) => $row['category'] !== null)
            ->values()->all();
    }

    /**
     * Payee key => tax category given to it last. Payees that were also turned down are not learned.
     *
     * @return array<string, string>
     */
    public static function learned(User $user, int $householdId): array
    {
        $decided = Transaction::where('user_id', $user->id)->where('household_id', $householdId)->where('amount', '<', 0)
            ->where(fn ($query) => $query->whereNotNull('tax_category')->orWhere('tax_ignored', true))
            ->orderBy('booked_on')->get(['id', 'counterparty', 'purpose', 'tax_category', 'tax_ignored'])
            ->groupBy(fn (Transaction $transaction) => FinanceReport::payeeKey($transaction->counterparty, $transaction->purpose));

        return $decided->reject(fn (Collection $group, string $key) => $key === '—' || $group->contains('tax_ignored', true))
            ->map(fn (Collection $group) => (string) $group->last()->tax_category)->all();
    }

    /**
     * Marks new bookings of known payees for members who switched this on.
     */
    public static function markKnown(User $user): int
    {
        $household = $user->currentHousehold();

        if (! $user->tax_auto_mark || ! $household) {
            return 0;
        }

        $known = array_filter(self::between($user, $household->id, today()->subMonths(3), today()), fn (array $row) => $row['learned']);
        array_walk($known, fn (array $row) => $row['transaction']->update(['tax_category' => $row['category']]));

        return count($known);
    }

    /**
     * Tax-relevant bookings of a year without a linked document.
     *
     * @return Collection<int, Transaction>
     */
    public static function withoutDocument(User $user, int $householdId, int $year): Collection
    {
        $bookings = TaxYear::bookings($user, $householdId, $year);
        $linked = ExternalLink::where('household_id', $householdId)->where('linkable_type', 'transaction')->whereIn('linkable_id', $bookings->pluck('id'))->pluck('linkable_id');

        return $bookings->whereNotIn('id', $linked)->values()->toBase();
    }
}
