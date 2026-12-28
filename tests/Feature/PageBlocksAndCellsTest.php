<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\ExternalLink;
use App\Models\Household;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\Addons;
use App\Support\InsertableLists;
use App\Support\NoteMarkdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Meals, calendar and devices in pages, coloured cells, the column of documents and moving the timeline
 * from the app.
 */
class PageBlocksAndCellsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private function html(User $user, Household $household, string $body): string
    {
        return NoteMarkdown::toHtml(Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Seite', 'visibility' => 'shared', 'content' => ['body' => $body]]), $user);
    }

    public function test_the_meal_plan_and_a_chosen_period_stand_in_a_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        $this->actingAs($user);

        foreach ([['Lasagne', 0, 'shared'], ['Geheimessen', 1, 'private'], ['Pizza', 7, 'shared']] as [$title, $days, $visibility]) {
            MealPlan::create(['household_id' => $household->id, 'created_by' => $partner->id, 'visibility' => $visibility, 'date' => today()->addDays($days), 'meal_type' => 'dinner', 'title' => $title]);
        }

        $html = $this->html($user, $household, ':::embed {type="meals"} :::');
        $this->assertStringContainsString('Lasagne', $html);
        $this->assertStringNotContainsString('Geheimessen', $html);
        $this->assertStringNotContainsString('Pizza', $html);
        $this->assertStringContainsString('Nächste 7 Tage', $this->html($user, $household, ':::embed {type="calendar" scope="7"} :::'));
        $this->assertSame(':::embed {type="calendar" scope="7"} :::', InsertableLists::markdown($user, $household->id, 'calendar:7', true));
        $this->assertSame(':::embed {type="meals"} :::', InsertableLists::markdown($user, $household->id, 'meals:week', true));
    }

    public function test_a_light_is_switched_in_a_page_but_a_lock_is_not(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->forceFill(['addons' => [Addons::SMART_HOME => true]])->save();
        $this->actingAs($user);
        Http::fake(['*/api/services/*' => Http::response([]), '*/api/states/*' => Http::response(['state' => 'on', 'attributes' => []])]);
        $connection = SmartHomeConnection::create(['household_id' => $household->id, 'type' => 'homeassistant', 'name' => 'HA', 'external_url' => 'https://abc.ui.nabu.casa', 'token' => 'x']);
        $device = fn (string $id, string $name): SmartHomeEntity => SmartHomeEntity::create(['household_id' => $household->id, 'smart_home_connection_id' => $connection->id, 'entity_id' => $id, 'name' => $name, 'state' => 'off']);
        [$light, $lock] = [$device('light.flur', 'Flurlicht'), $device('lock.tuer', 'Haustür')];

        $this->assertSame(':::embed {type="device" show="'.$light->id.'"} :::', InsertableLists::markdown($user, $household->id, 'device:'.$light->id, true));
        $this->assertNull(InsertableLists::markdown($user, $household->id, 'device:'.$lock->id, true));
        Volt::test('embeds.device', ['deviceId' => $light->id])->assertSee('Flurlicht')->call('press')->assertDispatched('toast');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/services/'));
        Volt::test('embeds.device', ['deviceId' => $lock->id])->assertDontSee('Haustür')->call('press')->assertStatus(404);
    }

    public function test_a_rule_can_colour_one_cell_only(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create();
        $price = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Preis', 'type' => 'number', 'position' => 1]);
        $entry = new Item(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Teuer', 'visibility' => 'shared']);
        $entry->setPropertyValue($price, 500);
        $entry->save();
        $collection->update(['color_rules' => [['property' => (string) $price->id, 'operator' => 'gt', 'value' => '100', 'color' => 'red']]]);

        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')
            ->assertViewHas('entryColors', [$entry->id => 'red'])->assertViewHas('cellColors', [])
            ->call('setColorRule', 0, 'cell', '1')
            ->assertViewHas('entryColors', [])->assertViewHas('cellColors', [$entry->id.':'.$price->id => 'red'])->assertSeeHtml('e11-cell e11-tint-red');
    }

    public function test_the_column_of_documents_only_says_how_many(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create();
        CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Belege', 'type' => 'documents', 'position' => 1]);
        $entry = Item::create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Herd', 'visibility' => 'shared']);
        ExternalLink::create(['household_id' => $household->id, 'created_by' => $user->id, 'linkable_type' => 'item', 'linkable_id' => $entry->id, 'kind' => ExternalLink::MAIL, 'url' => 'https://mail.example.com/1', 'title' => 'Kaufvertrag streng geheim']);

        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')->assertSee('1 Dokument')->assertDontSee('streng geheim');
    }

    public function test_the_app_moves_the_timeline(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = Collection::factory()->for($household)->create();
        $day = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Tag', 'type' => 'date', 'position' => 1]);
        $after = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Nach', 'type' => 'relation', 'position' => 2]);
        $add = function (string $title, ?Item $before) use ($household, $user, $collection, $day, $after): Item {
            $entry = new Item(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title, 'visibility' => 'shared']);
            $entry->setPropertyValue($day, '2026-03-01');
            $before && $entry->setPropertyValue($after, ['item:'.$before->id]);
            $entry->save();

            return $entry;
        };
        $second = $add('Zwei', $add('Eins', null));

        $this->withToken(ApiToken::issue($user, 'iPhone'))->postJson(route('api.v1.collections.settle', $collection->id), ['waits' => $after->id, 'start' => $day->id])->assertOk()->assertJsonPath('data.moved', 1);
        $this->assertSame('2026-03-02', $second->fresh()->propertyValue($day));
        $this->postJson(route('api.v1.collections.settle', $collection->id), ['waits' => $day->id, 'start' => $day->id])->assertStatus(422);
    }
}
