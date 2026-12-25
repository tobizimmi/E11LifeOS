<?php

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\RealEstate;
use App\Models\Security;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeEntity;
use App\Support\Portfolio\Positions;
use App\Support\SmartHome\HomeSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class DetailPagesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_a_security_says_first_what_the_member_owns(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        Http::fake();
        Security::factory()->create(['symbol' => 'SAP.DE', 'name' => 'SAP SE', 'last_price' => 150, 'previous_close' => 148]);
        Volt::test('portfolio.security', ['symbol' => 'SAP.DE'])->assertOk()->assertDontSee('Du besitzt');

        $portfolio = Portfolio::factory()->for($user)->create();
        PortfolioTransaction::factory()->create(['portfolio_id' => $portfolio->id, 'quantity' => 10, 'price' => 100, 'fees' => 0]);
        Positions::recalculate($portfolio);

        Volt::test('portfolio.security', ['symbol' => 'SAP.DE'])->assertSee('Du besitzt 10 Stück im Wert von 1.500,00 € (+500,00 €, +50,00 %).');
    }

    public function test_a_property_says_whether_the_financing_holds(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $property = RealEstate::factory()->create(['household_id' => $household->id, 'purchase_price' => 300000]);

        Volt::test('real-estate.show', ['realEstate' => $property->id])->assertSee('Finanzierungslücke von')->assertDontSee('Nächste Termine');
        $property->loans()->create(['lender' => 'Bank', 'amount' => 900000, 'interest_rate' => 3, 'repayment_rate' => 2]);
        Volt::test('real-estate.show', ['realEstate' => $property->id])->assertSee('Die Finanzierung reicht');
    }

    public function test_the_home_is_summed_up_and_all_lights_go_off_at_once(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $connection = SmartHomeConnection::create(['household_id' => $household->id, 'type' => 'homeassistant', 'name' => 'HA', 'external_url' => 'https://ha.example.com', 'token' => 't']);

        foreach ([['light.flur', 'Flur', 'on', []], ['light.bad', 'Bad', 'on', []], ['light.keller', 'Keller', 'off', []], ['switch.server', 'Server', 'on', []], ['binary_sensor.fenster', 'Fenster Bad', 'on', ['device_class' => 'window']]] as [$id, $name, $state, $attributes]) {
            SmartHomeEntity::create(['household_id' => $household->id, 'smart_home_connection_id' => $connection->id, 'entity_id' => $id, 'name' => $name, 'state' => $state, 'ha_attributes' => $attributes]);
        }

        $home = HomeSummary::of(SmartHomeEntity::all()->toBase());
        $this->assertSame(['2 Lichter sind an', 'Offen: Fenster Bad', 'bad'], [$home['headline'], $home['sentence'], $home['tone']]);

        Http::fake(['ha.example.com/api/states/*' => fn (Request $request) => Http::response(['entity_id' => basename($request->url()), 'state' => 'off', 'attributes' => []]), 'ha.example.com/*' => Http::response([])]);
        Volt::test('smart-home.index')->call('lightsOff')->assertSee('Alle Lichter sind aus');
        $this->assertSame('on', SmartHomeEntity::where('entity_id', 'switch.server')->value('state'));
    }
}
