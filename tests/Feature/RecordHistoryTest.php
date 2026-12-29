<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Contact;
use App\Models\HealthProfile;
use App\Models\Household;
use App\Models\Item;
use App\Models\RecordVersion;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Support\RecordHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * What was overwritten or emptied can be brought back for 30 days.
 */
class RecordHistoryTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function person(): Contact
    {
        return Contact::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'visibility' => 'shared', 'name' => 'Oma', 'phone' => '0123', 'birthday' => '1950-01-02', 'notes' => null, 'address' => null]);
    }

    public function test_changed_and_emptied_fields_come_back_and_that_can_be_undone(): void
    {
        $person = $this->person();
        $person->update(['phone' => null, 'birthday' => '1951-01-02', 'notes' => 'Neu', 'address' => 'Weg 1']);

        $version = RecordVersion::sole();
        $this->assertEqualsCanonicalizing(['phone', 'birthday'], array_keys($version->fields), 'Only where something stood before.');
        Volt::test('trash.index')->set('view', 'changed')->assertSee('Oma')->assertSee('0123')->assertSee('02.01.1950')->call('bringBack', $version->id);

        $person->refresh();
        $this->assertSame(['0123', '1950-01-02', 'Neu'], [$person->phone, $person->birthday?->toDateString(), $person->notes]);
        $this->assertSame(['birthday'], array_keys(RecordVersion::sole()->fields));
    }

    public function test_going_on_editing_keeps_what_stood_there_before_but_a_loss_is_noted(): void
    {
        $person = $this->person();
        $person->update(['phone' => '1']);
        $person->update(['phone' => '12', 'name' => 'Omi']);
        $this->assertEquals(['phone' => '0123', 'name' => 'Oma'], RecordVersion::sole()->fields);

        $person->update(['phone' => null]);
        $this->assertSame('12', RecordVersion::latest('id')->firstOrFail()->fields['phone']);
        $this->travel(11)->minutes();
        $person->update(['name' => 'Großmutter', 'last_contact_on' => today()]);
        $this->assertEquals(['name' => 'Omi'], RecordVersion::latest('id')->firstOrFail()->fields);
    }

    public function test_the_columns_and_the_text_of_an_entry_come_back(): void
    {
        $table = Collection::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id]);
        [$text, $date] = [CollectionProperty::create(['collection_id' => $table->id, 'name' => 'Anbieter', 'type' => 'text', 'position' => 1]), CollectionProperty::create(['collection_id' => $table->id, 'name' => 'Ende', 'type' => 'date', 'position' => 2])];
        $entry = Item::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'collection_id' => $table->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Strom', 'content' => ['body' => 'Alt', 'x' => 1], 'properties' => [$text->id => 'Stadtwerke', $date->id => '2030-01-02', $date->id.':time' => '10:00']]);

        $entry->update(['content' => ['body' => '', 'x' => 2], 'properties' => [$text->id => 'Anderer', $date->id => '2031-01-02']]);
        $version = RecordVersion::sole();
        $this->assertSame(['Text', 'Anbieter', 'Ende'], array_column(RecordHistory::describe($version), 'label'));
        $this->assertSame('Stadtwerke', RecordHistory::describe($version)[1]['before']);

        $this->assertTrue(RecordHistory::restore($version));
        $entry->refresh();
        $this->assertEquals(['body' => 'Alt', 'x' => 2], $entry->content);
        $this->assertEquals([$text->id => 'Stadtwerke', $date->id => '2030-01-02', $date->id.':time' => '10:00'], $entry->properties);

        RecordVersion::query()->delete();
        $entry->update(['done' => true, 'properties' => [$text->id => 'x']]);
        $this->assertSame(0, RecordVersion::count(), 'Ticking off is no loss.');
    }

    public function test_the_household_sees_shared_things_and_health_stays_closed(): void
    {
        $this->person()->update(['phone' => '9']);
        $stop = TripStop::factory()->create(['trip_id' => Trip::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'visibility' => 'shared'])->id, 'title' => 'Forum']);
        $stop->update(['title' => 'Kolosseum']);
        $profile = HealthProfile::factory()->create(['user_id' => $this->user->id, 'allergies' => 'Nüsse']);
        $profile->update(['allergies' => null]);
        $this->assertCount(3, RecordHistory::of($this->user)->get());
        $this->assertSame('Nüsse', RecordHistory::describe(RecordVersion::where('kind', 'HealthProfile')->sole())[0]['before']);

        $other = $this->addMemberTo($this->household);
        $this->assertEqualsCanonicalizing(['Contact', 'TripStop'], RecordHistory::of($other)->pluck('kind')->all());
        [$stranger] = $this->memberWithHousehold();
        $this->assertCount(0, RecordHistory::of($stranger)->get());

        config(['security.require_vault' => true]);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $this->getJson('/api/v1/trash/versions')->assertOk()->assertDontSee('HealthProfile')->assertDontSee('sse"');
    }

    public function test_the_app_brings_values_back_and_old_ones_are_cleared_away(): void
    {
        $person = $this->person();
        $person->update(['phone' => '9']);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $id = $this->getJson('/api/v1/trash/versions')->assertOk()->assertJsonPath('data.0.fields.0.before', '0123')->json('data.0.id');
        $this->postJson("/api/v1/trash/versions/{$id}/restore")->assertOk();
        $this->assertSame('0123', $person->refresh()->phone);

        $this->travel(31)->days();
        $this->artisan('trash:prune')->assertSuccessful();
        $this->assertSame(0, RecordVersion::count());
    }
}
