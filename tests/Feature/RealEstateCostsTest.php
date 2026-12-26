<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateCost;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateMaintenance;
use App\Models\RealEstateMeter;
use App\Models\RealEstateRepair;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUtilityStatement;
use App\Models\User;
use App\Support\RealEstate\Co2Split;
use App\Support\RealEstate\Metering;
use App\Support\RealEstate\RealEstateLink;
use App\Support\RealEstate\RealEstatePlan;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\RentalAccounting;
use App\Support\RealEstate\RunningCosts;
use App\Support\RealEstate\Upkeep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateCostsTest extends TestCase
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
        $realEstate = RealEstate::factory()->rental()->for($household)->create($property + ['created_by' => $user->id, 'name' => 'Lindenhaus', 'living_area' => 200, 'purchase_date' => '2025-06-01', 'monthly_costs' => 0, 'landlord_name' => 'Alex Muster']);
        $this->actingAs($user);

        return [$user, $realEstate, $household];
    }

    /**
     * @param  array<string, mixed>  $tenant
     */
    private function tenant(RealEstate $realEstate, string $unit, array $tenant = []): RealEstateTenant
    {
        return RealEstateTenant::factory()->create($tenant + ['real_estate_id' => $realEstate->id, 'name' => 'Mieter '.$unit, 'unit' => $unit, 'area' => 100, 'persons' => 1, 'move_in_on' => '2025-07-01', 'move_out_on' => null, 'cold_rent' => 800, 'utilities_advance' => 100]);
    }

    /**
     * @param  array<string, mixed>  $cost
     */
    private function cost(RealEstate $realEstate, array $cost = []): RealEstateCost
    {
        $realEstate->unsetRelation('costs');

        return RealEstateCost::create($cost + ['real_estate_id' => $realEstate->id, 'type' => 'property_tax', 'label' => 'Grundsteuer', 'amount' => 400, 'frequency' => 'yearly', 'recoverable' => false]);
    }

    /**
     * @param  array<string, float>  $readings
     */
    private function meter(RealEstate $realEstate, ?int $unitId, string $kind, array $readings): RealEstateMeter
    {
        $meter = $realEstate->meters()->create(['unit_id' => $unitId, 'kind' => $kind, 'name' => $kind]);

        foreach ($readings as $day => $value) {
            Metering::read($meter, $day, $value);
        }

        return $meter;
    }

    /**
     * @param  list<array<string, mixed>>  $costs
     * @param  array<string, mixed>  $more
     */
    private function statement(RealEstate $realEstate, array $costs, array $more = []): RealEstateUtilityStatement
    {
        return RealEstateUtilityStatement::create($more + ['real_estate_id' => $realEstate->id, 'year' => 2026, 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'total_area' => 200, 'costs' => $costs]);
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

    public function test_costs_count_in_the_months_they_are_paid(): void
    {
        [, $realEstate] = $this->property();
        $this->cost($realEstate);
        $this->cost($realEstate, ['label' => 'Versicherung', 'type' => 'insurance', 'amount' => 90, 'frequency' => 'quarterly', 'starts_on' => '2026-02-15', 'ends_on' => '2026-09-30', 'recoverable' => true]);
        $this->cost($realEstate, ['label' => 'Verwaltung', 'type' => 'management', 'amount' => 30, 'frequency' => 'monthly']);

        // 2025: owned since June, so no property tax in January.
        $this->assertSame(['own' => 210.0, 'recoverable' => 0.0], RunningCosts::paidIn($realEstate, 2025));
        // Insurance in February, May and August.
        $this->assertSame(['own' => 760.0, 'recoverable' => 270.0], RunningCosts::paidIn($realEstate, 2026));
        $this->assertSame(63.33, RunningCosts::monthlyOwn($realEstate));
    }

    public function test_the_flat_amount_only_counts_without_single_costs(): void
    {
        [$user, $realEstate] = $this->property(['monthly_costs' => 50]);
        $this->assertSame(50.0, RealEstatePlan::summary($realEstate)['monthly']['costs']);

        RunningCosts::adoptFlatAmount($realEstate, $user->id);
        $this->assertSame([50.0, 'monthly', 'own'], [RealEstateCost::sole()->amount, RealEstateCost::sole()->frequency, RealEstateCost::sole()->type]);
        RealEstateCost::sole()->update(['amount' => 80]);
        $this->assertSame(80.0, RealEstatePlan::summary($realEstate->fresh())['monthly']['costs']);
        $this->assertSame(960.0, RealEstateTax::forYear($realEstate->fresh(), 2026)['rental']['costs']);
    }

    public function test_costs_the_tenants_pay_are_deducted_once_rent_with_advance_payments_is_received(): void
    {
        [, $realEstate] = $this->property(['monthly_rent' => 800]);
        $this->cost($realEstate, ['recoverable' => true]);
        $this->cost($realEstate, ['type' => 'bank', 'label' => 'Konto', 'amount' => 60]);
        $this->assertSame([60.0, 0.0], [($tax = RealEstateTax::forYear($realEstate, 2026)['rental'])['costs'], $tax['costs_recoverable']]);

        $this->tenant($realEstate, 'EG')->payments()->create(['month' => '2026-01-01', 'amount' => 900, 'paid_on' => '2026-01-03']);
        $this->assertSame([460.0, 400.0], [($tax = RealEstateTax::forYear($realEstate->fresh(), 2026)['rental'])['costs'], $tax['costs_recoverable']]);
    }

    public function test_the_check_asks_once_who_pays_when_the_letting_starts(): void
    {
        [$user, $realEstate] = $this->property();
        $tax = $this->cost($realEstate);
        $loan = $this->cost($realEstate, ['type' => 'bank', 'label' => 'Konto']);
        $power = $this->cost($realEstate, ['type' => 'other', 'label' => 'Baustrom', 'frequency' => 'monthly', 'starts_on' => '2026-01-01']);
        $this->assertCount(0, RunningCosts::toCheck($realEstate));

        $this->tenant($realEstate, 'EG', ['move_in_on' => '2027-02-01']);
        $this->assertCount(3, RunningCosts::toCheck($realEstate));

        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])
            ->assertSee('Wer zahlt ab der Vermietung?')
            ->call('decide', $tax->id, 'recoverable')->call('decide', $loan->id, 'own')->call('decide', $power->id, 'ends')
            ->assertDontSee('Wer zahlt ab der Vermietung?');

        $this->assertSame('2027-02-01', $tax->refresh()->recoverable_from->toDateString());
        $this->assertFalse($tax->isRecoverableOn(Carbon::parse('2027-01-31')));
        $this->assertSame('2027-01-31', $power->refresh()->ends_on->toDateString());

        // Bank fees never go to the tenants.
        $loan->update(['checked_on' => null]);
        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])->call('decide', $loan->id, 'recoverable')->assertStatus(422);

        // New costs are entered knowingly.
        RunningCosts::save($realEstate, ['type' => 'garden', 'label' => 'Garten', 'amount' => 10, 'frequency' => 'monthly', 'recoverable' => false], $user->id);
        $this->assertCount(1, RunningCosts::toCheck($realEstate->fresh()));
    }

    public function test_the_cost_form_reads_german_numbers_and_keeps_own_costs_with_the_owner(): void
    {
        [, $realEstate] = $this->property();
        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])
            ->call('newCost')->set('cost.type', 'management')->set('cost.amount', '1.234,50')->set('cost.recoverable', '1')->call('saveCost')->assertHasNoErrors()
            ->call('newCost')->set('cost.amount', '')->call('saveCost')->assertHasErrors('cost.amount')
            ->set('cost.amount', '1.200')->set('cost.starts_on', '2026-05-01')->set('cost.ends_on', '2026-04-01')->call('saveCost')->assertHasErrors('cost.ends_on');
        $cost = RealEstateCost::sole();
        $this->assertSame([1234.5, 'Hausverwaltung', false], [$cost->amount, $cost->label, $cost->recoverable]);

        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])->call('editCost', $cost->id)->call('deleteCost')->assertDispatched('toast');
        $this->assertSame(0, RealEstateCost::count());
    }

    public function test_a_fixed_repair_counts_for_the_tax_but_not_in_the_budget(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => '2018-01-01']);
        $before = RealEstatePlan::summary($realEstate->fresh())['expected_total'];

        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])
            ->set('section', 'repairs')->call('newRepair')->set('repair.title', 'Wasserhahn tropft')->call('saveRepair')->assertHasNoErrors()->assertSee('Wasserhahn tropft')
            ->call('startDone', 'repair', RealEstateRepair::sole()->id)->set('done.amount', '238,00')->set('done.labor_amount', '300')->call('saveDone')->assertHasErrors('done.labor_amount')
            ->set('done.labor_amount', '100')->set('done.contractor', 'Sanitär Beispiel')->call('saveDone')->assertHasNoErrors();

        $repair = RealEstateRepair::sole();
        $this->assertSame(['done', '2026-12-10', 238.0, 100.0, 'repair'], [$repair->status, $repair->done_on->toDateString(), $repair->invoice->amount, $repair->invoice->labor_amount, $repair->invoice->upkeep]);
        $realEstate = $realEstate->fresh();
        $this->assertSame($before, RealEstatePlan::summary($realEstate)['expected_total']);
        $this->assertSame(238.0, RealEstateTax::forYear($realEstate, 2026)['rental']['maintenance']);
        $this->assertSame(238.0, RunningCosts::summary($realEstate, 2026)['repairs']);

        // Finishing it again after reopening does not book the amount twice.
        $repair->update(['status' => 'ordered']);
        Upkeep::finishRepair($repair, ['done_on' => '2026-12-09', 'amount' => 238], null);
        $this->assertSame(1, RealEstateInvoice::count());
    }

    public function test_done_maintenance_is_due_again_at_the_end_of_the_month_and_leaves_the_15_percent_rule_alone(): void
    {
        [$user, $realEstate, $household] = $this->property(['purchase_date' => '2026-01-01', 'purchase_price' => 100000]);
        $row = $realEstate->maintenances()->create(['title' => 'Heizungswartung', 'interval_months' => 12, 'due_on' => '2026-12-31']);
        $this->assertNotContains('Heizungswartung', array_column(Upkeep::suggestions($realEstate), 'title'));

        $event = collect(RealEstateLink::events($user, $household->id, today(), today()->addMonth()))->firstWhere('kind', 'maintenance');
        $this->assertSame(['2026-12-31', false], [$event['date'], $event['overdue']]);
        $this->assertStringContainsString('Fällig: Heizungswartung', $event['title']);

        Upkeep::finishMaintenance($row, ['done_on' => '2026-12-05', 'amount' => 90000], $user->id);
        Upkeep::finishMaintenance($row, ['done_on' => '2026-11-05'], $user->id);
        $this->assertSame(['2027-12-31', ['2026-12-05', '2026-11-05']], [$row->refresh()->due_on->toDateString(), $row->done_dates]);
        $this->assertFalse(RealEstateTax::forYear($realEstate->fresh(), 2026)['capitalized']);

        // What does not come back every year still counts.
        $row->update(['interval_months' => 36]);
        $this->assertTrue(RealEstateTax::forYear($realEstate->fresh(), 2026)['capitalized']);
    }

    public function test_readings_have_to_fit_between_their_neighbours(): void
    {
        [, $realEstate] = $this->property();
        $meter = $this->meter($realEstate, null, 'water', ['2025-12-31' => 100, '2026-12-01' => 180]);
        Metering::read($meter, '2026-12-01', 181.5);
        $this->assertSame(181.5, $meter->readings()->get()->last()->value);

        foreach ([['2026-12-05', 170], ['2026-06-01', 200]] as [$day, $value]) {
            try {
                Metering::read($meter, $day, $value);
                $this->fail('The reading does not fit.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('value', $exception->errors());
            }
        }

        Volt::test('real-estate.costs', ['realEstateId' => $realEstate->id])->set('section', 'meters')->call('openMeter', $meter->id)
            ->set('reading.value', '12,345')->call('saveReading')->assertHasErrors('reading.value')->assertSet('reading.value', '12,345')
            ->set('reading.value', '190,25')->call('saveReading')->assertHasNoErrors();
        $this->assertSame(190.25, $meter->readings()->get()->last()->value);
    }

    public function test_an_exchanged_meter_adds_up_and_a_missing_reading_is_noticed(): void
    {
        [, $realEstate] = $this->property();
        $start = Carbon::parse('2026-01-01');
        $end = Carbon::parse('2026-12-31');
        $used = fn (): ?array => Metering::used($realEstate->meters()->with('readings')->get(), $start, $end);
        $this->meter($realEstate, null, 'water', ['2026-01-01' => 500, '2026-06-30' => 540]);
        $this->assertNull($used());

        $this->meter($realEstate, null, 'water', ['2026-07-01' => 0, '2026-12-31' => 35]);
        $this->assertSame(['value' => 75.0, 'estimated' => false], $used());

        // A second meter in the same flat that was read only once.
        $this->meter($realEstate, null, 'water', ['2026-01-01' => 10]);
        $this->assertNull($used());
    }

    public function test_costs_are_split_by_consumption_also_when_tenants_change(): void
    {
        [, $realEstate] = $this->property();
        $first = $this->tenant($realEstate, 'EG', ['move_out_on' => '2026-06-30']);
        $next = $this->tenant($realEstate, 'EG', ['name' => 'Neu', 'move_in_on' => '2026-07-01']);
        $upstairs = $this->tenant($realEstate, 'OG');
        $this->meter($realEstate, $first->unit_id, 'water', ['2026-01-01' => 0, '2026-06-30' => 60, '2026-07-01' => 60, '2026-12-31' => 70]);
        $this->meter($realEstate, $upstairs->unit_id, 'water', ['2026-01-01' => 100, '2026-12-31' => 130]);
        $statement = $this->statement($realEstate, [['type' => 'water', 'label' => 'Wasser', 'amount' => 1000, 'key' => 'consumption', 'meter' => 'water', 'consumption_share' => 100]]);

        $result = RentalAccounting::utilityStatement($statement);
        $rows = collect($result['tenants'])->keyBy(fn (array $row) => $row['tenant']->id);
        $this->assertSame([600.0, 100.0, 300.0], [$rows[$first->id]['costs'], $rows[$next->id]['costs'], $rows[$upstairs->id]['costs']]);
        $this->assertSame([[], 0.0], [$result['warnings'], $result['landlord']]);

        // Without readings upstairs the living area decides, and the page says why.
        $realEstate->meters()->where('unit_id', $upstairs->unit_id)->get()->each->delete();
        $result = RentalAccounting::utilityStatement($statement->fresh());
        $this->assertSame('area', $result['tenants'][0]['lines'][0]['key']);
        $this->assertStringContainsString('Zählerstände fehlen (OG)', $result['warnings'][0]);
    }

    public function test_the_co2_steps_follow_the_law(): void
    {
        $percent = fn (float $emissions, int $days = 365, array $more = []) => Co2Split::calculate($more + ['costs' => 100, 'emissions' => $emissions], 100, $days)['landlord_percent'];
        // kg per m² at the borders of the annex to §§ 5 to 7.
        $steps = ['11.9' => 0, '12' => 10, '16.9' => 10, '17' => 20, '22' => 30, '27' => 40, '32' => 50, '37' => 60, '42' => 70, '47' => 80, '51.9' => 80, '52' => 95];

        foreach ($steps as $specific => $expected) {
            $this->assertSame((float) $expected, $percent((float) $specific * 100), $specific.' kg');
        }

        // Rounded to one decimal, half a year with half the limits, and § 9 and § 8.
        $this->assertSame(10.0, $percent(1195.1));
        $this->assertSame(10.0, $percent(605, 182));
        $this->assertSame([47.5, 0.0, 50.0], [$percent(5200, 365, ['restriction' => 'one']), $percent(5200, 365, ['restriction' => 'both']), $percent(0, 365, ['residential' => false])]);
        $this->assertNull(Co2Split::calculate(['costs' => 100, 'emissions' => 0], 100, 365));
    }

    public function test_heating_is_split_by_use_and_area_and_the_landlord_bears_part_of_the_co2_costs(): void
    {
        [, $realEstate] = $this->property();
        $down = $this->tenant($realEstate, 'EG');
        $up = $this->tenant($realEstate, 'OG');
        $this->meter($realEstate, $down->unit_id, 'heat', ['2026-01-01' => 0, '2026-12-31' => 3000]);
        $this->meter($realEstate, $up->unit_id, 'heat', ['2026-01-01' => 0, '2026-12-31' => 1000]);
        $heating = ['type' => 'heating', 'label' => 'Heizung', 'amount' => 2000, 'key' => 'consumption', 'meter' => 'heat', 'consumption_share' => 70, 'labor' => 200, 'labor_kind' => 'craftsman'];
        $statement = $this->statement($realEstate, [$heating]);
        $this->assertStringContainsString('CO₂-Kosten der Heizung fehlen', RentalAccounting::utilityStatement($statement)['warnings'][0]);

        // 5,000 kg on 200 m² are 25 kg: the landlord bears 30 %.
        $statement->update(['co2' => ['none' => false, 'costs' => 300, 'emissions' => 5000, 'residential' => true, 'restriction' => 'none']]);
        $result = RentalAccounting::utilityStatement($statement->fresh());
        $rows = collect($result['tenants'])->keyBy(fn (array $row) => $row['tenant']->id);
        // 70 % × ¾ + 30 % × ½ = 67.5 %
        $this->assertSame([1350.0, -60.75, 1289.25], [$rows[$down->id]['lines'][0]['amount'], $rows[$down->id]['lines'][1]['amount'], $rows[$down->id]['costs']]);
        $this->assertSame([141.75, 135.0], [$rows[$down->id]['co2'], $rows[$down->id]['labor']['craftsman']]);
        $this->assertSame([90.0, [], 4], [$result['landlord'], $result['warnings'], $result['co2']['step']]);
        $this->assertSame(108.0, $rows[$down->id]['suggested_advance']);

        $this->get(route('real-estate.utility-statement', [$statement, $down]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('real-estate.labor-certificate', [$statement, $down]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('real-estate.tenant', ['tenant' => $down->id, 'advance' => 108]))->assertOk()->assertSee('108,00');
    }

    public function test_a_sent_statement_keeps_its_result(): void
    {
        [, $realEstate] = $this->property();
        $tenant = $this->tenant($realEstate, 'EG');
        $meter = $this->meter($realEstate, $tenant->unit_id, 'water', ['2026-01-01' => 0, '2026-12-05' => 50]);
        $this->statement($realEstate, [['type' => 'water', 'label' => 'Wasser', 'amount' => 500, 'key' => 'consumption', 'meter' => 'water', 'consumption_share' => 100]]);
        $page = Volt::test('real-estate.rental', ['realEstateId' => $realEstate->id])->set('section', 'utilities')->call('markStatementSent');
        $sent = RentalAccounting::utilityStatement(RealEstateUtilityStatement::sole());
        $this->assertEquals([500, 500], [$sent['tenants'][0]['costs'], $sent['total']]);

        $meter->delete();
        $tenant->update(['utilities_advance' => 10]);
        $after = RentalAccounting::utilityStatement(RealEstateUtilityStatement::sole());
        $this->assertEquals($sent['tenants'][0]['lines'], $after['tenants'][0]['lines']);
        $this->assertEquals($sent['tenants'][0]['advances'], $after['tenants'][0]['advances']);
        $this->assertTrue($after['tenants'][0]['tenant']->is($tenant));

        $page->call('markStatementSent');
        $this->assertSame([null, null], [RealEstateUtilityStatement::sole()->sent_on, RealEstateUtilityStatement::sole()->sent_result]);
    }

    public function test_a_new_statement_starts_with_the_running_costs(): void
    {
        [, $realEstate] = $this->property();
        $this->tenant($realEstate, 'EG');
        $this->cost($realEstate, ['recoverable' => true, 'recoverable_from' => '2025-07-01']);
        $this->cost($realEstate, ['type' => 'insurance', 'label' => 'Gebäude', 'amount' => 50, 'frequency' => 'monthly', 'recoverable' => true, 'starts_on' => '2026-03-01']);
        $this->cost($realEstate, ['type' => 'bank', 'label' => 'Konto']);

        $page = Volt::test('real-estate.rental', ['realEstateId' => $realEstate->id])->set('section', 'utilities')->set('year', 2026)
            ->assertSet('statement.costs.0.label', 'Gebäude')->assertSet('statement.costs.0.amount', '500,00')->assertSet('statement.costs.1.amount', '400,00')->assertCount('statement.costs', 2)
            ->set('statement.costs.0.amount', '1,00')->call('addCost', 'heating')->call('takeRunningCosts')->assertSet('statement.costs.0.amount', '500,00')->assertCount('statement.costs', 3)
            ->set('statement.costs.2.amount', '100')->set('statement.costs.2.labor', '200')->call('saveStatement')->assertHasErrors('statement.costs.2.labor');
        $page->set('statement.costs.2.labor', '20')->set('statement.co2.none', true)->call('saveStatement')->assertHasNoErrors()->assertSee('Bescheinigung § 35a');
        $statement = RealEstateUtilityStatement::sole();
        $this->assertEquals([20, 'craftsman', 70, true], [$statement->costs[2]['labor'], $statement->costs[2]['labor_kind'], $statement->costs[2]['consumption_share'], $statement->co2['none']]);
    }

    public function test_the_app_gets_and_changes_everything(): void
    {
        [$user, $realEstate] = $this->property(['monthly_costs' => 40]);
        $tenant = $this->tenant($realEstate, 'EG');
        $headers = $this->headersFor($user);
        $base = '/api/v1/real-estate/'.$realEstate->id;

        $this->getJson($base.'/costs', $headers)->assertOk()->assertJsonPath('data.flat_amount', 40)->assertJsonPath('data.units.0.name', 'EG');
        $this->postJson($base.'/costs/adopt', [], $headers)->assertCreated()->assertJsonPath('data.costs.0.amount', 40);
        $id = $this->postJson($base.'/costs', ['type' => 'property_tax', 'label' => 'Grundsteuer', 'amount' => 300, 'frequency' => 'yearly', 'recoverable' => true], $headers)->assertCreated()->json('data.costs.1.id');
        $this->putJson($base.'/costs/'.$id, ['type' => 'property_tax', 'label' => 'Grundsteuer', 'amount' => 360, 'frequency' => 'yearly', 'recoverable' => true], $headers)->assertOk()->assertJsonPath('data.summary.monthly_recoverable', 30);

        $repair = $this->postJson($base.'/repairs', ['title' => 'Fenster klemmt', 'status' => 'reported', 'reported_on' => '2026-12-01', 'unit_id' => $tenant->unit_id], $headers)->assertCreated()->json('data.repairs.0.id');
        $this->postJson($base."/repairs/{$repair}/done", ['done_on' => '2026-12-08', 'amount' => 120], $headers)->assertOk()->assertJsonPath('data.repairs.0.invoice.amount', 120)->assertJsonPath('data.summary.repairs', 120);
        $this->postJson($base."/repairs/{$repair}/reopen", [], $headers)->assertOk()->assertJsonPath('data.repairs.0.status', 'ordered');

        $service = $this->postJson($base.'/maintenance', ['title' => 'Rauchmelder prüfen', 'interval_months' => 12, 'due_on' => '2026-12-31'], $headers)->assertCreated()->json('data.maintenance.0.id');
        $this->postJson($base."/maintenance/{$service}/done", ['done_on' => '2026-12-09'], $headers)->assertOk()->assertJsonPath('data.maintenance.0.due_on', '2027-12-31');

        $meter = $this->postJson($base.'/meters', ['name' => 'Kaltwasser', 'kind' => 'water', 'unit_id' => $tenant->unit_id], $headers)->assertCreated()->json('data.meters.0.id');
        $this->postJson($base."/meters/{$meter}/readings", ['read_on' => '2026-01-01', 'value' => 10], $headers)->assertCreated();
        $reading = $this->postJson($base."/meters/{$meter}/readings", ['read_on' => '2026-12-09', 'value' => 60.5], $headers)->assertCreated()->assertJsonPath('data.meters.0.used', 50.5)->json('data.meters.0.readings.0.id');
        $this->postJson($base."/meters/{$meter}/readings", ['read_on' => '2026-12-10', 'value' => 5], $headers)->assertStatus(422)->assertJsonValidationErrors('value');
        $this->deleteJson($base."/meters/{$meter}/readings/{$reading}", [], $headers)->assertOk()->assertJsonStructure(['data' => ['undo']]);
        $this->deleteJson($base.'/costs/'.$id, [], $headers)->assertOk();

        // Another property's records are out of reach, and so is the page for strangers.
        $other = RealEstate::factory()->for($realEstate->household)->create(['created_by' => $user->id]);
        $this->deleteJson('/api/v1/real-estate/'.$other->id.'/meters/'.$meter, [], $headers)->assertNotFound();
        $this->putJson('/api/v1/real-estate/'.$other->id.'/maintenance/'.$service, ['title' => 'x', 'interval_months' => 1, 'due_on' => '2026-12-31'], $headers)->assertNotFound();
        $this->postJson('/api/v1/real-estate/'.$other->id.'/repairs', ['title' => 'x', 'status' => 'reported', 'reported_on' => '2026-12-01', 'unit_id' => $tenant->unit_id], $headers)->assertStatus(422);
        [$stranger] = $this->memberWithHousehold();
        $this->getJson($base.'/costs', $this->headersFor($stranger))->assertNotFound();
    }

    public function test_an_older_app_keeps_co2_and_labour_costs_of_a_statement(): void
    {
        [$user, $realEstate] = $this->property();
        $tenant = $this->tenant($realEstate, 'EG');
        $headers = $this->headersFor($user);
        $base = '/api/v1/real-estate/'.$realEstate->id.'/utility';
        $row = ['type' => 'heating', 'label' => 'Heizung', 'amount' => 1000, 'key' => 'area'];
        $body = ['year' => 2026, 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'total_area' => 200];
        $this->putJson($base, $body + ['costs' => [$row + ['labor' => 100, 'labor_kind' => 'craftsman']], 'co2' => ['costs' => 50, 'emissions' => 6000, 'residential' => true, 'restriction' => 'none']], $headers)
            ->assertOk()->assertJsonPath('data.result.co2.landlord_percent', 40)->assertJsonPath('data.result.tenants.0.labor.craftsman', 50);
        $this->putJson($base, $body + ['costs' => [['amount' => 1200] + $row]], $headers)->assertOk()->assertJsonPath('data.costs.0.labor', 100)->assertJsonPath('data.co2.costs', 50)->assertJsonPath('data.costs.0.amount', 1200);
        $this->get($base."/2026/tenants/{$tenant->id}/labor-pdf", $headers)->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_deleting_the_property_takes_everything_along(): void
    {
        [, $realEstate] = $this->property();
        $this->cost($realEstate);
        $realEstate->repairs()->create(['title' => 'x', 'reported_on' => today()]);
        $realEstate->maintenances()->create(['title' => 'x', 'due_on' => today()]);
        $this->meter($realEstate, null, 'gas', ['2026-01-01' => 1]);
        $realEstate->delete();
        $this->assertSame([0, 0, 0, 0], [RealEstateCost::count(), RealEstateRepair::count(), RealEstateMaintenance::count(), RealEstateMeter::count()]);
    }
}
