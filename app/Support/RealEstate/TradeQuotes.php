<?php

namespace App\Support\RealEstate;

use App\Models\Quote;
use App\Models\QuoteComparison;
use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Quotes of the craftsmen next to each trade. They live in the quote comparisons, where pros, cons
 * and documents are kept too.
 */
class TradeQuotes
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'vendor' => ['required', 'string', 'max:255'],
            $prefix.'amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            $prefix.'valid_until' => ['nullable', 'date'],
            $prefix.'notes' => ['nullable', 'string', 'max:3000'],
        ];
    }

    /**
     * Trades with their quotes, the cheapest first; the ones still to be decided at the top.
     *
     * @return list<array{item: RealEstateBudgetItem, comparison: ?QuoteComparison, quotes: list<Quote>, cheapest: ?Quote, chosen: ?Quote, spread: float, to_budget: ?float}>
     */
    public static function overview(RealEstate $realEstate, User $user): array
    {
        $items = $realEstate->budgetItems()->get();
        $comparisons = QuoteComparison::query()->visibleTo($user, $realEstate->household_id)->whereIn('budget_item_id', $items->pluck('id'))->with('quotes')->orderBy('id')->get()->keyBy('budget_item_id');
        $rows = [];

        foreach ($items as $item) {
            $comparison = $comparisons->get($item->id);

            if ($comparison === null && ($item->status === 'done' || $item->phase === 'purchase')) {
                continue;
            }

            $quotes = $comparison ? $comparison->quotes->sortBy(fn (Quote $quote) => $quote->amount ?? INF)->values() : collect();
            $priced = $quotes->filter(fn (Quote $quote) => $quote->amount !== null);
            $chosen = $quotes->firstWhere('id', $comparison?->chosen_quote_id);
            $cheapest = $priced->first();
            $rows[] = [
                'item' => $item,
                'comparison' => $comparison,
                'quotes' => array_values($quotes->all()),
                'cheapest' => $cheapest,
                'chosen' => $chosen,
                'spread' => $priced->count() > 1 ? round($priced->max('amount') - $priced->min('amount'), 2) : 0.0,
                // Choosing takes the quote over as the budget, so there is nothing to compare afterwards.
                'to_budget' => ! $chosen && $cheapest && $item->planned_amount > 0 ? round($cheapest->amount - $item->planned_amount, 2) : null,
            ];
        }

        usort($rows, fn (array $a, array $b) => self::rank($a) <=> self::rank($b));

        return $rows;
    }

    /**
     * @param  array{comparison: ?QuoteComparison, quotes: list<Quote>, chosen: ?Quote}  $row
     */
    private static function rank(array $row): int
    {
        return $row['chosen'] ? 2 : ($row['quotes'] === [] ? 1 : 0);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function add(RealEstateBudgetItem $item, array $data, User $user): Quote
    {
        return DB::transaction(function () use ($item, $data, $user): Quote {
            $realEstate = $item->realEstate;
            $comparison = QuoteComparison::query()->visibleTo($user, $realEstate->household_id)->where('budget_item_id', $item->id)->orderBy('id')->first()
                ?? QuoteComparison::create([
                    'household_id' => $realEstate->household_id,
                    'created_by' => $user->id,
                    'visibility' => $realEstate->visibility,
                    'title' => mb_substr($item->title.' · '.$realEstate->name, 0, 255),
                    'icon' => '🧱',
                    'real_estate_id' => $realEstate->id,
                    'budget_item_id' => $item->id,
                ]);

            if ($item->status === 'planned') {
                $item->update(['status' => 'quoted']);
            }

            return $comparison->quotes()->create([
                'vendor' => trim((string) $data['vendor']),
                'amount' => round((float) $data['amount'], 2),
                'valid_until' => ($data['valid_until'] ?? null) ?: null,
                'notes' => ($data['notes'] ?? null) ?: null,
                'quoted_on' => today()->toDateString(),
                'position' => (int) $comparison->quotes()->max('position') + 1,
            ]);
        });
    }
}
