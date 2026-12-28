<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionForm;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\PublicForms;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The form for people outside (limits, what they may send and see) and the map of a collection.
 */
class CollectionFormAndMapTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, Household, Collection, array<string, CollectionProperty>}
     */
    private function party(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = Collection::factory()->for($household)->create(['name' => 'Gartenfest', 'title_name' => 'Name']);
        $fields = [];

        foreach (['mail' => ['Mail', 'email', null, true], 'food' => ['Essen', 'select', [['id' => 'veg', 'name' => 'Vegetarisch', 'color' => 'green']], false], 'who' => ['Betreuer', 'person', null, false], 'secret' => ['Intern', 'text', null, false], 'place' => ['Wohnort', 'address', null, false]] as $key => [$name, $type, $options, $required]) {
            $fields[$key] = CollectionProperty::create(['collection_id' => $collection->id, 'name' => $name, 'type' => $type, 'options' => $options, 'required' => $required, 'position' => count($fields)]);
        }

        return [$user, $household, $collection, $fields];
    }

    public function test_a_stranger_adds_an_entry_and_sees_nothing_else(): void
    {
        [$user, $household, $collection, $fields] = $this->party();
        Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Oma Erna']);
        $form = PublicForms::save($collection, $user, ['title' => 'Kommst du?', 'fields' => [$fields['mail']->id, $fields['food']->id, $fields['who']->id]]);
        $url = route('collections.form', $form->token);

        $this->get($url)->assertOk()->assertSee('Kommst du?')->assertSee('Vegetarisch')->assertDontSee('Oma Erna')->assertDontSee('Intern')->assertDontSee('Betreuer')->assertDontSee('Gartenfest');

        $this->from($url)->post($url, ['title' => '', 'values' => [$fields['mail']->id => 'keine-mail', $fields['food']->id => 'fisch']])
            ->assertRedirect($url)->assertSessionHasErrors(['title', 'values.'.$fields['mail']->id, 'values.'.$fields['food']->id]);
        $this->post($url, ['title' => 'Kai', 'values' => []])->assertSessionHasErrors('values.'.$fields['mail']->id);

        $this->post($url, ['title' => 'Kai', 'values' => [$fields['mail']->id => 'kai@example.test', $fields['food']->id => 'veg', $fields['who']->id => $user->id, $fields['secret']->id => 'untergeschoben'], 'household_id' => 99, 'created_by' => 99])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Danke');

        $entry = Item::where('title', 'Kai')->sole();
        $this->assertSame([$household->id, $collection->id, $user->id], [$entry->household_id, $entry->collection_id, $entry->created_by]);
        $this->assertSame('kai@example.test', $entry->propertyValue($fields['mail']));
        $this->assertSame('veg', $entry->propertyValue($fields['food']));
        $this->assertNull($entry->propertyValue($fields['secret']));
        $this->assertNull($entry->propertyValue($fields['who']));

        // A program that fills everything.
        $this->post($url, ['title' => 'Bot', 'values' => [$fields['mail']->id => 'bot@example.test'], 'website' => 'https://spam.test'])->assertRedirect($url);
        $this->assertFalse(Item::where('title', 'Bot')->exists());
    }

    public function test_the_form_ends_by_date_limit_protection_and_when_switched_off(): void
    {
        [$user, , $collection, $fields] = $this->party();
        $form = PublicForms::save($collection, $user, ['days' => 7, 'max_entries' => 10, 'fields' => []]);
        $url = route('collections.form', $form->token);

        CollectionForm::whereKey($form->id)->update(['received' => 9]);
        $this->post($url, ['title' => 'Letzter'])->assertRedirect($url);
        $this->get($url)->assertOk();
        $this->get($url)->assertNotFound()->assertSee('geschlossen');
        $this->post($url, ['title' => 'Zu spät'])->assertNotFound();
        $this->assertFalse(PublicForms::submit($form->fresh(), ['title' => 'Gleichzeitig']));
        $this->assertSame(1, Item::where('collection_id', $collection->id)->count());

        CollectionForm::whereKey($form->id)->update(['received' => 0]);
        $this->get($url)->assertOk();
        $collection->update(['protected' => true]);
        $this->get($url)->assertNotFound();
        $collection->update(['protected' => false]);
        $this->travel(8)->days();
        $this->get($url)->assertNotFound();
        $this->travelBack();

        $this->actingAs($user);
        Volt::test('collections.form-link', ['collectionId' => $collection->id])->assertSee('Offen bis')
            ->set('title', 'Anmeldung')->set('fields', [(string) $fields['mail']->id, (string) $fields['who']->id])->set('limit', 25)->call('save')->call('extend', '90')->assertHasNoErrors()
            ->call('switchOff');
        $this->get($url)->assertNotFound();
        $this->assertSame(0, CollectionForm::count());
    }

    public function test_only_members_who_see_the_collection_set_up_its_form(): void
    {
        [$user, , $collection] = $this->party();
        [$stranger] = $this->memberWithHousehold();

        $this->actingAs($stranger)->withSession([]);
        $this->expectException(ModelNotFoundException::class);
        Volt::test('collections.form-link', ['collectionId' => $collection->id]);
    }

    public function test_addresses_go_to_the_map_service_only_after_switching_the_map_on(): void
    {
        [$user, $household, $collection, $fields] = $this->party();
        $this->actingAs($user);

        foreach (['Anna' => 'Marienplatz 1, München', 'Bernd' => 'Nirgendwo 99', 'Clara' => null] as $title => $address) {
            $entry = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title]);
            $entry->setPropertyValue($fields['place'], $address);
            $entry->save();
        }

        Http::fake(fn ($request) => str_contains(urldecode($request->url()), 'Marienplatz') ? Http::response([['lat' => '48.137', 'lon' => '11.575', 'display_name' => 'Marienplatz, München', 'name' => 'Marienplatz']]) : Http::response([]));

        $map = Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'map')->assertSee('Karte einschalten?')->call('locateNext');
        Http::assertNothingSent();

        $map->call('setMap', true)->assertSee('Suche noch 2 Adressen');

        foreach ([1, 2, 3] as $turn) {
            Cache::forget('entry-map:turn');
            $map->call('locateNext');
        }

        $map->assertDontSee('Suche noch')->assertSee('48.137')->assertSee('1 Adresse wurde nicht gefunden')->assertSee('1 Eintrag ohne Adresse');
        // The service hears the address, never who lives there.
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'Marienplatz') && ! str_contains($request->url(), 'Anna'));

        // Known addresses are not asked for again.
        Http::fake(fn () => $this->fail('Asked again.'));
        $map->call('locateNext')->assertSee('48.137');
    }
}
