<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Contact;
use App\Models\Item;
use App\Support\EntryFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Entries as a feed to read through, and filters by what an entry is linked with.
 */
class CollectionFeedTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_feed_shows_texts_with_the_newest_on_top(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Bautagebuch']);

        foreach (range(1, 22) as $day) {
            Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Tag '.$day.'.', 'position' => $day, 'created_at' => now()->subDays(30 - $day), 'content' => ['body' => 'Heute **'.$day.' Fliesen** gelegt.']]);
        }

        $show = Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'feed')
            ->assertSeeHtml('<strong>22 Fliesen</strong>')->assertDontSeeHtml('<strong>2 Fliesen</strong>');
        $this->assertLessThan(strpos($show->html(), 'Tag 3.'), strpos($show->html(), 'Tag 22.'));
        $this->withToken(ApiToken::issue($user, 'iPhone'))->getJson(route('api.v1.collections.feed', $collection->id))->assertOk()
            ->assertJsonPath('data.0.text', 'Heute 22 Fliesen gelegt.')->assertJsonPath('data.0.by', $user->name)->assertJsonCount(22, 'data');
        $this->actingAs($user);
        $show->set('feedLimit', 40)->assertSeeHtml('<strong>2 Fliesen</strong>')->set('sort', 'title');
        $this->assertLessThan(strpos($show->html(), 'Tag 10.'), strpos($show->html(), 'Tag 1.'));
    }

    public function test_entries_are_filtered_by_what_they_are_linked_with(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Geliehen']);
        $column = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'An wen', 'type' => CollectionProperty::TYPE_RELATION, 'position' => 1]);
        [$karl, $rosa] = array_map(fn (string $name): Contact => Contact::create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => 'shared', 'name' => $name, 'remind_days' => 0]), ['Karl', 'Rosa']);

        foreach (['Bohrer' => [$karl], 'Leiter' => [$karl, $rosa], 'Zelt' => []] as $title => $people) {
            Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title, 'properties' => $people === [] ? [] : [$column->id => array_map(fn (Contact $person): string => 'contact:'.$person->id, $people)]]);
        }

        $filter = fn (string $operator, Contact $person): array => [['property' => (string) $column->id, 'operator' => $operator, 'value' => 'contact:'.$person->id]];
        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'list')
            ->set('filters', $filter('has', $rosa))->assertSee('Leiter')->assertDontSee('Bohrer')->assertDontSee('Zelt')
            // The other person stays on offer although no entry shown has only them.
            ->assertSeeHtml('value="contact:'.$karl->id.'"')
            ->set('filters', $filter('has_not', $karl))->assertSee('Zelt')->assertDontSee('Leiter');
        $this->assertSame('has', array_key_first(EntryFilters::operators($column)));

        $this->withToken(ApiToken::issue($user, 'iPhone'));
        $this->getJson(route('api.v1.links.targets', ['keys' => 'contact:'.$rosa->id.',kaputt']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Rosa');
    }
}
