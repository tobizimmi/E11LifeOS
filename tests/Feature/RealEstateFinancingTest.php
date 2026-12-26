<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Household;
use App\Models\QuoteComparison;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateLoanExtra;
use App\Models\RealEstateLoanMonth;
use App\Models\RealEstateScenario;
use App\Models\RealEstateTenant;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\NetWorth;
use App\Support\Finance\SubscriptionMatcher;
use App\Support\RealEstate\EstateOutlook;
use App\Support\RealEstate\ExtraRepayments;
use App\Support\RealEstate\LiquidityPlan;
use App\Support\RealEstate\LoanDebits;
use App\Support\RealEstate\LoanPlan;
use App\Support\RealEstate\Loans;
use App\Support\RealEstate\RealEstateLink;
use App\Support\RealEstate\TradeQuotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateFinancingTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00'));
    }

    /**
     * @param  array<string, mixed>  $property
     * @return array{0: User, 1: RealEstate, 2: Household}
     */
    private function property(array $property = []): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $realEstate = RealEstate::factory()->rental()->for($household)->create($property + [
            'created_by' => $user->id, 'name' => 'Lindenhaus', 'living_area' => 100, 'purchase_date' => '2025-01-01', 'purchase_price' => 300000, 'equity' => 60000,
            'transfer_tax_rate' => 5, 'notary_rate' => 2, 'land_registry_rate' => 0, 'broker_rate' => 3, 'land_share' => 20, 'construction_year' => 1980, 'monthly_costs' => 100, 'monthly_rent' => 1000, 'tax_rate' => 40,
        ]);
        $this->actingAs($user);

        return [$user, $realEstate, $household];
    }

    /**
     * @param  array<string, mixed>  $loan
     */
    private function loan(RealEstate $realEstate, array $loan = []): RealEstateLoan
    {
        return $realEstate->loans()->create($loan + ['lender' => 'Sparkasse', 'kind' => 'annuity', 'amount' => 240000, 'interest_rate' => 3, 'repayment_rate' => 2, 'fixed_years' => 10, 'start_on' => '2025-01-01'])->fresh();
    }

    private function account(User $user, Household $household): BankAccount
    {
        return BankAccount::where('user_id', $user->id)->first() ?? BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);
    }

    private function debit(User $user, Household $household, string $day, float $amount, string $payee = 'Sparkasse Musterstadt'): Transaction
    {
        return Transaction::factory()->create(['user_id' => $user->id, 'bank_account_id' => $this->account($user, $household)->id, 'household_id' => $household->id, 'booked_on' => $day, 'amount' => -$amount, 'counterparty' => $payee, 'purpose' => 'Darlehen', 'category' => 'housing']);
    }

    // ── Plan ─────────────────────────────────────────────────────────────

    public function test_the_plan_follows_the_instalment_month_by_month(): void
    {
        [, $realEstate] = $this->property();
        $plan = $this->loan($realEstate)->plan();

        // 240,000 at 3 % + 2 % is 1,000 a month: 600 interest and 400 repayment at first.
        $this->assertSame([1000.0, 600.0, 400.0, 239600.0], [$plan->rows[0]['payment'], $plan->rows[0]['interest'], $plan->rows[0]['principal'], $plan->rows[0]['balance']]);
        $this->assertSame([599.0, 401.0], [$plan->rows[1]['interest'], $plan->rows[1]['principal']]);
        $this->assertSame(240000.0, $plan->balanceOn(Carbon::parse('2025-01-31')));
        $this->assertSame(239600.0, $plan->balanceOn(Carbon::parse('2025-02-01')));
        $this->assertSame(0.0, $plan->rows[count($plan->rows) - 1]['balance']);
        $this->assertSame(240000.0, round(array_sum(array_column($plan->rows, 'principal')), 2));
        $this->assertSame(0.0, $plan->instalmentOn($plan->endsOn()->addYear()));
    }

    public function test_extra_repayments_once_and_every_year(): void
    {
        [, $realEstate] = $this->property();
        $loan = $this->loan($realEstate);
        $loan->extras()->create(['paid_on' => '2025-02-15', 'amount' => 5000]);
        $loan->extras()->create(['paid_on' => '2026-02-01', 'amount' => 1000, 'yearly' => true, 'ends_on' => '2028-12-31']);
        $plan = $loan->fresh()->plan();
        $extras = collect($plan->rows)->where('extra', '>', 0)->mapWithKeys(fn ($row) => [$row['month']->format('Y-m') => $row['extra']])->all();

        $this->assertSame(['2025-02' => 5000.0, '2026-02' => 1000.0, '2027-02' => 1000.0, '2028-02' => 1000.0], $extras);
        $effect = ExtraRepayments::effect($loan, $loan->fresh()->extras->all());
        $this->assertSame(8000.0, $effect['paid']);
        $this->assertGreaterThan(5000, $effect['saved']);
        $this->assertGreaterThan(8, $effect['months']);
    }

    public function test_an_extra_repayment_on_the_29th_of_february_comes_every_year(): void
    {
        $extra = new RealEstateLoanExtra(['paid_on' => '2028-02-29', 'amount' => 100, 'yearly' => true]);

        $this->assertSame(100.0, $extra->amountBetween(Carbon::parse('2029-02-01'), Carbon::parse('2029-03-01')));
        $this->assertSame(0.0, $extra->amountBetween(Carbon::parse('2027-02-01'), Carbon::parse('2027-03-01')));
    }

    public function test_after_the_fixed_period_the_interest_changes_and_the_instalment_only_when_agreed(): void
    {
        [, $realEstate] = $this->property();
        $loan = $this->loan($realEstate, ['follow_up_rate' => 5]);
        $end = Carbon::parse('2035-01-01');

        $this->assertSame(1000.0, $loan->plan()->instalmentOn($end));
        $this->assertSame(round($loan->plan()->rows[119]['balance'] * 5 / 1200, 2), $loan->plan()->rows[120]['interest']);

        $loan->update(['follow_up_repayment' => 3]);
        $this->assertSame(round($loan->plan()->rows[119]['balance'] * 8 / 1200, 2), $loan->plan()->instalmentOn($end));

        // An instalment below the interest is raised to it; the debt then stays.
        $loan->update(['follow_up_rate' => 12, 'follow_up_repayment' => null]);
        $this->assertNull($loan->plan()->endsOn());
        $this->assertSame($loan->plan()->rows[120]['balance'], $loan->plan()->rows[300]['balance']);
        $this->assertContains('Mit dieser Rate wird das Darlehen nie abbezahlt.', Loans::hints($loan));
    }

    public function test_the_plan_goes_on_from_a_month_corrected_with_the_bank_statement(): void
    {
        [, $realEstate] = $this->property();
        $loan = $this->loan($realEstate);

        // Paid out only in part: interest only, then the full debt.
        Loans::correct($loan, Carbon::parse('2025-01-15'), ['interest' => '120', 'principal' => '0', 'balance' => '50000']);
        Loans::correct($loan->fresh(), Carbon::parse('2025-02-01'), ['balance' => '240000', 'principal' => '0']);
        $rows = $loan->fresh()->plan()->rows;
        $this->assertSame([120.0, 0.0, 50000.0, true], [$rows[0]['interest'], $rows[0]['principal'], $rows[0]['balance'], $rows[0]['corrected']]);
        $this->assertSame([125.0, 240000.0], [$rows[1]['interest'], $rows[1]['balance']]);
        $this->assertSame([600.0, 239600.0, false], [$rows[2]['interest'], $rows[2]['balance'], $rows[2]['corrected']]);

        // Only the debt: the repayment follows from it.
        Loans::correct($loan->fresh(), Carbon::parse('2025-03-01'), ['balance' => '239500']);
        $this->assertSame(500.0, $loan->fresh()->plan()->rows[2]['principal']);

        Loans::correct($loan->fresh(), Carbon::parse('2025-03-01'), []);
        $this->assertSame(2, RealEstateLoanMonth::count());
    }

    public function test_a_loan_not_paid_out_yet_may_stand_at_zero(): void
    {
        [, $realEstate] = $this->property();
        $loan = $this->loan($realEstate);
        Loans::correct($loan, Carbon::parse('2025-01-01'), ['interest' => '0', 'principal' => '0', 'balance' => '0']);
        Loans::correct($loan->fresh(), Carbon::parse('2025-03-01'), ['interest' => '0', 'principal' => '0', 'balance' => '240000']);
        $plan = $loan->fresh()->plan();

        $this->assertSame([0.0, 0.0, 240000.0, 239600.0], array_map(fn (int $row) => $plan->rows[$row]['balance'], [0, 1, 2, 3]));
    }

    public function test_the_instalment_of_the_bank_sets_the_repayment(): void
    {
        [, $realEstate] = $this->property();
        $data = ['lender' => 'Bank', 'kind' => 'annuity', 'amount' => 240000, 'interest_rate' => 3, 'fixed_years' => 10, 'monthly_payment' => 1100, 'start_on' => '2025-01-01'];
        $loan = Loans::save($realEstate, $data);
        $this->assertSame([1100.0, 2.5], [$loan->monthlyRate(), $loan->fresh()->repayment_rate]);

        // An older app sends only interest and repayment.
        Loans::save($realEstate, ['lender' => 'Bank neu', 'kind' => 'annuity', 'amount' => 240000, 'interest_rate' => 3, 'repayment_rate' => 2.5, 'fixed_years' => 10], $loan);
        $this->assertSame(1100.0, $loan->monthlyRate());
        Loans::save($realEstate, ['lender' => 'Bank neu', 'kind' => 'annuity', 'amount' => 240000, 'interest_rate' => 3, 'repayment_rate' => 2, 'fixed_years' => 10], $loan);
        $this->assertSame(1000.0, $loan->monthlyRate());

        $this->expectException(ValidationException::class);
        Loans::save($realEstate, ['monthly_payment' => 500] + $data);
    }

    // ── Extra repayments: worth it? ──────────────────────────────────────

    public function test_the_comparison_with_savings_counts_the_tax_on_both_sides(): void
    {
        [, $realEstate] = $this->property(['savings_rate' => 3]);
        $loan = $this->loan($realEstate);
        $this->assertNull(ExtraRepayments::advice($loan));
        $loan->extras()->create(['paid_on' => '2027-01-01', 'amount' => 20000]);
        $advice = ExtraRepayments::advice($loan->fresh());

        // 3 % less 40 % tax costs 1.8 %; 3 % savings less 26.375 % bring 2.21 %.
        $this->assertSame([1.8, 2.21, 2.44, 'save'], [$advice['loan_rate_after_tax'], $advice['savings_rate_after_tax'], $advice['break_even'], $advice['better']]);
        $this->assertSame(round($advice['saved'] * 0.6, 2), $advice['saved_after_tax']);
        $this->assertSame([12000.0, [2027]], [$advice['limit'], $advice['over_limit']]);
        $this->assertSame([$advice['saved'], 50.0], [$advice['payments'][0]['saved'], $advice['payments'][0]['month']]);

        // Living in it there is no tax relief for the interest.
        $realEstate->update(['usage' => RealEstate::OWNER]);
        $this->assertSame([3.0, 'repay'], [ExtraRepayments::advice($loan->fresh())['loan_rate_after_tax'], ExtraRepayments::advice($loan->fresh())['better']]);
    }

    // ── Bank ─────────────────────────────────────────────────────────────

    public function test_debits_are_compared_with_the_plan(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $loan = $this->loan($realEstate);
        $this->debit($user, $household, '2026-07-31', 1000);
        // August slipped into September, October differs, November is missing.
        $this->debit($user, $household, '2026-09-01', 1000);
        $this->debit($user, $household, '2026-09-30', 1000);
        $this->debit($user, $household, '2026-10-30', 950);
        $extra = $this->debit($user, $household, '2026-10-12', 7000);
        $this->debit($user, $household, '2026-10-12', 60, 'Stadtwerke');

        $candidate = LoanDebits::candidates($loan, $user)[0];
        $this->assertSame(['sparkasse musterstadt', true], [$candidate['key'], $candidate['match']]);
        $loan->update(['payment_key' => $candidate['key']]);
        $check = LoanDebits::check($loan->fresh(), $user);

        $this->assertSame(['2026-12' => 'pending', '2026-11' => 'missing', '2026-10' => 'differs', '2026-09' => 'paid', '2026-08' => 'paid', '2026-07' => 'paid'], collect($check['months'])->mapWithKeys(fn ($row) => [$row['month']->format('Y-m') => $row['status']])->all());
        $this->assertSame([[$extra->id, 7000.0]], array_map(fn ($row) => [$row['id'], $row['amount']], $check['others']));

        Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->call('openLoan', $loan->id)->assertSee('Sondertilgung')->call('takeDebit', $extra->id)->assertHasNoErrors();
        $this->assertSame([], LoanDebits::check($loan->fresh(), $user)['others']);
        $this->assertSame([7000.0, '2026-10-12'], [RealEstateLoanExtra::sole()->amount, RealEstateLoanExtra::sole()->paid_on->toDateString()]);

        // The instalment is no contract to adopt.
        $this->assertNotContains('sparkasse musterstadt', array_column(SubscriptionMatcher::for($user, $household->id)['unmatched'], 'key'));
    }

    public function test_the_debt_is_the_same_everywhere(): void
    {
        [$user, $realEstate] = $this->property();
        $loan = $this->loan($realEstate);
        $loan->extras()->create(['paid_on' => '2026-01-01', 'amount' => 10000]);
        Loans::correct($loan->fresh(), Carbon::parse('2026-10-01'), ['balance' => '220000']);
        $debt = $loan->fresh()->balance();

        $this->assertSame(219550.0, $debt);
        $this->assertSame($debt, FinancingOverview::for($user)['debt']);
        $this->assertSame($debt, (float) collect(NetWorth::for($user)['groups'])->firstWhere('key', 'loans')['total']);
        Volt::test('real-estate.valuations', ['realEstateId' => $realEstate->id])->assertSee('219.550');
    }

    public function test_the_calendar_reminds_of_the_end_of_the_fixed_interest(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $loan = $this->loan($realEstate, ['fixed_years' => 3]);
        $events = collect(RealEstateLink::events($user, $household->id, Carbon::parse('2027-01-01'), Carbon::parse('2028-01-31')))->where('kind', 'loan')->values();

        $this->assertSame(['2027-01-01', '2028-01-01'], $events->pluck('date')->all());
        $this->assertStringContainsString('tab=financing&loan='.$loan->id, $events[0]['url']);
    }

    // ── Next ten years ───────────────────────────────────────────────────

    public function test_the_projection_adds_up_and_uses_the_plan_of_every_loan(): void
    {
        [, $realEstate] = $this->property();
        $this->loan($realEstate, ['fixed_years' => 5]);
        $in = ['follow_up_rate' => 6.0, 'vacancy_rate' => 10.0, 'rent_increase' => 0.0, 'cost_increase' => 0.0, 'value_increase' => 1.0, 'upkeep_per_sqm' => 10.0];
        $result = EstateOutlook::project($realEstate, $in);
        $first = $result['rows'][0];

        $this->assertCount(10, $result['rows']);
        $this->assertSame(['2027', 10800.0, 2200.0, 303000.0], [$first['label'], $first['rent'], $first['costs'], $first['value']]);
        $this->assertSame(12000.0, round($first['interest'] + $first['principal'], 2));
        // 330,000 of purchase costs, 80 % building, 2 % depreciation: 5,280 a year.
        $this->assertSame(round((10800 - 2200 - $first['interest'] - 5280) * 0.4, 2), $first['tax']);
        $this->assertSame(round(10800 - 2200 - 12000 - $first['tax'], 2), $first['cashflow']);
        $this->assertSame(['Sparkasse'], $result['rows'][3]['fixed_ends']);
        $this->assertGreaterThan($result['rows'][2]['interest'], $result['rows'][3]['interest']);
        $this->assertSame(round($result['equity_then'] - $result['equity_now'] + $result['cashflow'], 2), $result['gain']);
    }

    public function test_cautious_is_worse_than_expected_and_optimistic_better(): void
    {
        [, $realEstate] = $this->property();
        $this->loan($realEstate);
        $gain = fn (string $preset) => EstateOutlook::project($realEstate, EstateOutlook::preset($realEstate, $preset))['gain'];

        $this->assertLessThan($gain('base'), $gain('pessimistic'));
        $this->assertGreaterThan($gain('base'), $gain('optimistic'));
    }

    public function test_living_in_it_there_is_neither_rent_nor_tax(): void
    {
        [, $realEstate] = $this->property(['usage' => RealEstate::OWNER]);
        $row = EstateOutlook::project($realEstate, EstateOutlook::preset($realEstate))['rows'][0];

        $this->assertSame([0.0, 0.0], [$row['rent'], $row['tax']]);
    }

    public function test_the_balance_since_the_purchase(): void
    {
        [, $realEstate] = $this->property();
        $this->loan($realEstate);
        RealEstateInvoice::factory()->for($realEstate)->create(['amount' => 10000, 'paid_on' => '2025-03-01', 'invoice_date' => '2025-02-01']);
        $history = EstateOutlook::sincePurchase($realEstate);

        // 23 months: 1,000 rent, 100 costs and 1,000 instalment each.
        $this->assertSame([23000.0, true, 2300.0], [$history['rents'], $history['rents_estimated'], $history['costs']]);
        $this->assertSame(23000.0, round($history['interest'] + $history['principal'], 2));
        $this->assertSame([-2300.0, 100000.0, 102300.0], [$history['running'], $history['invested'], $history['own_money']]);
        $this->assertSame(round(300000 - $history['debt'] - 102300, 2), $history['result']);
        $this->assertSame('2035-01-02', EstateOutlook::taxFreeFrom($realEstate)->toDateString());
        $this->assertNull(EstateOutlook::sincePurchase($realEstate->fresh()->fill(['purchase_date' => '2027-05-01'])));
    }

    public function test_scenarios_are_saved_overwritten_and_deleted(): void
    {
        [, $realEstate] = $this->property();
        $component = Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->set('section', 'outlook')
            ->set('assumptions.rent_increase', '3,5')->set('scenarioName', 'Hoher Zins')->call('saveScenario')->assertHasNoErrors()->assertSee('Hoher Zins');
        $scenario = RealEstateScenario::sole();
        $this->assertSame([3.5, (string) $scenario->id], [$scenario->rent_increase, $component->get('scenario')]);

        $component->set('assumptions.rent_increase', '1')->call('saveScenario')->assertHasNoErrors();
        $this->assertSame([1, 1.0], [RealEstateScenario::count(), $scenario->fresh()->rent_increase]);
        $component->set('assumptions.rent_increase', 'viel')->assertOk()->call('saveScenario')->assertHasErrors('assumptions.rent_increase');
        $component->call('deleteScenario')->assertSet('scenario', 'base');
        $this->assertSame(0, RealEstateScenario::count());
    }

    // ── Money needed ─────────────────────────────────────────────────────

    public function test_the_liquidity_plan_collects_everything_with_a_date(): void
    {
        [, $realEstate] = $this->property(['liquid_funds' => 10000]);
        $this->loan($realEstate);
        RealEstateTenant::factory()->create(['real_estate_id' => $realEstate->id, 'name' => 'Kim', 'move_in_on' => '2027-02-01', 'move_out_on' => null, 'cold_rent' => 900, 'utilities_advance' => 200]);
        $roof = $realEstate->budgetItems()->create(['title' => 'Dach', 'planned_amount' => 30000, 'status' => 'commissioned', 'start_on' => '2027-01-10', 'end_on' => '2027-03-20']);
        RealEstateInvoice::factory()->for($realEstate)->create(['budget_item_id' => $roof->id, 'vendor' => 'Dachdecker', 'amount' => 6000, 'invoice_date' => '2026-11-01', 'due_on' => '2026-11-20', 'paid_on' => null]);
        $realEstate->budgetItems()->create(['title' => 'Bad', 'planned_amount' => 8000]);
        $realEstate->draws()->create(['source' => 'loan', 'label' => 'Rate 2', 'planned_amount' => 15000, 'planned_on' => '2027-03-01', 'actual_amount' => 5000]);
        $plan = LiquidityPlan::for($realEstate->fresh());
        $months = collect($plan['months'])->keyBy(fn ($month) => $month['month']->format('Y-m'));

        $this->assertCount(12, $plan['months']);
        // December: overdue invoice and instalment. January: a third of the 24,000 open for the roof, instalment and costs.
        $this->assertSame([7000.0, 9100.0], [$months['2026-12']['out'], $months['2027-01']['out']]);
        $this->assertSame([900.0, 10900.0], [$months['2027-02']['in'], $months['2027-03']['in']]);
        $this->assertSame([3000.0, -6100.0], [$months['2026-12']['balance'], $months['2027-01']['balance']]);
        $this->assertSame(['2027-02', -14300.0], [$plan['lowest']['month']->format('Y-m'), $plan['lowest']['balance']]);
        $this->assertSame([['Bad', -8000.0]], array_map(fn ($item) => [$item['label'], $item['amount']], $plan['undated']));

        Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->set('section', 'liquidity')->assertSee('14.300')->set('funds', '50.000')->call('saveFunds')->assertHasNoErrors();
        $this->assertSame(50000.0, $realEstate->fresh()->liquid_funds);
    }

    public function test_a_purchase_still_to_come_counts_with_its_loan(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => '2027-04-01']);
        $this->loan($realEstate, ['start_on' => null]);
        $april = collect(LiquidityPlan::for($realEstate)['months'])->first(fn ($month) => $month['month']->format('Y-m') === '2027-04');

        $this->assertSame([241000.0, 331100.0], [$april['in'], $april['out']]);
    }

    // ── Quotes ───────────────────────────────────────────────────────────

    public function test_quotes_per_trade_from_the_first_to_the_invoice(): void
    {
        [$user, $realEstate] = $this->property();
        $item = $realEstate->budgetItems()->create(['title' => 'Dach', 'trade' => 'roof', 'planned_amount' => 20000]);
        $component = Volt::test('real-estate.trade-quotes', ['realEstateId' => $realEstate->id])
            ->call('addTo', $item->id)->set('quote.vendor', 'Dach Nord')->set('quote.amount', '24.500')->call('save')->assertHasNoErrors()
            ->call('addTo', $item->id)->set('quote.vendor', 'Ziegel Süd')->set('quote.amount', '22.000,50')->set('quote.valid_until', '2026-12-01')->call('save')->assertHasNoErrors()
            ->assertSee('Ziegel Süd')->assertDispatched('budget-changed');

        $row = TradeQuotes::overview($realEstate, $user)[0];
        $this->assertSame([1, ['Ziegel Süd', 'Dach Nord'], 2499.5, 2000.5, 'quoted'], [QuoteComparison::count(), array_map(fn ($quote) => $quote->vendor, $row['quotes']), $row['spread'], $row['to_budget'], $item->fresh()->status]);

        $component->call('choose', $row['quotes'][1]->id);
        $this->assertSame(['Dach Nord', 24500.0, 'commissioned'], [$item->fresh()->contractor, $item->fresh()->planned_amount, $item->fresh()->status]);

        Volt::test('real-estate.show', ['realEstate' => $realEstate->id])->set('tab', 'budget')->assertSee('Angebote je Gewerk')
            ->dispatch('invoice-for-trade', itemId: $item->id)->assertSet('tab', 'invoices')->assertSet('invoice.vendor', 'Dach Nord')->assertSet('invoice.amount', '24500');
    }

    public function test_private_quotes_of_another_member_stay_private(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $item = $realEstate->budgetItems()->create(['title' => 'Dach', 'planned_amount' => 20000]);
        $other = $this->addMemberTo($household);
        $comparison = QuoteComparison::create(['household_id' => $household->id, 'created_by' => $other->id, 'visibility' => 'private', 'title' => 'Geheim', 'icon' => '🧾', 'real_estate_id' => $realEstate->id, 'budget_item_id' => $item->id]);
        $quote = $comparison->quotes()->create(['vendor' => 'Geheim GmbH', 'amount' => 1, 'position' => 1]);

        $this->assertSame([], TradeQuotes::overview($realEstate, $user)[0]['quotes']);
        $this->postJson("/api/v1/real-estate/{$realEstate->id}/quotes/{$quote->id}/choose", [], $this->headersFor($user))->assertNotFound();
    }

    // ── Page ─────────────────────────────────────────────────────────────

    public function test_the_whole_way_of_a_loan_on_the_page(): void
    {
        [, $realEstate] = $this->property();
        $component = Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->assertSee('Wie ist die Immobilie finanziert?')
            ->call('newLoan')->set('loan.lender', 'KfW')->set('loan.kind', 'kfw')->set('loan.amount', '100.000')->set('loan.interest_rate', '3,125')->set('loan.repayment_rate', '')->set('loan.monthly_payment', '400')->set('loan.follow_up_rate', '4,5')
            ->call('saveLoan')->assertHasNoErrors()->assertSet('loan', null);
        $loan = RealEstateLoan::sole();
        $this->assertSame([100000.0, 3.125, 1.675, 4.5, '2025-01-01'], [$loan->amount, $loan->interest_rate, $loan->repayment_rate, $loan->follow_up_rate, $loan->start_on->toDateString()]);

        $component->assertSet('openLoanId', $loan->id)->set('extra.amount', '5.000')->assertSee('Spart ')->call('addExtra')->assertHasNoErrors()->set('savingsRate', '1,5')->assertHasNoErrors()->assertSee('Tilgen ist besser');
        $component->set('openYear', 2026)->call('correctMonth', '2026-11')->assertSet('correcting', '2026-11')->set('correction.balance', '95.000')->call('saveCorrection')->assertHasNoErrors();
        $this->assertSame(95000.0, RealEstateLoanMonth::sole()->balance);
        $component->call('correctMonth', '2026-11')->call('dropCorrection');
        $this->assertSame(0, RealEstateLoanMonth::count());
        $component->call('deleteExtra', RealEstateLoanExtra::sole()->id)->assertDispatched('toast');
        $component->call('editLoan', $loan->id)->set('loan.monthly_payment', '100')->call('saveLoan')->assertHasErrors('loan.monthly_payment');
        $component->call('deleteLoan');
        $this->assertSame(0, RealEstateLoan::count());

        $this->get(route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'financing', 'section' => 'outlook']))->assertOk()->assertSee('Seit dem Kauf');
    }

    public function test_others_reach_nothing(): void
    {
        [, $realEstate] = $this->property();
        $loan = $this->loan($realEstate);
        [$stranger] = $this->memberWithHousehold();
        $headers = $this->headersFor($stranger);
        $base = "/api/v1/real-estate/{$realEstate->id}";

        foreach (["/loans/{$loan->id}", '/outlook', '/liquidity', '/quotes'] as $path) {
            $this->getJson($base.$path, $headers)->assertNotFound();
        }

        $this->actingAs($stranger);
        Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->assertNotFound();
        Volt::test('real-estate.trade-quotes', ['realEstateId' => $realEstate->id])->assertNotFound();
    }

    // ── App ──────────────────────────────────────────────────────────────

    public function test_the_app_gets_the_same_figures(): void
    {
        [$user, $realEstate] = $this->property();
        $headers = $this->headersFor($user);
        $base = "/api/v1/real-estate/{$realEstate->id}";
        $id = $this->postJson($base.'/loans', ['lender' => 'Bank', 'kind' => 'annuity', 'amount' => 240000, 'interest_rate' => 3, 'monthly_payment' => 1000, 'fixed_years' => 10, 'start_on' => '2025-01-01', 'follow_up_rate' => 4], $headers)
            ->assertCreated()->assertJsonPath('data.loans.0.follow_up_rate', 4)->assertJsonPath('data.loans.0.fixed_until', '2035-01-01')->json('data.loans.0.id');

        $this->getJson("{$base}/loans/{$id}/try?amount=10000&paid_on=2027-01-01&yearly=1", $headers)->assertOk()->assertJsonStructure(['data' => ['saved', 'months', 'ends_on']]);
        $page = $this->postJson("{$base}/loans/{$id}/extras", ['amount' => 10000, 'paid_on' => '2027-01-01'], $headers)->assertCreated()->assertJsonPath('data.advice.payments.0.paid_on', '2027-01-01');
        $this->putJson("{$base}/loans/{$id}/months/2026-11", ['balance' => 230000], $headers)->assertOk()->assertJsonPath('data.balance', 230000);
        $this->putJson("{$base}/loans/{$id}/months/2026-13", ['balance' => 230000], $headers)->assertNotFound();
        $this->putJson("{$base}/loans/{$id}/months/2020-01", ['balance' => 230000], $headers)->assertStatus(422);
        $undo = $this->deleteJson("{$base}/loans/{$id}/extras/".$page->json('data.advice.payments.0.id'), [], $headers)->assertOk()->json('data.undo');
        $this->assertNotNull($undo);
        $this->putJson("{$base}/loans/{$id}/payee", ['key' => 'bank'], $headers)->assertOk()->assertJsonPath('data.debits.linked', true);

        $this->putJson($base.'/financing', ['savings_rate' => 2.5], $headers)->assertOk();
        $this->putJson($base.'/financing', ['liquid_funds' => 1000], $headers)->assertOk()->assertJsonPath('data.savings_rate', 2.5);
        $this->getJson($base.'/liquidity', $headers)->assertOk()->assertJsonCount(12, 'data.months')->assertJsonPath('data.months.0.month', '2026-12')->assertJsonPath('data.funds', 1000);

        $this->getJson($base.'/outlook?rent_increase=3&follow_up_rate=5', $headers)->assertOk()->assertJsonPath('data.inputs.rent_increase', 3)->assertJsonPath('data.inputs.vacancy_rate', 2)->assertJsonCount(3, 'data.choices')->assertJsonCount(10, 'data.result.rows');
        $scenario = $this->postJson($base.'/scenarios', ['name' => 'Meins'] + EstateOutlook::preset($realEstate), $headers)->assertCreated()->assertJsonCount(4, 'data.choices')->json('data.saved');
        $this->deleteJson("{$base}/scenarios/{$scenario}", [], $headers)->assertOk();

        $item = $realEstate->budgetItems()->create(['title' => 'Dach', 'planned_amount' => 20000]);
        $quote = $this->postJson("{$base}/trades/{$item->id}/quotes", ['vendor' => 'Nord', 'amount' => 18000], $headers)->assertCreated()->json('data.0.quotes.0.id');
        $this->postJson("{$base}/quotes/{$quote}/choose", [], $headers)->assertOk()->assertJsonPath('data.0.chosen_id', $quote)->assertJsonPath('data.0.budget', 18000);
        $this->deleteJson("{$base}/quotes/{$quote}", [], $headers)->assertOk();
    }

    public function test_a_plan_without_a_start_shows_no_months(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => null]);
        $loan = $this->loan($realEstate, ['start_on' => null]);

        $this->assertFalse(LoanPlan::for($loan)->dated);
        $this->assertSame([240000.0, 0.0], [$loan->balance(), $loan->interestIn(2026)]);
        Volt::test('real-estate.financing', ['realEstateId' => $realEstate->id])->call('openLoan', $loan->id)->assertOk()->set('section', 'liquidity')->assertOk();
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }
}
