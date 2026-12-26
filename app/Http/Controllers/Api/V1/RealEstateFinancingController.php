<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Quote;
use App\Models\QuoteComparison;
use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanExtra;
use App\Models\RealEstateScenario;
use App\Models\Transaction;
use App\Support\RealEstate\EstateOutlook;
use App\Support\RealEstate\ExtraRepayments;
use App\Support\RealEstate\LiquidityPlan;
use App\Support\RealEstate\LoanDebits;
use App\Support\RealEstate\Loans;
use App\Support\RealEstate\TradeQuotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Mobile API for the financing in detail: the plan of a loan with extra repayments and the bank's
 * figures, the next ten years, the money needed and the quotes per trade. Changes answer with the
 * page they belong to.
 */
class RealEstateFinancingController extends ApiController
{
    // ── One loan ─────────────────────────────────────────────────────────

    public function loan(int $estate, int $loan): JsonResponse
    {
        return $this->ok($this->loanPage($this->findLoan($estate, $loan)));
    }

    /**
     * What an extra repayment would save, before it is entered.
     */
    public function tryExtra(Request $request, int $estate, int $loan): JsonResponse
    {
        $model = $this->findLoan($estate, $loan);
        $result = ExtraRepayments::tryOut($model, ExtraRepayments::fields($request->validate(ExtraRepayments::rules())));

        return $this->ok(['saved' => $result['saved'], 'months' => $result['months'], 'ends_on' => $result['ends_on']?->toDateString()]);
    }

    public function storeExtra(Request $request, int $estate, int $loan): JsonResponse
    {
        $this->findLoan($estate, $loan)->extras()->create(ExtraRepayments::fields($request->validate(ExtraRepayments::rules())));

        return $this->ok($this->loanPage($this->findLoan($estate, $loan)), 201);
    }

    public function destroyExtra(int $estate, int $loan, int $extra): JsonResponse
    {
        $model = $this->findLoan($estate, $loan);

        return $this->deleted(RealEstateLoanExtra::where('loan_id', $model->id)->find($extra) ?? abort(404));
    }

    /**
     * A month as on the bank statement; without values the correction is taken back.
     */
    public function correct(Request $request, int $estate, int $loan, string $month): JsonResponse
    {
        Loans::correct($this->findLoan($estate, $loan), Carbon::parse($month.'-01'), $request->validate(Loans::monthRules()));

        return $this->ok($this->loanPage($this->findLoan($estate, $loan)));
    }

    public function payee(Request $request, int $estate, int $loan): JsonResponse
    {
        $data = $request->validate(['key' => ['present', 'nullable', 'string', 'max:255']]);
        $this->findLoan($estate, $loan)->update(['payment_key' => $data['key'] ?: null]);

        return $this->ok($this->loanPage($this->findLoan($estate, $loan)));
    }

    /**
     * A debit that is no instalment becomes an extra repayment.
     */
    public function takeDebit(int $estate, int $loan, int $debit): JsonResponse
    {
        $model = $this->findLoan($estate, $loan);
        $transaction = Transaction::where('user_id', $this->user()->id)->where('amount', '<', 0)->find($debit) ?? abort(404);
        $model->extras()->create(['paid_on' => $transaction->booked_on->toDateString(), 'amount' => -$transaction->amount]);

        return $this->ok($this->loanPage($this->findLoan($estate, $loan)), 201);
    }

    /**
     * Interest on savings to compare with, and the money available now.
     */
    public function settings(Request $request, int $estate): JsonResponse
    {
        $data = $request->validate([
            'savings_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:20'],
            'liquid_funds' => ['sometimes', 'nullable', 'numeric', 'min:-100000000', 'max:100000000'],
        ]);
        $property = $this->find($estate);
        $property->update($data);

