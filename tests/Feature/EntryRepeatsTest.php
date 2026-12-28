<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\EntryRepeats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Templates that new entries begin with and that add their entry by themselves.
 */
class EntryRepeatsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, Household, Collection, CollectionProperty, CollectionProperty, string}
     */
    private function meters(): array
    {
        $this->travelTo('2026-01-30 10:00:00');
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Zähler']);
        $day = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Ablesen', 'type' => 'date', 'position' => 1]);
        $until = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Melden bis', 'type' => 'date', 'position' => 2]);
        $entry = new Item(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Strom ablesen', 'visibility' => 'shared', 'content' => ['body' => 'Im Keller']]);
        $entry->setPropertyValue($day, '2025-12-01');
        $entry->setPropertyValue($until, '2025-12-06');
        $entry->save();
        EntryCopies::saveTemplate($collection, $entry, 'Strom');

        return [$user, $household, $collection, $day, $until, EntryCopies::templates($collection)[0]['id']];
    }

    public function test_an_entry_comes_every_month_on_its_day(): void
    {
        [, , $collection, $day, $until, $id] = $this->meters();
        Volt::test('collections.show', ['collection' => $collection->id])->call('repeatTemplate', $id, 'monthly', '2026-01-31');
        $this->assertSame(0, EntryRepeats::run());
        $this->travelTo('2026-01-31 00:20:00');

        $this->assertSame([1, 0], [EntryRepeats::run(), EntryRepeats::run()]);
        $entry = Item::where('collection_id', $collection->id)->latest('id')->firstOrFail();
        $this->assertSame(['Strom ablesen', '2026-01-31', '2026-02-05', 'Im Keller'], [$entry->title, $entry->propertyValue($day), $entry->propertyValue($until), $entry->body()]);

        // The 31st stays the anchor after a short month, and what was missed comes once.
        $this->travelTo('2026-02-28 01:00:00');
        $this->assertSame(1, EntryRepeats::run());
        $this->assertSame('2026-03-31', EntryCopies::templates($collection->fresh())[0]['next']);
        $this->travelTo('2026-07-02 01:00:00');
        $this->assertSame([1, 0], [EntryRepeats::run(), EntryRepeats::run()]);
        $this->assertSame('2026-07-31', EntryCopies::templates($collection->fresh())[0]['next']);
    }

    public function test_nothing_comes_for_somebody_who_left(): void
    {
        [$user, $household, $collection, , , $id] = $this->meters();
        EntryRepeats::set($collection, $id, 'daily', null, $user);
        HouseholdMember::where('household_id', $household->id)->where('user_id', $user->id)->delete();
        $this->travel(1)->days();

        $this->assertSame(0, EntryRepeats::run());
    }

    public function test_new_entries_begin_with_the_usual_template(): void
    {
        [, , $collection, , , $id] = $this->meters();

        Volt::test('collections.show', ['collection' => $collection->id])->call('newEntry')->assertSet('form.title', '')
            ->call('toggleStandardTemplate', $id)->call('newEntry')->assertSet('form.title', 'Strom ablesen')
            ->call('newEntry', null, null, true)->assertSet('form.title', '')
            ->call('repeatTemplate', $id, 'hourly')->assertStatus(422);
    }

    public function test_a_template_saved_again_keeps_repeating(): void
    {
        [$user, , $collection, , , $id] = $this->meters();
        EntryRepeats::set($collection, $id, 'weekly', null, $user);
        EntryCopies::saveTemplate($collection, Item::where('title', 'Strom ablesen')->firstOrFail(), 'Strom');

        $templates = EntryCopies::templates($collection->fresh());
        $this->assertCount(1, $templates);
        $this->assertSame([$id, 'weekly'], [$templates[0]['id'], $templates[0]['repeat']]);
    }

    public function test_the_app_sets_both(): void
    {
        [$user, , $collection, , , $id] = $this->meters();
        $this->app['auth']->forgetGuards();
        $path = route('api.v1.collections.entry-templates.update', [$collection->id, $id]);

        $this->withToken(ApiToken::issue($user, 'iPhone'))->putJson($path, ['standard' => true, 'repeat' => 'yearly', 'from' => '2026-05-01'])->assertOk()
            ->assertJsonPath('data.entry_templates.0.standard', true)->assertJsonPath('data.entry_templates.0.next', '2026-05-01');
        $this->putJson($path, ['repeat' => null])->assertOk()->assertJsonPath('data.entry_templates.0.repeat', '')->assertJsonPath('data.entry_templates.0.standard', true);
    }
}
