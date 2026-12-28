<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\Link;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Collections\LookupResolver;
use App\Support\Links;
use App\Support\NoteMarkdown;
use App\Support\PropertyDisplay;
use App\Support\UndoDelete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * People, trips, vehicles … are linked with pages and tables: in texts, relation columns, lookup columns
 * and cards – always only as far as the viewer may see them.
 */
class LinkTargetsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, Household, Vehicle, Contact}
     */
    private function garage(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $vehicle = Vehicle::create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => 'shared', 'name' => 'Familienkutsche', 'plate' => 'M-AB 123', 'fuel' => 'petrol', 'inspection_due' => '2027-05-01']);
        $contact = Contact::create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => 'private', 'name' => 'Karl Geheim', 'phone' => '089 123456', 'remind_days' => 0]);

        return [$user, $household, $vehicle, $contact];
    }

    private function note(User $user, Household $household, string $body, string $title = 'Werkstatt'): Item
    {
        return Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => $title, 'visibility' => 'shared', 'content' => ['body' => $body]]);
    }

    public function test_links_in_a_page_reach_other_areas_and_show_up_there(): void
    {
        [$user, $household, $vehicle, $contact] = $this->garage();
        $page = $this->note($user, $household, '[🚗 Auto]('.route('links.open', ['vehicle', $vehicle->id]).') und [Direkt](/vehicles/'.$vehicle->id.') und [👤 Karl]('.route('links.open', ['contact', $contact->id]).')');

        $this->assertSame(2, Link::where(['from_type' => 'item', 'from_id' => $page->id])->count());
        $this->get(route('links.open', ['vehicle', $vehicle->id]))->assertRedirect(route('vehicles.show', $vehicle));
        Volt::test('links-panel', ['type' => 'vehicle', 'id' => $vehicle->id])->assertSee('Werkstatt');
        $this->get(route('vehicles.show', $vehicle))->assertOk()->assertSee('Werkstatt');
        $this->get(route('people.index', ['person' => $contact->id]))->assertOk()->assertSee('Werkstatt');

        // The partner sees the page, but nobody else's private contact.
        $partner = $this->addMemberTo($household);
        $this->actingAs($partner);
        $this->get(route('links.open', ['contact', $contact->id]))->assertNotFound();
        Volt::test('links-panel', ['type' => 'item', 'id' => $page->id])->assertSee('Familienkutsche')->assertDontSee('Karl Geheim');
        Volt::test('links-panel', ['type' => 'contact', 'id' => $contact->id])->assertNotFound();
        $this->assertSame([], array_filter(Links::search('Karl', $partner, $household->id), fn (array $node): bool => $node['type'] === 'contact'));
    }

    public function test_deleting_a_record_removes_its_links_and_undo_brings_them_back(): void
    {
        [$user, $household, $vehicle] = $this->garage();
        $page = $this->note($user, $household, 'Text');
        Volt::test('links-panel', ['type' => 'vehicle', 'id' => $vehicle->id])->set('adding', true)->set('query', 'Werk')->assertSee('Werkstatt')->call('link', 'item:'.$page->id);
        $this->assertSame(1, Link::count());

        $token = (string) UndoDelete::delete($user, $vehicle);
        $this->assertSame(0, Link::count());
        UndoDelete::restore($user, $token);
        $this->assertSame(1, Link::count());
    }

    public function test_a_lookup_column_shows_a_value_of_what_is_linked(): void
    {
        [$user, $household, $vehicle, $contact] = $this->garage();
        $collection = Collection::factory()->for($household)->create(['name' => 'Arbeiten']);
        $relation = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Auto', 'type' => 'relation', 'position' => 1]);
        $lookup = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Kennzeichen', 'type' => 'lookup', 'position' => 2]);
        $entry = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Ölwechsel', 'visibility' => 'shared']);

        $show = Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')
            ->call('setRelationTarget', $relation->id, 'vehicle')
            ->call('setLookup', $lookup->id, 'relation', (string) $relation->id)
            ->call('setLookup', $lookup->id, 'field', 'vehicle.plate')
            ->call('updateProperty', $entry->id, $relation->id, ['vehicle:'.$vehicle->id])
            ->assertSee('M-AB 123');
        $this->assertSame(['Familienkutsche'], array_column($show->instance()->linkTargets('', 'vehicle'), 'title'));
        $show->call('setLookup', $lookup->id, 'field', 'contact.phone')->assertStatus(422);
        $this->assertSame([], array_filter(LookupResolver::choices($relation->fresh(), $user, $household->id), fn (string $heading): bool => $heading !== 'Fahrzeug', ARRAY_FILTER_USE_KEY));

        // A value nobody but its owner may see stays with them.
        $relation->update(['options' => null]);
        $lookup->update(['options' => ['relation' => $relation->id, 'field' => 'contact.phone']]);
        $entry = $entry->fresh();
        $entry->setPropertyValue($relation, ['contact:'.$contact->id]);
        $entry->save();
        $entry->setRelation('collection', $collection->load('properties'));
        $this->assertSame('089 123456', PropertyDisplay::format($lookup, $entry)['text'] ?? null);
        $this->actingAs($this->addMemberTo($household));
        $this->assertNull(PropertyDisplay::format($lookup->fresh(), $entry));
        auth()->logout();
        $this->assertNull(PropertyDisplay::format($lookup->fresh(), $entry));
    }

    public function test_a_lookup_reads_the_field_of_another_collection(): void
    {
        [$user, $household] = $this->garage();
        $authors = Collection::factory()->for($household)->create(['name' => 'Autoren']);
        $country = CollectionProperty::create(['collection_id' => $authors->id, 'name' => 'Land', 'type' => 'select', 'options' => [['id' => 'de', 'name' => 'Deutschland', 'color' => 'gray']], 'position' => 1]);
        $author = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $authors->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Ende']);
        $author->setPropertyValue($country, 'de');
        $author->save();

        $books = Collection::factory()->for($household)->create(['name' => 'Bücher']);
        $relation = CollectionProperty::create(['collection_id' => $books->id, 'name' => 'Autor', 'type' => 'relation', 'options' => ['target' => 'collection:'.$authors->id], 'position' => 1]);
        $lookup = CollectionProperty::create(['collection_id' => $books->id, 'name' => 'Herkunft', 'type' => 'lookup', 'options' => ['relation' => $relation->id, 'field' => 'entry:Land'], 'position' => 2]);
        $book = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $books->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Momo']);
        $book->setPropertyValue($relation, ['item:'.$author->id]);
        $book->save();

        $this->assertSame(['Autoren' => ['entry:Land' => 'Land']], LookupResolver::choices($relation, $user, $household->id));
        Volt::test('collections.show', ['collection' => $books->id])->set('viewMode', 'table')->assertSee('Deutschland')->set('sort', (string) $lookup->id)->assertSee('Momo');
        $this->assertTrue($lookup->isComputed());
    }

    public function test_at_finds_everything_and_sets_a_reminder(): void
    {
        [$user, $household, $vehicle] = $this->garage();
        $trip = Trip::create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => 'shared', 'title' => 'Familienurlaub', 'destination' => 'Rom', 'starts_on' => now()->addDays(3), 'ends_on' => now()->addDays(9), 'currency' => 'EUR', 'travelers' => 2]);
        $page = $this->note($user, $household, 'Text', 'Packliste für morgen');
        $editor = Volt::test('pages.index', ['item' => $page->id])->call('edit', $page->id);

        $this->assertEqualsCanonicalizing(['Familienkutsche', 'Familienurlaub'], array_column($editor->instance()->atTargets('Famil'), 'title'));
        $this->assertTrue($editor->instance()->atTargets($user->name)[0]['member']);
        $tomorrow = now()->addDay()->toDateString();
        $this->assertSame($tomorrow, $editor->instance()->atTargets('morgen')[0]['remind']);

        $link = $editor->instance()->remindFromPage($tomorrow);
        $task = Item::where('type', Item::TYPE_TODO)->sole();
        $this->assertSame('An „Packliste für morgen“ denken', $task->title);
        $this->assertSame($tomorrow, $task->propertyValue(Collection::tasksFor($household->id)->systemProperty('due')));
        $this->assertSame(route('items.show', $task), $link['url']);

        $html = NoteMarkdown::toHtml($this->note($user, $household, ":::embed {type=\"card\" node=\"trip:{$trip->id}\"} :::\n\n:::embed {type=\"card\" node=\"vehicle:{$vehicle->id}\"} :::", 'Karten'), $user);
        $this->assertStringContainsString('Rom', $html);
        $this->assertStringContainsString('in 3 Tagen', $html);
        $this->assertStringContainsString('M-AB 123', $html);
        $this->assertSame(":::embed {type=\"card\" node=\"trip:{$trip->id}\"} :::", $editor->instance()->listMarkdown('card:trip:'.$trip->id, true));
    }

    public function test_the_app_links_and_reads_cards(): void
    {
        [$user, $household, $vehicle, $contact] = $this->garage();
        $page = $this->note($user, $household, 'Text');
        $partner = $this->addMemberTo($household);
        $mine = ApiToken::issue($user, 'iPhone');
        $theirs = ApiToken::issue($partner, 'iPhone');
        $this->app['auth']->forgetGuards();

        $this->withToken($mine)->getJson(route('api.v1.links.targets', ['q' => 'Karl']))->assertOk()->assertJsonPath('data.0.key', 'contact:'.$contact->id)->assertJsonPath('data.0.path', '/link/contact/'.$contact->id);
        $this->assertEqualsCanonicalizing(['vehicle:'.$vehicle->id, 'contact:'.$contact->id], $this->getJson(route('api.v1.links.targets', ['only' => 'card']))->assertOk()->json('data.*.key'));
        $this->postJson(route('api.v1.links.store', ['vehicle', $vehicle->id]), ['key' => 'item:'.$page->id])->assertCreated()->assertJsonPath('data.linked.0.title', 'Werkstatt');
        $this->getJson(route('api.v1.links.card', ['vehicle', $vehicle->id]))->assertOk()->assertJsonFragment(['label' => 'Kennzeichen', 'value' => 'M-AB 123']);

        $this->app['auth']->forgetGuards();
        $this->withToken($theirs)->getJson(route('api.v1.links.card', ['contact', $contact->id]))->assertNotFound();
        $this->getJson(route('api.v1.links.index', ['contact', $contact->id]))->assertNotFound();
        $this->getJson(route('api.v1.links.targets', ['q' => 'Karl', 'only' => 'contact']))->assertOk()->assertJsonCount(0, 'data');
    }
}
