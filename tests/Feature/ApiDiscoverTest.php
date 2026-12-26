<?php

namespace Tests\Feature;

use App\Jobs\LoadTripPlaces;
use App\Models\Portfolio;
use App\Models\PortfolioPosition;
use App\Models\PriceAlert;
use App\Models\Security;
use App\Models\SecurityPrice;
use App\Models\Trip;
use App\Models\TripPlace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API: discovering places of a trip, and trying out the strategy of the portfolio.
 */
class ApiDiscoverTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_places_of_a_trip_are_found_and_planned(): void
    {
        Queue::fake();
        Http::fake([
            '*/api/rest_v1/page/summary/*' => Http::response(['title' => 'Rom', 'extract' => 'Hauptstadt', 'thumbnail' => ['source' => 'https://upload.example/rom.jpg'], 'content_urls' => ['desktop' => ['page' => 'https://de.wikipedia.org/wiki/Rom']]]),
            '*' => Http::response(['features' => []]),
        ]);
        [$user, $household] = $this->memberWithHousehold();
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'destination' => 'Rom', 'places_loaded_at' => null]);
        $sight = TripPlace::factory()->create(['trip_id' => $trip->id, 'name' => 'Kolosseum', 'info' => ['wikipedia' => 'de:Kolosseum', 'opening_hours' => '09:00-19:00']]);
        $food = TripPlace::factory()->create(['trip_id' => $trip->id, 'name' => 'Da Enzo', 'kind' => 'food', 'category' => 'restaurant', 'info' => ['cuisine' => 'italian', 'image' => 'https://example.org/enzo.jpg']]);
        $headers = $this->headersFor($user);
        $path = "/api/v1/trips/{$trip->id}/discover";

        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.category', 'tips')->assertJsonPath('data.loading', true)->assertJsonCount(2, 'data.places')
            ->assertJsonPath('data.places.0.name', 'Kolosseum')->assertJsonPath('data.places.0.picture', true)->assertJsonPath('data.places.0.image', null)->assertJsonPath('data.places.0.planned', false);
        Queue::assertPushed(LoadTripPlaces::class, 1);
        $this->getJson("{$path}?category=restaurants", $headers)->assertOk()->assertJsonCount(1, 'data.places')->assertJsonPath('data.places.0.cuisine', 'Italian')->assertJsonPath('data.places.0.image', 'https://example.org/enzo.jpg')->assertJsonPath('data.categories.2.count', 1);
        $this->getJson("{$path}?category=kaputt", $headers)->assertStatus(422);
        $this->getJson("{$path}/about", $headers)->assertOk()->assertJsonPath('data.extract', 'Hauptstadt');
        $this->getJson("{$path}/{$sight->id}/picture", $headers)->assertOk()->assertJsonPath('data.url', 'https://upload.example/rom.jpg');
        $this->getJson("{$path}/search?q=enzo", $headers)->assertOk()->assertJsonPath('data.places.0.id', $food->id)->assertJsonPath('data.found', []);

        $this->postJson("{$path}/plan", ['place_id' => $sight->id, 'day' => '2027-05-01'], $headers)->assertCreated();
        $this->postJson("{$path}/plan", ['name' => 'Eisdiele', 'lat' => 41.9, 'lng' => 12.5, 'kind' => 'food'], $headers)->assertCreated();
        $this->postJson("{$path}/plan", ['name' => 'Ohne Ort'], $headers)->assertStatus(422);
        $this->assertSame([['Kolosseum', '2027-05-01'], ['Eisdiele', null]], $trip->stops()->reorder('id')->get()->map(fn ($stop) => [$stop->title, $stop->day?->toDateString()])->all());
        $this->getJson($path, $headers)->assertJsonPath('data.places.0.planned', true);

        $this->postJson("{$path}/{$sight->id}/visited", [], $headers)->assertOk()->assertJsonPath('data.visited', true);
        $this->getJson("{$path}?category=sights", $headers)->assertJsonCount(0, 'data.places')->assertJsonPath('data.visited_count', 1);
        $this->getJson("{$path}?category=sights&visited=1", $headers)->assertJsonCount(1, 'data.places')->assertJsonPath('data.places.0.visited', true);

        $this->postJson("{$path}/load", ['south' => 41.8, 'west' => 12.4, 'north' => 42.0, 'east' => 12.6], $headers)->assertOk();
        $this->assertEquals([41.8, 12.4, 42.0, 12.6], $trip->refresh()->map_area);
        $this->postJson("{$path}/load", ['south' => 42.0, 'west' => 12.4, 'north' => 41.0, 'east' => 12.6], $headers)->assertStatus(422);

        [$stranger] = $this->memberWithHousehold();
        $strange = $this->headersFor($stranger);
        $this->getJson($path, $strange)->assertNotFound();
        $this->postJson("{$path}/plan", ['place_id' => $sight->id], $strange)->assertNotFound();
        $this->getJson("{$path}/{$sight->id}/picture", $strange)->assertNotFound();
    }

    public function test_the_strategy_is_tried_out_and_gain_alerts_are_set(): void
    {
        [$user] = $this->memberWithHousehold();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Depot']);
        $position = PortfolioPosition::create(['portfolio_id' => $portfolio->id, 'symbol' => 'SAP.DE', 'name' => 'SAP', 'quantity' => 10, 'avg_buy_price' => 100, 'currency' => 'EUR', 'manual' => true]);
        Security::create(['symbol' => 'SAP.DE', 'name' => 'SAP']);

        foreach (range(0, 59) as $day) {
            SecurityPrice::create(['symbol' => 'SAP.DE', 'date' => now()->subDays(60 - $day)->toDateString(), 'close' => $day < 20 ? 100 : 80 + $day]);
        }

        $headers = $this->headersFor($user);
        $this->postJson('/api/v1/recommendations/backtest', ['threshold' => 10, 'drop_days' => 10, 'hold_days' => 5], $headers)->assertOk()->assertJsonPath('data.symbols', 1)->assertJsonPath('data.signals', 0);
        $this->postJson('/api/v1/recommendations/backtest', ['threshold' => 0, 'drop_days' => 10, 'hold_days' => 5], $headers)->assertStatus(422);
        $this->postJson('/api/v1/recommendations/refresh', [], $headers)->assertOk()->assertJsonStructure(['data' => ['count']]);

        $path = "/api/v1/positions/{$position->id}/gain-alerts";
        $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('data.created', count(PriceAlert::GAIN_STEPS));
        $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('data.created', 0);
        $this->assertSame([105.0, 110.0, 120.0, 130.0], PriceAlert::where('user_id', $user->id)->orderBy('target_price')->pluck('target_price')->all());

        [$stranger] = $this->memberWithHousehold();
        $this->postJson($path, [], $this->headersFor($stranger))->assertNotFound();
    }
}
