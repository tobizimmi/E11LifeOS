<?php

namespace Tests\Feature;

use App\Models\SmartHomeConnection;
use App\Models\SmartHomeDashboard;
use App\Models\SmartHomeEntity;
use App\Models\SmartHomeReading;
use App\Models\User;
use App\Support\SmartHome\EntityStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Dashboards in the app: widgets, sliders, history, conditions, camera pictures and the overview.
 */
class ApiSmartHomeBoardTest extends TestCase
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

    public function test_a_dashboard_carries_everything_its_cards_show(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $household->setAddon('smart_home', true);
        $owner->forceFill(['weather_latitude' => 52.5, 'weather_longitude' => 13.4])->save();
        $connection = SmartHomeConnection::create(['household_id' => $household->id, 'type' => 'homeassistant', 'name' => 'HA', 'url' => 'https://ha.example.com', 'token' => 'geheim']);
        $entity = fn (string $id, string $name, ?string $state, array $attributes = []): SmartHomeEntity => SmartHomeEntity::create(['household_id' => $household->id, 'smart_home_connection_id' => $connection->id, 'entity_id' => $id, 'name' => $name, 'state' => $state, 'ha_attributes' => $attributes]);
        $light = $entity('light.sofa', 'Sofa', 'off', ['brightness' => 128]);
        $sensor = $entity('sensor.temp', 'Temperatur', '20.5');
        $camera = $entity('camera.tor', 'Tor', 'idle');
        $entity('scene.kino', 'Kino', null);
        $board = SmartHomeDashboard::factory()->create(['household_id' => $household->id, 'created_by' => $owner->id]);
        $board->cards()->create(['smart_home_entity_id' => $light->id, 'display' => 'slider', 'position' => 1]);
        $history = $board->cards()->create(['smart_home_entity_id' => $sensor->id, 'display' => 'history', 'position' => 2]);

        foreach (['weather', 'agenda', 'scenes'] as $index => $kind) {
            $board->cards()->create(['kind' => $kind, 'position' => 3 + $index]);
        }

        SmartHomeReading::create(['household_id' => $household->id, 'metric' => 'ha:sensor.temp', 'value' => 19.5, 'recorded_at' => now()->subHours(2)]);
        SmartHomeReading::create(['household_id' => $household->id, 'metric' => 'ha:sensor.temp', 'value' => 18, 'recorded_at' => now()->subHours(30)]);
        Http::fake([
            'api.open-meteo.com/*' => Http::response(['daily' => ['weather_code' => [0], 'temperature_2m_max' => [21.4], 'temperature_2m_min' => [9.6], 'precipitation_probability_max' => [10]]]),
            'ha.example.com/api/camera_proxy/camera.tor' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $headers = $this->headersFor($owner);
        $url = "/api/v1/smart-home/dashboards/{$board->id}";

        $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('data.cards.0.device.slider.value', 50)
            ->assertJsonCount(1, 'data.cards.1.history')
            ->assertJsonPath('data.cards.1.visible', true)
            ->assertJsonPath('data.weather.max', 21)
            ->assertJsonPath('data.agenda', [])
            ->assertJsonPath('data.scenes.0.name', 'Kino')
            ->assertJsonPath('data.scenes.0.runnable', true)
            ->assertJsonPath('data.on_overview', false);

        // Options: longer history, shown only while the light is on.
        $this->putJson("/api/v1/smart-home/cards/{$history->id}", ['options' => ['hours' => 48, 'when_entity' => 'light.sofa', 'when_state' => 'on']], $headers)->assertOk();
        $this->putJson("/api/v1/smart-home/cards/{$history->id}", ['options' => ['hours' => 5]], $headers)->assertUnprocessable();
        $this->getJson($url, $headers)->assertJsonCount(2, 'data.cards.1.history')->assertJsonPath('data.cards.1.visible', false)->assertJsonPath('data.cards.1.options.hours', 48);
        EntityStates::remember($connection, 'light.sofa', 'on');
        $this->getJson($url, $headers)->assertJsonPath('data.cards.1.visible', true);

        $this->putJson($url.'/overview', ['on' => true], $headers)->assertOk();
        $this->assertSame($board->id, $owner->fresh()->nav_preferences['board']);
        $this->getJson($url, $headers)->assertJsonPath('data.on_overview', true);
        $this->putJson($url.'/overview', ['on' => false], $headers)->assertOk();
        $this->assertNull($owner->fresh()->nav_preferences['board']);

        $this->get("/api/v1/smart-home/devices/{$camera->id}/camera", $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson("/api/v1/smart-home/devices/{$light->id}/camera", $headers)->assertNotFound();
        [$stranger, $other] = $this->memberWithHousehold();
        $other->setAddon('smart_home', true);
        $strange = $this->headersFor($stranger);
        $this->getJson("/api/v1/smart-home/devices/{$camera->id}/camera", $strange)->assertNotFound();
        $this->putJson($url.'/overview', ['on' => true], $strange)->assertNotFound();
    }
}
