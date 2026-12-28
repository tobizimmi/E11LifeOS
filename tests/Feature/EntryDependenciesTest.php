<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\PropertyDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Entries that wait for others in the timeline, and how far the entries below an entry are.
 */
class EntryDependenciesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Collection $collection;

    /** @var array<string, CollectionProperty> */
    private array $columns = [];

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
        $this->collection = Collection::factory()->for($household)->create(['name' => 'Umbau']);

        foreach (['Beginn' => 'date', 'Ende' => 'date', 'Nach' => 'relation', 'Fertig' => 'checkbox', 'Stand' => 'rollup'] as $name => $type) {
            $this->columns[$name] = CollectionProperty::create(['collection_id' => $this->collection->id, 'name' => $name, 'type' => $type, 'position' => count($this->columns) + 1]);
        }
    }

    /**
     * @param  list<Item>  $after
     */
    private function step(string $title, string $from, string $until, array $after = []): Item
    {
        $entry = new Item(['household_id' => $this->collection->household_id, 'created_by' => $this->user->id, 'collection_id' => $this->collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title, 'visibility' => 'shared']);
        $entry->setPropertyValue($this->columns['Beginn'], $from);
        $entry->setPropertyValue($this->columns['Ende'], $until);
        $entry->setPropertyValue($this->columns['Nach'], array_map(fn (Item $item): string => 'item:'.$item->id, $after) ?: null);
        $entry->save();

        return $entry;
    }

    /**
     * @return list<mixed>
     */
    private function days(Item $entry): array
    {
        $entry = $entry->fresh();

        return [$entry->propertyValue($this->columns['Beginn']), $entry->propertyValue($this->columns['Ende'])];
    }

    public function test_what_waits_moves_back_with_everything_behind_it(): void
    {
        $tiles = $this->step('Fliesen', '2026-03-01', '2026-03-05');
        $kitchen = $this->step('Küche', '2026-03-04', '2026-03-06', [$tiles]);
        $painting = $this->step('Malen', '2026-03-07', '2026-03-07', [$kitchen]);
        $garden = $this->step('Garten', '2026-03-20', '2026-03-21', [$tiles]);

        $show = Volt::test('collections.show', ['collection' => $this->collection->id])->set('viewMode', 'timeline')->set('endDateBy', (string) $this->columns['Ende']->id)
            ->assertDontSee('Nach hinten schieben')->set('dependsBy', (string) $this->columns['Nach']->id)
            ->assertSee('1 Eintrag beginnt, bevor fertig ist')->call('settleTimeline')->assertDontSee('Nach hinten schieben');

        $this->assertSame([['2026-03-06', '2026-03-08'], ['2026-03-09', '2026-03-09'], ['2026-03-20', '2026-03-21']], array_map($this->days(...), [$kitchen, $painting, $garden]));
        $show->set('dependsBy', '999')->call('settleTimeline')->assertStatus(422);
    }

    public function test_entries_that_wait_for_each_other_stay_where_they_are(): void
    {
        $one = $this->step('Eins', '2026-03-01', '2026-03-02');
        $two = $this->step('Zwei', '2026-03-01', '2026-03-02', [$one]);
        $one->setPropertyValue($this->columns['Nach'], ['item:'.$two->id]);
        $one->save();

        Volt::test('collections.show', ['collection' => $this->collection->id])->set('endDateBy', (string) $this->columns['Ende']->id)->set('dependsBy', (string) $this->columns['Nach']->id)->call('settleTimeline');
        $this->assertSame(['2026-03-01', '2026-03-02'], $this->days($one));
    }

    public function test_the_progress_of_an_entry_comes_from_the_ones_below_it(): void
    {
        $house = $this->step('Bad', '2026-03-01', '2026-03-02');

        foreach (['Fliesen' => true, 'Armatur' => true, 'Spiegel' => null] as $title => $done) {
            $below = $this->step($title, '2026-03-01', '2026-03-02');
            $below->setPropertyValue($this->columns['Fertig'], $done);
            $below->parent_id = $house->id;
            $below->save();
        }

        Volt::test('collections.show', ['collection' => $this->collection->id])
            ->call('setRollupOption', $this->columns['Stand']->id, 'relation', 'children')->call('setRollupOption', $this->columns['Stand']->id, 'aggregate', 'percent')->call('setRollupOption', $this->columns['Stand']->id, 'target', 'Fertig');

        $this->assertSame('67 %', PropertyDisplay::format($this->columns['Stand']->fresh(), $house->fresh('collection.properties'))['text'] ?? null);
    }
}
