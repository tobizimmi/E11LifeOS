<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\SalaryPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class SalaryPlanTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->account = BankAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'balance' => 3000, 'balance_on' => '2026-12-08']);
        $this->actingAs($this->user);
    }

    private function book(string $date, float $amount, string $category): Transaction
    {
        return Transaction::factory()->create(['bank_account_id' => $this->account->id, 'user_id' => $this->user->id, 'household_id' => $this->household->id, 'booked_on' => $date, 'amount' => $amount, 'counterparty' => $category, 'category' => $category]);
    }

    /**
     * September good, October too expensive, November with a bonus and without its salary being usual.
     */
    private function threeMonths(): void
    {
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            $this->book($month.'-01', $month === '2026-11' ? 6000 : 2500, 'salary');
            $this->book($month.'-02', -800, 'housing');
            $this->book($month.'-05', -400, 'groceries');
            $this->book($month.'-20', $month === '2026-10' ? -900 : -300, 'leisure');
            $this->book($month.'-21', -5000, 'transfer');
        }
    }

    public function test_the_goals_follow_the_usual_salary_and_every_month_is_judged_by_its_own(): void
    {
        $this->threeMonths();
        $plan = SalaryPlan::for($this->user, $this->household->id);

        // The bonus does not raise the usual salary, and transfers between own accounts do not count.
        $this->assertSame([2500.0, false], [$plan['net'], $plan['own']]);
        $this->assertSame(['needs' => 1250.0, 'housing' => 875.0, 'wants' => 750.0, 'savings' => 500.0], array_column($plan['goals'], 'target', 'key'));
        $this->assertSame(['2026-11', '2026-10', '2026-09'], array_column($plan['months'], 'month'));

        [$november, $october, $september] = $plan['months'];
        $this->assertSame([true, true, true, true], array_values(array_column($september['cells'], 'reached')));
        $this->assertSame([900.0, false, 'bad'], [$october['cells']['wants']['amount'], $october['cells']['wants']['reached'], $october['cells']['wants']['status']]);
        $this->assertSame([400.0, 'bad'], [$october['cells']['savings']['amount'], $october['cells']['savings']['status']]);
        $this->assertSame(3000.0, $november['cells']['needs']['target']);
        $this->assertSame(['needs' => 3, 'housing' => 3, 'wants' => 2, 'savings' => 2], $plan['reached']);

        // Emergency fund and the 4 % rule from the average expenses (1,700 € a month).
        $this->assertSame([5100.0, 3000.0, 2100.0, 5], [$plan['fund']['target'], $plan['fund']['saved'], $plan['fund']['missing'], $plan['fund']['months']]);
        $this->assertSame(['net' => 750000.0, 'expenses' => 510000.0], $plan['freedom']);
    }

    public function test_a_salary_that_came_a_day_early_belongs_to_the_next_month(): void
    {
        $this->book('2026-09-01', 2500, 'salary');
        $this->book('2026-10-01', 2500, 'salary');
        $this->book('2026-10-31', 2500, 'salary');
        $this->book('2026-11-10', -1000, 'housing');

        $november = SalaryPlan::for($this->user, $this->household->id)['months'][0];
        $this->assertSame([2500.0, false, 'bad'], [$november['net'], $november['estimated'], $november['cells']['housing']['status']]);
    }

    public function test_the_page_shows_months_and_goals_can_be_changed(): void
    {
        $this->threeMonths();
        $this->get(route('finance.net-pay'))->assertOk()->assertSee('Mein Netto')->assertSee('2.500 €')->assertSee('2 von 3');

        $page = Volt::test('finance.net-pay')->call('edit')->assertSet('form.needs', '50')
            ->set('form.savings', '40')->call('save')->assertHasErrors('form.savings')
            ->call('useTemplate', 'strict')->assertSet('form.wants', '5')
            ->set('form.net', '3.000,50')->call('save')->assertHasNoErrors()->assertSet('editing', false)->assertSee('Puffer');

        $this->assertSame([3000.5, 5.0], [SalaryPlan::settings($this->user->refresh())['net'], SalaryPlan::settings($this->user)['wants']]);
        $this->assertStringNotContainsString('3000', (string) DB::table('users')->where('id', $this->user->id)->value('salary_plan'));

        $page->call('edit')->set('form.net', '')->call('save')->assertHasNoErrors();
        $this->assertFalse(SalaryPlan::for($this->user->refresh(), $this->household->id)['own']);
    }

    public function test_a_member_adds_own_goals_that_are_checked_every_month(): void
    {
        $this->threeMonths();

        Volt::test('finance.net-pay')->call('edit')->call('addGoal')->call('addGoal')
            ->set('extra.0.label', 'Freizeit')->set('extra.0.category', 'leisure')->set('extra.0.value', '120')->call('save')->assertHasErrors('extra.0.value')
            ->set('extra.0.value', '20')
            ->set('extra.1.label', 'Lebensmittel')->set('extra.1.category', 'salary')->set('extra.1.unit', 'euro')->set('extra.1.value', '1.350,50')->call('save')->assertHasErrors('extra.1.category')
            ->set('extra.1.category', 'groceries')->set('extra.1.value', '350,50')->call('save')->assertHasNoErrors()->assertSee('Freizeit');

        $plan = SalaryPlan::for($this->user->refresh(), $this->household->id);
        $this->assertSame(['extra_0' => 500.0, 'extra_1' => 350.5], array_slice(array_column($plan['goals'], 'target', 'key'), 4, null, true));
        $this->assertSame([2, 0], [$plan['reached']['extra_0'], $plan['reached']['extra_1']]); // October was too expensive; food always is.

        Volt::test('finance.net-pay')->call('edit')->call('removeGoal', 0)->call('save')->assertHasNoErrors();
        $this->assertSame(['Lebensmittel'], array_column(SalaryPlan::extras($this->user->refresh()), 'label'));
    }

    public function test_without_a_salary_the_page_says_what_to_do_and_others_see_nothing(): void
    {
        Volt::test('finance.net-pay')->assertSee('Noch kein Gehalt');

        $this->threeMonths();
        $member = $this->addMemberTo($this->household);
        $this->assertNull(SalaryPlan::for($member, $this->household->id)['net']);
    }

    public function test_the_app_reads_and_changes_the_goals(): void
    {
        $this->threeMonths();
        $token = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/finance/net-pay', $headers)->assertOk()->assertJsonPath('data.reached.wants', 2)->assertJsonPath('data.months.0.month', '2026-11');
        $goals = ['net' => null, 'needs' => 60, 'wants' => 20, 'savings' => 20, 'housing' => 30, 'fund_months' => 6];
        $this->putJson('/api/v1/finance/net-pay', $goals, $headers)->assertOk()->assertJsonPath('data.goals.0.target', 1500);
        $this->putJson('/api/v1/finance/net-pay', ['savings' => 30] + $goals, $headers)->assertUnprocessable();
    }
}
