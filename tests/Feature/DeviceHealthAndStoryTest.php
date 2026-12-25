<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\Automation\AutomationEngine;
use App\Support\Automation\RunStory;
use App\Support\SmartHome\DeviceHealth;
use App\Support\SmartHome\DeviceStory;
use App\Support\Today\Decisions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class DeviceHealthAndStoryTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-10-05 10:00'));
    }

    private function connection(int $householdId): SmartHomeConnection
    {
        return SmartHomeConnection::create(['household_id' => $householdId, 'type' => 'homeassistant', 'name' => 'HA', 'external_url' => 'https://ha.example.com', 'token' => 't']);
    }

    private function device(SmartHomeConnection $connection, string $entityId, string $name, string $state = 'off', bool $favorite = false): SmartHomeEntity
    {
        return SmartHomeEntity::create(['household_id' => $connection->household_id, 'smart_home_connection_id' => $connection->id, 'entity_id' => $entityId, 'name' => $name, 'state' => $state, 'state_changed_at' => now(), 'favorite' => $favorite]);
    }

    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
    }

    public function test_silent_devices_and_empty_batteries_are_reported_once_and_can_be_muted(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $member = $this->addMemberTo($household);
        $this->device($this->connection($household->id), 'binary_sensor.haustuer', 'Haustür');
        $battery = 9;
        Http::fake(['ha.example.com/api/states' => function () use (&$battery) {
            return Http::response([
                ['entity_id' => 'binary_sensor.haustuer', 'state' => 'unavailable', 'attributes' => []],
                ['entity_id' => 'sensor.melder_batterie', 'state' => (string) $battery, 'attributes' => ['friendly_name' => 'Rauchmelder', 'device_class' => 'battery', 'unit_of_measurement' => '%']],
                ['entity_id' => 'light.gast', 'state' => 'unavailable', 'attributes' => ['friendly_name' => 'Nicht ausgewählt']],
            ]);
        }]);

        $this->artisan('smart-home:devices')->assertSuccessful();
        $this->assertCount(0, DeviceHealth::findings($household->id)); // Just gone silent: wait and see.

        $this->travel(3)->hours();
        $this->artisan('smart-home:devices');
        $this->artisan('smart-home:devices');
        $this->assertSame(['binary_sensor.haustuer'], DeviceHealth::findings($household->id)->pluck('entity_id')->all());
        $this->assertSame([1, 0], [$owner->notifications()->count(), $member->notifications()->count()]);

        $this->travel(1)->days();
        $battery = 20; // Still low: it counts as changed only well above the limit.
        $this->artisan('smart-home:devices');
        $this->assertSame(['Haustür', 'Rauchmelder'], DeviceHealth::findings($household->id)->pluck('name')->sort()->values()->all());
        $this->assertSame(2, $owner->notifications()->count());
        $this->assertContains('devices', array_column(Decisions::for($owner, $household->id)['entries'], 'key'));
        $this->assertNotContains('devices', array_column(Decisions::for($member, $household->id)['entries'], 'key'));

        $this->actingAs($owner);
        Volt::test('smart-home.index')->assertSee('2 Geräte brauchen dich')->call('muteDevice', 'binary_sensor.haustuer')->assertSee('1 Gerät braucht dich');
        $battery = 100;
        $this->artisan('smart-home:devices');
        $this->assertCount(0, DeviceHealth::findings($household->id));

        $this->actingAs($member);
        Volt::test('smart-home.index')->call('muteDevice', 'sensor.melder_batterie')->assertForbidden();
    }

    public function test_a_run_is_told_in_everyday_words(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $connection = $this->connection($household->id);
        $light = $this->device($connection, 'light.flur', 'Flurlicht');
        $this->device($connection, 'binary_sensor.haustuer', 'Haustür', 'on');
        Http::fake(['ha.example.com/*' => Http::response([])]);
        $automation = Automation::factory()->create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'Licht beim Heimkommen', 'cooldown_minutes' => 1,
            'trigger' => ['type' => 'entity', 'entity_id' => 'binary_sensor.haustuer', 'operator' => 'eq', 'value' => 'on'],
            'conditions' => [['type' => 'entity', 'entity_id' => 'light.flur', 'operator' => 'eq', 'value' => 'off']],
            'actions' => [['type' => 'ha_service', 'service' => 'light.turn_on', 'entity_id' => 'light.flur', 'data' => '']]]);
        $engine = app(AutomationEngine::class);
        $teller = RunStory::forHousehold($household->id);

        $story = $teller->tell($engine->run($automation, 'binary_sensor.haustuer = on · beginnt'));
        $this->assertSame(['Lief wie geplant', 'Haustür ist an'], [$story['verdict'], $story['trigger']]);
        $this->assertSame([['ok' => true, 'text' => 'Flurlicht ist aus']], $story['checks']);
        $this->assertSame([['ok' => true, 'text' => 'Flurlicht: einschalten']], $story['results']);

        // The device knows what switched it.
        $light->forceFill(['state' => 'on', 'state_changed_at' => now()])->save();
        cache()->flush();
        $told = DeviceStory::for($light);
        $this->assertSame('Geschaltet von der Automation „Licht beim Heimkommen“', $told['cause']);
        $this->assertSame([], $told['blocked']);

        $this->travel(10)->minutes();
        $engine->run($automation->fresh(), 'binary_sensor.haustuer = on');
        $this->assertSame('Lief nicht, weil das nicht zutraf: Flurlicht ist aus', DeviceStory::for($light)['blocked'][0]['verdict']);

        // Switched by a member afterwards, then by somebody else.
        $light->forceFill(['state_changed_at' => now(), 'switched_at' => now(), 'switched_by' => $user->id])->save();
        $this->assertStringContainsString($user->name, DeviceStory::for($light->fresh())['cause']);
        $this->travel(1)->hours();
        $light->forceFill(['state_changed_at' => now()])->save();
        $this->assertStringContainsString('Nicht von dieser App geschaltet', DeviceStory::for($light->fresh())['cause']);

        $this->actingAs($user);
        Volt::test('smart-home.index')->call('openStory', $light->id)->assertSee('Nicht von dieser App geschaltet')->assertSee('Was nicht passiert ist');
        Volt::test('automations.index')->set('logFor', $automation->id)->assertSee('Flurlicht: einschalten')->assertDontSee('binary_sensor.haustuer = on');
        $this->getJson("/api/v1/smart-home/devices/{$light->id}/story", ['Authorization' => 'Bearer '.$this->tokenFor($user)])->assertOk()->assertJsonPath('data.automations', 1);
    }

    public function test_old_runs_without_marked_conditions_are_understood(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $automation = Automation::factory()->create(['household_id' => $household->id, 'user_id' => $user->id]);
        $run = AutomationRun::create(['automation_id' => $automation->id, 'reason' => 'Zeit 07:00', 'status' => 'skipped', 'log' => [['ok' => true, 'message' => 'Bedingung nicht erfüllt: Urlaub · aus']]]);

        $this->assertSame('Lief nicht, weil das nicht zutraf: Urlaub · aus', RunStory::forHousehold($household->id)->tell($run)['verdict']);
    }

    public function test_the_simple_view_switches_favorites_only(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $connection = $this->connection($household->id);
        $lamp = $this->device($connection, 'light.kinderzimmer', 'Kinderzimmer', favorite: true);
        $other = $this->device($connection, 'switch.server', 'Server');
        $lock = $this->device($connection, 'lock.haustuer', 'Haustür', 'locked', favorite: true);
        Http::fake(['ha.example.com/api/states/light.kinderzimmer' => Http::response(['entity_id' => 'light.kinderzimmer', 'state' => 'on', 'attributes' => []]), 'ha.example.com/*' => Http::response([])]);
        $this->actingAs($owner);

        $this->get(route('smart-home.simple'))->assertOk()->assertSee('Kinderzimmer')->assertDontSee('Server')->assertDontSee('Haustür');
        Volt::test('smart-home.simple')->call('press', $lamp->id)->assertSet('failed', false);
        $this->assertSame(['on', $owner->id], [$lamp->fresh()->state, $lamp->fresh()->switched_by]);
        Volt::test('smart-home.simple')->call('press', $other->id)->assertStatus(404);
        Volt::test('smart-home.simple')->call('press', $lock->id)->assertStatus(404);
    }
}
