<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\RealEstate\AnnexV;
use App\Support\RealEstate\BuildingParts;
use App\Support\RealEstate\Deposits;
use App\Support\RealEstate\EstateTasks;
use App\Support\RealEstate\ProfitabilityAnalysis;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\UtilityStatements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateLettingToolsTest extends TestCase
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
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + ['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'construction_year' => 1980, 'living_area' => 100]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function tenant(RealEstate $house, array $with = []): RealEstateTenant
    {
        return RealEstateTenant::factory()->create($with + ['real_estate_id' => $house->id, 'name' => 'Anna Alt', 'move_in_on' => '2024-01-01', 'move_out_on' => null, 'cold_rent' => 1000, 'utilities_advance' => 200, 'deposit' => 0]);
    }

    public function test_the_garage_part_of_the_rent_gets_its_own_line(): void
    {
        $house = $this->house();
        $tenant = $this->tenant($house, ['garage_rent' => 60]);
        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => '2026-05-01', 'amount' => 1200, 'paid_on' => '2026-05-03']);
        // Half of the month's rent: half of each part.
        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => '2026-06-01', 'amount' => 600, 'paid_on' => '2026-06-03']);

        $values = AnnexV::values($house->fresh(), 2026, RealEstateTax::forYear($house->fresh(), 2026)['rental']);
        $this->assertSame([1410.0, 300.0, 90.0], [$values['rent'], $values['utilities'], $values['garages']]);

        $this->actingAs($this->user);
        Volt::test('real-estate.rental', ['realEstateId' => $house->id])->call('editTenant', $tenant->id)->assertSet('tenant.garage_rent', '60')
            ->set('tenant.garage_rent', '1.200')->call('saveTenant')->assertHasErrors('tenant.garage_rent')
            ->set('tenant.garage_rent', '75,50')->set('tenant.deposit_account', 'Sparbuch')->call('saveTenant')->assertHasNoErrors();
        $this->assertSame([75.5, 'Sparbuch'], [$tenant->refresh()->garage_rent, $tenant->deposit_account]);
    }

    public function test_the_landlord_is_entered_once(): void
    {
        $house = $this->house();
        $second = $this->house(['name' => 'Seeblick']);
        [$partner] = [$this->addMemberTo($this->household)];
        $foreign = $this->house(['name' => 'Haus der Partnerin', 'created_by' => $partner->id]);
        $this->actingAs($this->user);

        Volt::test('real-estate.rental', ['realEstateId' => $house->id])->set('landlord.landlord_name', 'Alex Muster')->set('landlord.landlord_iban', 'de02 1203 0000 0000 2020 51')
            ->call('saveLandlord')->assertHasNoErrors();
        $this->assertNull($second->fresh()->landlord_name);

        Volt::test('real-estate.rental', ['realEstateId' => $house->id])->set('landlordEverywhere', true)->call('saveLandlord')->assertSee('auch für 1 weiteres Objekt');
        $this->assertSame(['Alex Muster', 'DE02120300000000202051', null], [$second->fresh()->landlord_name, $second->fresh()->landlord_iban, $foreign->fresh()->landlord_name]);
        $this->assertSame('Alex Muster', $this->house(['name' => 'Neu'])->landlord_name);
    }

    public function test_all_deposits_stand_in_one_list(): void
    {
        $house = $this->house();
        $missing = $this->tenant($house, ['name' => 'Fehlt', 'deposit' => 3000]);
        $this->tenant($house, ['name' => 'Da', 'deposit' => 2000, 'deposit_paid_on' => '2024-01-05']);
        $gone = $this->tenant($house, ['name' => 'Ausgezogen', 'deposit' => 1500, 'deposit_paid_on' => '2020-01-05', 'move_in_on' => '2020-01-01', 'move_out_on' => '2026-03-31']);
        $this->tenant($house, ['name' => 'Ohne', 'deposit' => 0]);

        $all = Deposits::all($this->user, $this->household->id);
        $this->assertSame([['Ausgezogen', 'settle'], ['Fehlt', 'missing'], ['Da', 'held']], array_map(fn (array $row): array => [$row['tenant'], $row['status']], $all['rows']));
        $this->assertSame([3500.0, 3000.0], [$all['held'], $all['open']]);

        $this->actingAs($this->user);
        Volt::test('real-estate.deposits')->assertSee('3.500,00 €')->call('edit', $missing->id)->set('form.deposit_paid_on', '2027-01-01')->call('save')->assertHasErrors('form.deposit_paid_on')
            ->set('form.deposit_paid_on', '2026-06-01')->set('form.deposit_account', 'Tagesgeld')->call('save')->assertHasNoErrors()->assertSee('Tagesgeld');
        $gone->depositSettlement()->create(['settled_on' => '2026-05-01', 'deposit' => 1500, 'interest' => 10, 'deductions' => [], 'retained' => 0, 'paid_out_on' => '2026-05-02']);
        $last = collect(Deposits::all($this->user, $this->household->id)['rows'])->last();
        $this->assertSame(['Ausgezogen', 'settled', 1510.0], [$last['tenant'], $last['status'], (float) $last['paid_back']]);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('real-estate.deposits')->call('edit', $missing->id)->assertStatus(404);
    }

    public function test_the_statement_leads_through_five_steps_and_names_what_is_not_allowed(): void
    {
        $cost = fn (string $type, string $label, float $amount = 100): array => ['type' => $type, 'label' => $label, 'amount' => $amount, 'key' => 'area'];
        $hints = implode("\n", UtilityStatements::hints([$cost('cable', 'Kabelfernsehen'), $cost('other', 'Hausverwaltung'), $cost('other', 'Reparatur Dach'), $cost('water', 'Wasser'), $cost('cable', 'Leer', 0)], Carbon::parse('2025-01-01')));
        $this->assertStringContainsString('seit dem 1. Juli 2024 nicht mehr', $hints);
        $this->assertStringContainsString('Hausverwaltung: Das ist Verwaltung', $hints);
        $this->assertStringContainsString('Reparatur Dach: Reparaturen', $hints);
        $this->assertStringNotContainsString('Wasser', $hints);
        $this->assertStringNotContainsString('Leer', $hints);
        $this->assertStringContainsString('nur bis zum 30. Juni 2024', UtilityStatements::hints([$cost('cable', 'Kabel')], Carbon::parse('2024-01-01'))[0]);

        $house = $this->house();
        $this->tenant($house);
        $done = fn (): array => array_column(UtilityStatements::steps($house->utilityStatements()->where('year', 2025)->first()), 'done');
        $this->assertSame([false, false, false, false, false], $done());
        $statement = UtilityStatements::save($house, 2025, ['period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'costs' => [$cost('water', 'Wasser'), $cost('heating', 'Heizung')]]);
        $this->assertSame([true, true, false, false, false], $done());
        $statement->update(['co2' => ['none' => true]]);
        $this->assertSame([true, true, true, true, false], $done());
        UtilityStatements::toggleSent($statement->fresh());
        $this->assertSame([true, true, true, true, true], $done());

        $this->actingAs($this->user);
        Volt::test('real-estate.rental', ['realEstateId' => $house->id])->set('section', 'utilities')->assertSee('Ergebnis prüfen');
    }

    public function test_building_parts_tell_when_they_are_due_and_what_to_put_aside(): void
    {
        $house = $this->house();
        $this->actingAs($this->user);

        Volt::test('real-estate.parts', ['realEstateId' => $house->id])
            ->call('add', 'heating')->assertSet('part.lifetime', '20')->assertSet('part.built_year', '1980')
            ->set('part.built_year', '2008')->set('part.cost', '24.000')->call('save')->assertHasNoErrors()
            ->call('add', 'roof')->set('part.built_year', '3000')->call('save')->assertHasErrors('part.built_year')
            ->set('part.built_year', '2006')->set('part.cost', '60.000,00')->call('save')->assertHasNoErrors()->assertSee('1.167 €');
        $house->costs()->create(['type' => 'reserve', 'label' => 'Rücklage', 'amount' => 200, 'frequency' => 'monthly', 'starts_on' => '2026-01-01']);

        // 24,000 € in two years, 60,000 € in thirty years.
        $overview = BuildingParts::overview($house);
        $this->assertSame([2028, 2056], array_column($overview['parts'], 'due_year'));
        $this->assertSame([1000.0, 166.67, 1166.67, 200.0, 966.67], [$overview['parts'][0]['monthly'], $overview['parts'][1]['monthly'], $overview['monthly'], $overview['reserve'], $overview['missing']]);
        $this->assertContains('part-'.$overview['parts'][0]['id'], array_column(EstateTasks::of($house->fresh()), 'key'));
        $this->assertNotContains('part-'.$overview['parts'][1]['id'], array_column(EstateTasks::of($house->fresh()), 'key'));
    }

    public function test_the_calculator_shows_what_happens_if_things_turn_out_differently(): void
    {
        $in = ProfitabilityAnalysis::defaults();
        $rows = collect(ProfitabilityAnalysis::sensitivity($in))->keyBy('key');
        $base = ProfitabilityAnalysis::calculate($in);
        // One percent more on the loan, less the tax saved on it.
        $this->assertEqualsWithDelta(-$base['loan'] * 0.01 * 0.58 / 12, $rows['interest_up']['monthly_change'], 0.02);
        $this->assertGreaterThan(0, $rows['interest_down']['monthly_change']);
        $this->assertSame([0.0, true], [$rows['value']['monthly_change'], $rows['value']['irr'] < $rows['base']['irr']]);

        $this->actingAs($this->user)->get(route('real-estate.analysis'))->assertOk()->assertSee('Was, wenn es anders kommt?');
    }

    public function test_the_app_uses_the_same_tools(): void
    {
        $house = $this->house();
        $tenant = $this->tenant($house, ['deposit' => 1000, 'garage_rent' => 50]);
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $base = '/api/v1/real-estate/'.$house->id;

        $this->putJson('/api/v1/real-estate/deposits/'.$tenant->id, ['deposit_paid_on' => '2026-01-01', 'deposit_account' => 'Sparbuch'], $headers)->assertOk()->assertJsonPath('data.held', 1000);
        $this->putJson("$base/landlord", ['landlord_name' => 'Alex', 'landlord_iban' => 'falsch'], $headers)->assertUnprocessable();
        $this->putJson("$base/landlord", ['landlord_name' => 'Alex', 'landlord_iban' => ''], $headers)->assertOk()->assertJsonPath('data.others', 0);
        $part = $this->postJson("$base/parts", ['name' => 'Dach', 'built_year' => 2000, 'lifetime' => 50, 'cost' => 30000], $headers)->assertCreated()->json('data.parts.parts.0.id');
        $this->deleteJson("$base/parts/$part", [], $headers)->assertOk()->assertJsonPath('data.parts.parts', []);
        $this->getJson("$base/utility?year=2025", $headers)->assertOk()->assertJsonCount(5, 'data.steps');
        // An older app does not know the garage and leaves it as it is.
        $this->putJson("$base/tenants/$tenant->id", ['name' => 'Anna Alt', 'move_in_on' => '2024-01-01', 'cold_rent' => 1100], $headers)->assertOk();
        $this->assertSame([50.0, 'Sparbuch', '2026-01-01'], [$tenant->refresh()->garage_rent, $tenant->deposit_account, $tenant->deposit_paid_on->toDateString()]);
    }
}
