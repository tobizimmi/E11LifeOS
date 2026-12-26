<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\RealEstate\EarningsValue;
use App\Support\RealEstate\EstateMentor;
use App\Support\RealEstate\RentIncrease;
use App\Support\RealEstate\StressTest;
use App\Support\RealEstate\TradesFile;
use App\Support\RealEstate\UtilityStatements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateMentorTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 12:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    /**
     * No tax, so the figures can be followed by hand.
     *
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2020-01-10', 'equity' => 50000,
            'transfer_tax_rate' => 0, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1980, 'monthly_rent' => 0, 'monthly_costs' => 100, 'tax_rate' => 0, 'living_area' => 100,
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function tenant(RealEstate $house, array $with = []): RealEstateTenant
    {
        return RealEstateTenant::factory()->create($with + ['real_estate_id' => $house->id, 'name' => 'Anna Alt', 'move_in_on' => '2024-01-01', 'move_out_on' => null, 'cold_rent' => 800, 'utilities_advance' => 200, 'deposit' => 0, 'area' => 100, 'rent_adjustment' => 'none']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function steps(): array
    {
        return array_column(EstateMentor::for($this->user->fresh(), $this->household->id)['steps'], null, 'key');
    }

    public function test_the_stress_test_adds_up_what_goes_wrong(): void
    {
        $this->assertNull(StressTest::of($this->user, $this->household->id));
        $house = $this->house();
        $this->tenant($house);
        // 100,000 € at 0 % without repayment; the fixed interest ends in December 2026.
        $house->loans()->create(['lender' => 'Volksbank', 'amount' => 120000, 'interest_rate' => 2, 'repayment_rate' => 0, 'fixed_years' => 5, 'start_on' => '2021-12-01']);
        StressTest::save($this->user, ['funds' => 5000, 'extra' => 0, 'rate' => 5, 'vacant_months' => 3, 'repair' => 6000]);

        $test = StressTest::of($this->user->fresh(), $this->household->id);
        // 800 rent − 100 costs − 200 interest.
        $this->assertSame([5000.0, 500.0, 1000.0], [$test['funds'], $test['monthly'], $test['vacant_rent']]);
        // 3 % more on 120,000 € from the seventh month.
        $this->assertSame([['lender' => 'Volksbank', 'estate' => 'Lindenhof', 'month' => 7, 'on' => '2026-12-01', 'more' => 300.0]], $test['loans']);
        $rows = array_column($test['rows'], null, 'key');
        $this->assertSame([17000.0, 5000 + 24 * 500 - 18 * 300.0, 14000.0, 11000.0], [$rows['base']['end'], $rows['interest']['end'], $rows['vacancy']['end'], $rows['repair']['end']]);
        // First month: 500 − 1,000 − 6,000; the lowest point is after the third.
        $this->assertSame([0, -2500.0, 7500.0, false], [$rows['all']['empty_after'], $rows['all']['lowest'], $test['needed'], $test['passed']]);

        StressTest::save($this->user, ['funds' => $test['needed'], 'extra' => 0, 'rate' => 5, 'vacant_months' => 3, 'repair' => 6000]);
        $this->assertTrue(StressTest::of($this->user->fresh(), $this->household->id)['passed']);
    }

    public function test_the_mentor_leads_from_step_to_step(): void
    {
        $house = $this->house(['construction_year' => null]);
        $this->assertSame(['figures', false], [collect($this->steps())->firstWhere('current', true)['key'], $this->steps()['figures']['done']]);
        $this->assertStringContainsString('Baujahr, Miete', $this->steps()['figures']['text']);

        $house->update(['construction_year' => 1980]);
        $tenant = $this->tenant($house);
        $repair = $house->repairs()->create(['title' => 'Wasserhahn', 'status' => 'reported', 'reported_on' => '2026-06-14']);
        $this->assertStringContainsString('Wasserhahn', $this->steps()['urgent']['text']);
        $repair->delete();

        // Three months of 100 € costs.
        $this->assertSame(['cushion', false], [collect($this->steps())->firstWhere('current', true)['key'], $this->steps()['cushion']['done']]);
        StressTest::save($this->user, ['funds' => 20000, 'extra' => 0, 'rate' => 5, 'vacant_months' => 3, 'repair' => 6000]);
        $steps = $this->steps();
        $this->assertSame([true, true, true, false], [$steps['cushion']['done'], $steps['stress']['done'], $steps['cashflow']['done'], $steps['parts']['done']]);
        $this->assertSame('parts', collect($steps)->firstWhere('current', true)['key']);

        // 700 € a month are left, the heating needs 1,000 €.
        $house->parts()->create(['name' => 'Heizung', 'built_year' => 2008, 'lifetime' => 20, 'cost' => 24000]);
        $this->assertStringContainsString('300 €', $this->steps()['parts']['text']);
        $house->costs()->create(['type' => 'reserve', 'label' => 'Rücklage', 'amount' => 400, 'frequency' => 'monthly', 'starts_on' => '2026-01-01']);

        $this->assertStringContainsString('Vergleichsmiete', $this->steps()['rent']['text']);
        $house->update(['local_rent' => 10]);
        $this->assertSame([false, route('real-estate.tenant', $tenant)], [$this->steps()['rent']['done'], $this->steps()['rent']['url']]);
        $this->assertStringContainsString('200 €', $this->steps()['rent']['text']);
        $house->update(['local_rent' => 8.5]);
        $this->assertTrue($this->steps()['rent']['done']);
        $this->assertArrayNotHasKey('loans', $this->steps());
        $house->loans()->create(['lender' => 'Volksbank', 'amount' => 50000, 'interest_rate' => 4, 'repayment_rate' => 1, 'fixed_years' => 10, 'start_on' => '2018-07-01']);
        $this->assertStringContainsString('01.07.2028', $this->steps()['loans']['text']);
        $this->assertStringContainsString('200 €', $this->steps()['left_over']['text']);
    }

    public function test_the_mentor_page_takes_the_entries(): void
    {
        $this->actingAs($this->user);
        Volt::test('real-estate.mentor')->assertSee('Sobald eine Immobilie gekauft ist');
        $this->tenant($this->house());
        Volt::test('real-estate.mentor')->assertSee('Dein nächster Schritt')
            ->set('form.funds', 'viel')->call('save')->assertHasErrors('form.funds')
            ->set('form.funds', '12.500,00')->set('form.extra', '-200')->set('form.rate', '5,5')->call('save')->assertHasNoErrors()->assertSee('12.500 €');
        $this->assertEquals(['funds' => 12500, 'extra' => -200, 'rate' => 5.5, 'vacant_months' => 6, 'repair' => null], $this->user->fresh()->estate_stress);
    }

    public function test_the_local_rent_is_entered_once(): void
    {
        $house = $this->house();
        $tenant = $this->tenant($house, ['cold_rent' => 800]);
        RentIncrease::save($tenant, ['kind' => 'comparison', 'declared_on' => '2026-06-15', 'local_rent' => 9.5, 'reason' => 'rent_index']);
        $this->assertSame(9.5, $house->fresh()->local_rent);
        $this->assertSame(9.5, EarningsValue::inputs($house->fresh())['market_rent']);

        $this->actingAs($this->user);
        Volt::test('real-estate.tenant', ['tenant' => $tenant->id])->call('newIncrease')->assertSet('increase.local_rent', '9,5');
    }

    public function test_a_change_of_the_details_shows_what_it_does(): void
    {
        $house = $this->house(['tax_rate' => 40, 'monthly_rent' => 1000]);
        $this->actingAs($this->user);

        // Less land: 200,000 × 80 % × 2 % instead of 75 %.
        $page = Volt::test('real-estate.show', ['realEstate' => $house->id])->set('tab', 'purchase')->set('details.land_share', '20')->call('saveDetails')->assertHasNoErrors()->assertSee('Das bewirkt deine Änderung');
        $changed = array_column($page->get('changed'), null, 'key');
        $this->assertEquals([3000, 3200, true], [$changed['depreciation']['before'], $changed['depreciation']['after'], $changed['depreciation']['better']]);
        $this->assertArrayNotHasKey('total', $changed);
        $page->set('details.notes', 'nur Text')->call('saveDetails')->assertDontSee('Das bewirkt deine Änderung');
    }

    public function test_trades_come_as_a_table_and_advances_only_rise_with_a_reason(): void
    {
        $house = $this->house();
        $item = $house->budgetItems()->create(['phase' => 'renovation', 'trade' => 'roof', 'title' => '=Dach neu', 'planned_amount' => 10000, 'status' => 'commissioned', 'contractor' => 'Dach AG', 'start_on' => '2026-07-01']);
        $house->invoices()->create(['budget_item_id' => $item->id, 'vendor' => 'Dach AG', 'invoice_date' => '2026-06-01', 'paid_on' => '2026-06-02', 'amount' => 12000, 'labor_amount' => 0]);
        $csv = TradesFile::csv($house->fresh());
        $this->assertStringContainsString("'=Dach neu", $csv);
        $this->assertStringContainsString('01.07.2026;;10000,00;12000,00;12000,00;12000,00', $csv);
        $this->actingAs($this->user)->get(route('real-estate.trades-csv', $house))->assertOk();
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger)->get(route('real-estate.trades-csv', $house))->assertNotFound();

        // Half a year in the house, half of the costs: 240 € more a year are 10 € a month.
        $result = ['total' => 1200.0, 'period_days' => 365, 'tenants' => [['costs' => 300.0, 'days' => 182.5, 'suggested_advance' => 50.0], ['costs' => 100.0, 'days' => 365, 'suggested_advance' => null]]];
        $this->assertSame([60.0, null], array_column(UtilityStatements::withExpected($result, 240)['tenants'], 'suggested_advance'));
        $this->assertSame($result, UtilityStatements::withExpected($result, 0));
    }

    public function test_the_app_gets_mentor_and_effects(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $this->getJson('/api/v1/real-estate/mentor', $headers)->assertOk()->assertJsonPath('data.mentor', null);
        $house = $this->house(['monthly_rent' => 1000]);

        $this->putJson('/api/v1/real-estate/mentor', ['funds' => 9000, 'rate' => 5, 'vacant_months' => 99], $headers)->assertUnprocessable();
        $this->putJson('/api/v1/real-estate/mentor', ['funds' => 9000, 'rate' => 5, 'vacant_months' => 3], $headers)->assertOk()->assertJsonPath('data.mentor.stress.funds', 9000);
        $this->putJson('/api/v1/real-estate/'.$house->id, ['purchase_price' => 250000, 'local_rent' => 11], $headers)->assertOk()->assertJsonPath('data.local_rent', 11)->assertJsonPath('data.changed.0.key', 'total');
        $this->get('/api/v1/real-estate/'.$house->id.'/trades/csv', $headers)->assertOk();
    }
}
