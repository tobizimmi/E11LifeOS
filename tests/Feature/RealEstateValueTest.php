<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\RealEstate\EarningsValue;
use App\Support\RealEstate\EstateBankFolder;
use App\Support\RealEstate\EstateExpose;
use App\Support\RealEstate\EstatePhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateValueTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('secure');
        $this->travelTo(Carbon::parse('2026-06-15 12:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2020-01-10', 'equity' => 50000,
            'transfer_tax_rate' => 5, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1986, 'monthly_rent' => 0, 'monthly_costs' => 100, 'tax_rate' => 40, 'living_area' => 100, 'plot_area' => 400,
            'street' => 'Lindenweg 7', 'postal_code' => '44787', 'city' => 'Bochum',
        ]);
    }

    public function test_the_remaining_life_grows_with_modernisation(): void
    {
        // 40 years old: 80 − 40 below the threshold, otherwise the formula; at most 70 % of 80 years.
        $this->assertSame([40, 41, 49, 56], array_map(fn (int $points): int => EarningsValue::remainingLife(1986, $points), [0, 4, 10, 20]));
        $this->assertSame([79, 12, 56], [EarningsValue::remainingLife(2025, 0), EarningsValue::remainingLife(1900, 0), EarningsValue::remainingLife(1900, 20)]);
    }

    public function test_the_value_comes_from_rent_land_and_remaining_life(): void
    {
        $house = $this->house();
        $house->units()->createMany([['name' => 'Haus', 'kind' => 'flat'], ['name' => 'Garage', 'kind' => 'parking', 'target_rent' => 50]]);
        $in = ['market_rent' => 10, 'area' => 100, 'land_price' => 200, 'plot' => 400, 'interest' => 2.5, 'construction_year' => 1986, 'remaining' => null, 'points' => []];
        $result = EarningsValue::of($house->fresh(), $in);

        $this->assertSame([12600.0, 415.0, 1548.0, 252.0, 10385.0], [$result['gross'], $result['admin'], $result['upkeep'], $result['loss'], $result['net']]);
        $this->assertSame([80000.0, 2000.0, 8385.0, 40, 25.1], [$result['land'], $result['land_interest'], $result['building_yield'], $result['remaining'], $result['factor']]);
        $this->assertEqualsWithDelta(8385 * 25.102775 + 80000, $result['value'], 1);
        $this->assertSame(290000.0, $result['rounded']);
        $this->assertNull(EarningsValue::of($house, ['land_price' => null] + $in));
        // Too little rent: only the land is left.
        $this->assertSame(80000.0, EarningsValue::of($house->fresh(), ['market_rent' => 1] + $in)['value']);
    }

    public function test_the_estimate_is_saved_and_taken_over(): void
    {
        $house = $this->house();
        $house->budgetItems()->create(['phase' => 'renovation', 'trade' => 'heating', 'title' => 'Heizung', 'planned_amount' => 1, 'status' => 'done']);
        $this->actingAs($this->user);

        $page = Volt::test('real-estate.earnings', ['realEstateId' => $house->id])->assertSet('form.points.heating', 2)->assertSet('form.plot', '400')
            ->set('form.market_rent', '10,50')->set('form.land_price', 'viel')->call('adopt')->assertHasErrors('form.land_price')
            ->set('form.land_price', '1.200,00')->assertSee('Geschätzter Wert')->call('adopt')->assertHasNoErrors();
        $this->assertSame([10.5, 1200.0], [$house->fresh()->earnings_inputs['market_rent'], (float) $house->fresh()->earnings_inputs['land_price']]);
        $this->assertSame([1, 'estimate'], [$house->valuations()->count(), $house->valuations()->first()->source]);
        $page->assertSet('form.market_rent', '10,50');
    }

    public function test_the_expose_keeps_texts_and_pictures_per_purpose(): void
    {
        $house = $this->house();
        $flat = $house->units()->create(['name' => 'EG links', 'area' => 62, 'rooms' => 3, 'target_rent' => 800]);
        $photo = EstatePhotos::store($house, UploadedFile::fake()->image('a.jpg', 80, 60), ['section' => 'after', 'room' => 'Bad'], $this->user);
        $foreign = EstatePhotos::store($this->house(['name' => 'Anderes']), UploadedFile::fake()->image('b.jpg', 80, 60), ['section' => 'after'], $this->user);
        $this->actingAs($this->user);

        $page = Volt::test('real-estate.expose', ['realEstateId' => $house->id])
            ->assertSet('form.unit_id', $flat->id)->assertSet('form.price', '800')->assertSet('form.deposit', '2400')->assertSee('Art des Energieausweises')
            ->set('form.location', 'Ruhig am Park')->set('form.price', '850,50')->set('form.energy_type', 'demand')->set('form.energy_value', '95,5')->set('form.energy_class', 'C')->set('form.energy_carrier', 'Gas')
            ->assertDontSee('Das fehlt noch')->call('togglePhoto', $photo->id)->call('togglePhoto', $foreign->id)->call('save')->assertHasNoErrors();
        $saved = $house->fresh()->expose['rent'];
        $this->assertSame([850.5, 95.5, [$photo->id]], [(float) $saved['price'], (float) $saved['energy_value'], $saved['photos']]);

        // What is the same everywhere is taken over, the price is not.
        $page->call('choose', 'sale')->assertSet('form.location', 'Ruhig am Park')->assertSet('form.price', '')->assertSee('Kaufpreis')
            ->set('form.contact_email', 'keine')->call('save')->assertHasErrors('form.contact_email');
        $this->assertArrayNotHasKey('sale', $house->fresh()->expose);

        foreach (EstateExpose::PURPOSES as $purpose) {
            $this->assertStringStartsWith('%PDF', $this->get(route('real-estate.expose-pdf', [$house->id, $purpose]))->assertOk()->getContent());
        }

        $this->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'expose']))->assertOk()->assertSee('Zum Vermieten');
        $this->get('/real-estate/'.$house->id.'/expose/other')->assertNotFound();
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger)->get(route('real-estate.expose-pdf', [$house->id, 'rent']))->assertNotFound();
    }

    public function test_the_bank_folder_adds_up_what_is_owned(): void
    {
        $house = $this->house();
        $this->house(['name' => 'Nur angeschaut', 'status' => 'search']);
        $house->valuations()->create(['valued_on' => '2026-01-01', 'value' => 250000, 'source' => 'estimate']);
        $house->loans()->create(['lender' => 'Volksbank', 'amount' => 100000, 'interest_rate' => 3, 'repayment_rate' => 3, 'fixed_years' => 10, 'start_on' => '2026-06-01']);
        RealEstateTenant::factory()->create(['real_estate_id' => $house->id, 'unit' => 'EG', 'name' => 'Anna Alt', 'move_in_on' => '2024-01-01', 'move_out_on' => null, 'cold_rent' => 900, 'utilities_advance' => 100]);

        $data = EstateBankFolder::data($this->user, $this->household->id);
        $this->assertSame(['Lindenhof'], array_column($data['rows'], 'name'));
        $this->assertSame([250000.0, 100000.0, 900.0, 500.0, 300.0], [$data['total']['value'], $data['total']['debt'], $data['total']['rent'], $data['total']['instalments'], $data['total']['left']]);
        $this->assertSame([[null], ['Anna Alt'], null], [array_column($data['rents'], 'tenant'), array_column(EstateBankFolder::data($this->user, $this->household->id, names: true)['rents'], 'tenant'), $data['worth']]);

        // The property that is only looked at does not count as wealth.
        $this->assertSame(150000.0, EstateBankFolder::data($this->user, $this->household->id, worth: true)['worth']['net']);

        $this->actingAs($this->user)->get(route('real-estate.bank'))->assertOk()->assertSee('150.000 €')->assertSee('Gehaltsabrechnungen');
        $this->assertStringStartsWith('%PDF', $this->get(route('real-estate.bank-pdf', ['names' => 1, 'worth' => 1]))->assertOk()->getContent());
    }

    public function test_the_app_reads_and_saves_value_and_expose(): void
    {
        $house = $this->house();
        $base = '/api/v1/real-estate/'.$house->id;
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];

        $this->getJson("$base/value", $headers)->assertOk()->assertJsonPath('data.earnings.result', null);
        $this->putJson("$base/value/earnings", ['market_rent' => 10, 'area' => 100, 'land_price' => 200, 'plot' => 400, 'interest' => 2.5, 'construction_year' => 1986, 'points' => ['roof' => 5]], $headers)->assertUnprocessable();
        $this->putJson("$base/value/earnings", ['market_rent' => 10, 'area' => 100, 'land_price' => 200, 'plot' => 400, 'interest' => 2.5, 'construction_year' => 1986, 'points' => ['roof' => 4]], $headers)->assertOk()->assertJsonPath('data.earnings.inputs.points.roof', 4);
        $id = $this->postJson("$base/valuations", ['valued_on' => '2026-06-01', 'value' => 300000, 'source' => 'estimate'], $headers)->assertCreated()->assertJsonPath('data.value_source', 'valuation')->json('data.valuations.0.id');
        $this->deleteJson("$base/valuations/$id", [], $headers)->assertOk()->assertJsonPath('data.valuations', []);

        $inputs = $this->getJson("$base/expose/sale", $headers)->assertOk()->json('data.inputs');
        $this->putJson("$base/expose/sale", ['headline' => 'Haus mit Garten', 'price' => 320000, 'show_address' => true] + $inputs, $headers)->assertOk()->assertJsonPath('data.inputs.headline', 'Haus mit Garten');
        $this->get("$base/expose/sale/pdf", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/api/v1/real-estate/bank', $headers)->assertOk()->assertJsonCount(1, 'data.rows');
        $this->get('/api/v1/real-estate/bank/pdf', $headers)->assertOk();
    }
}
