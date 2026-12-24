<?php

namespace Tests\Feature;

use App\Models\Financing;
use App\Models\Transaction;
use App\Models\Vehicle;
use App\Support\Finance\CashflowStatement;
use App\Support\Finance\FinancingOverview;
use App\Support\Finance\LoanSchedule;
use App\Support\Finance\NetWorth;
use App\Support\Finance\SubscriptionMatcher;
use App\Support\Life\LifeDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinancingTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
    }

    public function test_the_repayment_plan_splits_instalments_into_interest_and_repayment(): void
    {
        $loan = Financing::factory()->make(['amount' => 12000, 'interest_rate' => 6, 'monthly_rate' => 1000, 'starts_on' => '2026-06-01']);

        // June: 60.00 interest, 940.00 repaid; July: 55.30 interest, 944.70 repaid.
        $this->assertSame(10115.3, $loan->remainingDebt());
        $this->assertSame('2027-06-01', $loan->endsOn()->toDateString());
        $this->assertSame(0.0, $loan->schedule()->balanceOn(Carbon::parse('2027-06-01')));
        $this->assertSame(['payments' => 2000.0, 'interest' => 115.3, 'principal' => 1884.7], $loan->schedule()->totalsBetween(Carbon::parse('2026-01-01'), today()));
    }

    public function test_a_balloon_loan_ends_with_the_final_payment_and_the_rate_is_worked_out_without_an_entry(): void
    {
        $loan = Financing::factory()->make(['amount' => 25000, 'down_payment' => 5000, 'interest_rate' => null, 'monthly_rate' => 249, 'final_payment' => 10000, 'term_months' => 48, 'starts_on' => '2026-01-01']);

        $this->assertGreaterThan(2, $loan->effectiveRate());
        $this->assertLessThan(5, $loan->effectiveRate());
        $rows = $loan->schedule()->rows;
        $this->assertCount(48, $rows);
        $this->assertEqualsWithDelta(10249, $rows[47]['payment'], 5);
        $this->assertSame(0.0, $rows[47]['balance']);
        $this->assertSame(0.0, LoanSchedule::impliedRate(1200, 100, 12));
    }

    public function test_the_balance_stated_by_the_bank_and_extra_repayments_are_used(): void
    {
        $loan = Financing::factory()->make(['amount' => 12000, 'interest_rate' => 0, 'monthly_rate' => 100, 'starts_on' => '2026-01-01', 'balance' => 9000, 'balance_on' => '2026-07-10']);
        $this->assertSame(9000.0, $loan->remainingDebt());
        $this->assertSame(8900.0, $loan->remainingDebt(Carbon::parse('2026-08-02')));

        $loan = Financing::factory()->make(['amount' => 12000, 'interest_rate' => 0, 'monthly_rate' => 100, 'starts_on' => '2026-01-01', 'extra_payments' => [['date' => '2026-03-20', 'amount' => 2000]]]);
        $this->assertSame(9300.0, $loan->remainingDebt());
    }

    public function test_an_instalment_below_the_interest_never_ends_and_is_pointed_out(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Dispo', 'amount' => 5000, 'interest_rate' => 12, 'monthly_rate' => 20]);

        $overview = FinancingOverview::for($user);

        $this->assertTrue($overview['never_free']);
        $this->assertNull($overview['debt_free_on']);
        $this->assertStringContainsString('Dispo', $overview['hints'][0]['text']);
    }

    public function test_extra_repayments_save_interest_and_time(): void
    {
        $loan = Financing::factory()->make(['amount' => 12000, 'interest_rate' => 6, 'monthly_rate' => 300, 'starts_on' => '2026-07-01']);

        $result = FinancingOverview::whatIf($loan, 100, 0);

        $this->assertGreaterThan(8, $result['months']);
        $this->assertGreaterThan(200, $result['interest']);
        $this->assertNull(FinancingOverview::whatIf($loan, 0, 0));
    }

    public function test_loans_count_as_debt_but_leasing_does_not(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'amount' => 1200, 'interest_rate' => 0, 'monthly_rate' => 100, 'starts_on' => '2026-07-01']);
        Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id, 'monthly_rate' => 300, 'term_months' => 36, 'starts_on' => '2026-07-01']);
        Financing::factory()->create(['amount' => 99999]);

        $this->assertSame(1100.0, NetWorth::for($user)['liabilities']);
        $overview = FinancingOverview::for($user);
        $this->assertSame(1100.0, $overview['debt']);
        $this->assertSame(100.0, $overview['monthly']);
        $this->assertSame(300.0, $overview['leasing_monthly']);
        $this->assertSame(10500.0, $overview['leasing_left']);
        // Without bank bookings the instalments are added to the expenses.
        $statement = CashflowStatement::for($user);
        $this->assertSame(400.0, $statement['expenses']['total']);
        $this->assertSame(1100.0, $statement['liabilities']['total']);
    }

    public function test_leased_kilometres_are_projected_from_the_vehicle_log(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $vehicle = Vehicle::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'odometer_start' => 100]);
        $vehicle->logs()->create(['created_by' => $user->id, 'kind' => 'fuel', 'date' => '2026-07-14', 'odometer' => 8100]);
        $leasing = Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id, 'vehicle_id' => $vehicle->id, 'starts_on' => '2026-01-15', 'term_months' => 24, 'km_per_year' => 10000, 'km_start' => 100, 'km_extra_cost' => 0.1]);

        $mileage = $leasing->mileage();

        $this->assertSame(20000, $mileage['allowed_total']);
        $this->assertSame(8000, $mileage['driven']);
        $this->assertEqualsWithDelta(32265, $mileage['projected'], 10);
        $this->assertEqualsWithDelta(1226, $mileage['cost'], 2);
    }

    public function test_contracts_are_added_changed_and_closed_on_the_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        $page = Volt::test('financing.index')
            ->call('start', 'car')
            ->set('form.name', 'Autokredit')->set('form.amount', '18.500,50')->set('form.monthly_rate', '350')->set('form.interest_rate', '4,9')->set('form.starts_on', '2026-07-01')
            ->call('save')->assertHasNoErrors()->assertSee('Autokredit');

        $loan = Financing::sole();
        $this->assertSame([18500.5, 4.9, $user->id, $household->id], [$loan->amount, $loan->interest_rate, $loan->user_id, $loan->household_id]);

        $page->set('extraMonthly', '100')->assertSee('Zinsen und bist')
            ->set('extra.date', '2026-08-01')->set('extra.amount', '1.000')->call('addExtra', $loan->id)->assertHasNoErrors();
        $this->assertEquals([['date' => '2026-08-01', 'amount' => 1000]], $loan->fresh()->extra_payments);
        $page->call('edit', $loan->id)->assertSet('form.amount', '18500,5')->set('form.lender', 'Sparkasse')->call('save')->assertHasNoErrors();
        $this->assertSame('Sparkasse', $loan->fresh()->lender);

        $page->call('close', $loan->id);
        $this->assertSame(0.0, $loan->fresh()->remainingDebt());
        $page->call('start', 'leasing')->set('form.name', 'Leasing')->set('form.monthly_rate', '200')->call('save')->assertHasErrors('form.term_months');
    }

    public function test_other_members_contracts_cannot_be_touched(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $foreign = Financing::factory()->create(['user_id' => $this->addMemberTo($household)->id, 'household_id' => $household->id]);

        Volt::actingAs($user)->test('financing.index')->assertDontSee($foreign->name)->call('delete', $foreign->id)->assertStatus(404);
        $this->assertModelExists($foreign);
    }

    public function test_instalments_found_in_the_bookings_are_adopted_and_no_longer_offered_as_contract(): void
    {
        [$user, $household] = $this->memberWithHousehold();

        foreach (['2026-05-01', '2026-06-01', '2026-07-01'] as $day) {
            Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'booked_on' => $day, 'amount' => -199.5, 'counterparty' => 'Santander Consumer Bank', 'purpose' => 'Rate', 'category' => 'other']);
        }

        $key = FinancingOverview::candidates($user)[0]['key'];
        $this->assertContains($key, array_column(SubscriptionMatcher::for($user, $household->id)['unmatched'], 'key'));

        Volt::actingAs($user)->test('financing.index')->assertSee('Santander')
            ->call('adopt', $key)->assertSet('form.monthly_rate', '199,5')
            ->set('form.amount', '5000')->call('save')->assertHasNoErrors();

        $this->assertSame($key, Financing::sole()->payment_key);
        $this->assertSame([], FinancingOverview::candidates($user));
        $this->assertNotContains($key, array_column(SubscriptionMatcher::for($user, $household->id)['unmatched'], 'key'));
    }

    public function test_a_found_instalment_is_linked_with_the_contract_that_is_already_there(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $loan = Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Küche', 'monthly_rate' => 199.5]);

        foreach (['2026-05-01', '2026-06-01', '2026-07-01'] as $day) {
            Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'booked_on' => $day, 'amount' => -199.5, 'counterparty' => 'Santander Consumer Bank', 'purpose' => 'Rate', 'category' => 'other']);
        }

        $candidate = FinancingOverview::candidates($user)[0];
        $this->assertTrue($candidate['match']->is($loan));
        Volt::actingAs($user)->test('financing.index')->assertSee('Gehört zu Küche')->call('linkPayment', $candidate['key'], $loan->id);

        $this->assertSame($candidate['key'], $loan->fresh()->payment_key);
    }

    public function test_the_end_and_the_deadline_show_up_as_dates(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Golf', 'starts_on' => '2024-09-01', 'term_months' => 24, 'cancel_by' => '2026-08-01']);

        $events = LifeDates::between($user, today(), today()->addDays(90));

        $this->assertSame(['2026-08-01', '2026-09-01'], array_column($events, 'date'));
        $this->assertStringContainsString('Golf', $events[1]['title']);
    }
}