        return $this->ok(['savings_rate' => $property->savings_rate, 'liquid_funds' => $property->liquid_funds]);
    }

    // ── Next ten years ───────────────────────────────────────────────────

    /**
     * With assumptions in the query the result is for those, otherwise as expected.
     */
    public function outlook(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $given = $request->validate(array_map(fn (array $rules) => array_map(fn (mixed $rule) => $rule === 'required' ? 'sometimes' : $rule, $rules), EstateOutlook::rules()));

        return $this->ok($this->outlookPage($property, EstateOutlook::inputs($given + EstateOutlook::preset($property))));
    }

    public function storeScenario(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']] + EstateOutlook::rules());
        $scenario = EstateOutlook::save($property, $data['name'], $data);

        return $this->ok(['saved' => (string) $scenario->id] + $this->outlookPage($property, EstateOutlook::inputs($data)), 201);
    }

    public function destroyScenario(int $estate, int $scenario): JsonResponse
    {
        return $this->deleted(RealEstateScenario::where('real_estate_id', $this->find($estate)->id)->find($scenario) ?? abort(404));
    }

    // ── Money needed ─────────────────────────────────────────────────────

    public function liquidity(int $estate): JsonResponse
    {
        $plan = LiquidityPlan::for($this->find($estate));

        return $this->ok([
            'funds' => $plan['funds'],
            'in' => $plan['in'],
            'out' => $plan['out'],
            'lowest' => $plan['lowest'] ? ['month' => $plan['lowest']['month']->format('Y-m'), 'balance' => $plan['lowest']['balance']] : null,
            'months' => array_map(fn (array $month) => ['month' => $month['month']->format('Y-m')] + $month, $plan['months']),
            'undated' => $plan['undated'],
        ]);
    }

    // ── Quotes per trade ─────────────────────────────────────────────────

    public function quotes(int $estate): JsonResponse
    {
        return $this->ok($this->quotePage($this->find($estate)));
    }

    public function storeQuote(Request $request, int $estate, int $item): JsonResponse
    {
        $property = $this->find($estate);
        $trade = RealEstateBudgetItem::where('real_estate_id', $property->id)->find($item) ?? abort(404);
        TradeQuotes::add($trade, $request->validate(TradeQuotes::rules()), $this->user());

        return $this->ok($this->quotePage($property), 201);
    }

    /**
     * Commissions a quote, or takes it back when it already is.
     */
    public function chooseQuote(int $estate, int $quote): JsonResponse
    {
        $property = $this->find($estate);
        $model = $this->findQuote($property, $quote);
        $model->comparison->choose($model->comparison->chosen_quote_id === $model->id ? null : $model);

        return $this->ok($this->quotePage($property));
    }

    public function destroyQuote(int $estate, int $quote): JsonResponse
    {
        $model = $this->findQuote($this->find($estate), $quote);

        if ($model->comparison->chosen_quote_id === $model->id) {
            $model->comparison->choose(null);
        }

        return $this->deleted($model);
    }

    // ── Pages ────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function loanPage(RealEstateLoan $loan): array
    {
        $plan = $loan->plan();
        $fixedUntil = $loan->fixedUntil();
        $advice = ExtraRepayments::advice($loan);
        $debits = LoanDebits::check($loan, $this->user());

        return [
            'id' => $loan->id,
            'lender' => $loan->lender,
            'amount' => $loan->amount,
            'balance' => $loan->balance(),
            'instalment' => $plan->instalmentOn(today()),
            'interest_total' => $plan->interestTotal(),
            'ends_on' => $plan->endsOn()?->toDateString(),
            'fixed_until' => $fixedUntil?->toDateString(),
            'balance_after_fixed' => $fixedUntil ? $plan->balanceOn($fixedUntil) : null,
            'instalment_after_fixed' => $fixedUntil ? $plan->instalmentOn($fixedUntil) : null,
            'dated' => $plan->dated,
            'hints' => Loans::hints($loan),
            'years' => $plan->years(),
            'months' => $plan->dated ? array_map(fn (array $row) => ['month' => $row['month']->format('Y-m'), 'interest' => $row['interest'], 'principal' => $row['principal'], 'extra' => $row['extra'], 'balance' => $row['balance'], 'corrected' => $row['corrected']], $plan->rows) : [],
            'advice' => $advice ? ['ends_on' => $advice['ends_on']?->toDateString(), 'payments' => array_map(fn (array $row) => ['paid_on' => $row['paid_on']->toDateString()] + $row, $advice['payments'])] + $advice : null,
            'debits' => [
                'linked' => $debits['linked'],
                'months' => array_map(fn (array $row) => ['month' => $row['month']->format('Y-m'), 'on' => $row['on']?->toDateString()] + $row, $debits['months']),
                'others' => array_map(fn (array $row) => ['on' => $row['on']->toDateString()] + $row, $debits['others']),
            ],
            'payees' => $debits['linked'] ? [] : LoanDebits::candidates($loan, $this->user()),
        ];
    }

    /**
     * @param  array{follow_up_rate: ?float, vacancy_rate: float, rent_increase: float, cost_increase: float, value_increase: float, upkeep_per_sqm: float}  $inputs
     * @return array<string, mixed>
     */
    private function outlookPage(RealEstate $property, array $inputs): array
    {
        $history = EstateOutlook::sincePurchase($property);
        $start = EstateOutlook::starting($property);
        $choices = [];

        foreach (EstateOutlook::presetLabels() as $key => $label) {
            $choices[] = [$key, $label, EstateOutlook::preset($property, $key)];
        }

        foreach ($property->scenarios()->get() as $scenario) {
            $choices[] = [(string) $scenario->id, $scenario->name, EstateOutlook::inputs($scenario->only(EstateOutlook::FIELDS))];
        }

        return [
            'history' => $history ? ['since' => $history['since']->toDateString()] + $history : null,
            'tax_free_from' => $property->rentalShare() > 0 ? EstateOutlook::taxFreeFrom($property)?->toDateString() : null,
            'start' => ['valued_on' => $start['valued_on']?->toDateString()] + $start,
            'inputs' => $inputs,
            'result' => EstateOutlook::project($property, $inputs),
            'choices' => array_map(function (array $choice) use ($property): array {
                $result = EstateOutlook::project($property, $choice[2]);

                return ['key' => $choice[0], 'label' => $choice[1], 'inputs' => $choice[2], 'gain' => $result['gain'], 'lowest_month' => $result['lowest_month']];
            }, $choices),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function quotePage(RealEstate $property): array
    {
        return array_map(fn (array $row) => [
            'id' => $row['item']->id,
            'title' => $row['item']->title,
            'status' => $row['item']->status,
            'budget' => $row['item']->planned_amount,
            'comparison_id' => $row['comparison']?->id,
            'chosen_id' => $row['chosen']?->id,
            'cheapest_id' => $row['cheapest']?->id,
            'spread' => $row['spread'],
            'to_budget' => $row['to_budget'],
            'quotes' => array_map(fn (Quote $quote) => [
                'id' => $quote->id, 'vendor' => $quote->vendor, 'amount' => $quote->amount, 'notes' => $quote->notes,
                'valid_until' => $quote->valid_until ? Carbon::parse($quote->valid_until)->toDateString() : null, 'expired' => $quote->isExpired(),
            ], $row['quotes']),
        ], TradeQuotes::overview($property, $this->user()));
    }

    private function find(int $id): RealEstate
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return RealEstate::query()->visibleTo($this->user(), $household->id)->find($id) ?? abort(404);
    }

    private function findLoan(int $estate, int $id): RealEstateLoan
    {
        return RealEstateLoan::where('real_estate_id', $this->find($estate)->id)->find($id) ?? abort(404);
    }

    private function findQuote(RealEstate $property, int $id): Quote
    {
        $comparisons = QuoteComparison::query()->visibleTo($this->user(), $property->household_id)->whereIn('budget_item_id', $property->budgetItems()->reorder()->select('id'))->select('id');

        return Quote::whereIn('quote_comparison_id', $comparisons)->find($id) ?? abort(404);
    }
}
