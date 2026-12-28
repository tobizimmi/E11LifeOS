<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionChange;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\CollectionHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Changes in a table are taken back and done again, step by step and only the own ones.
 */
class CollectionHistoryTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Collection $collection;

    private CollectionProperty $price;

    private Item $entry;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
        $this->collection = Collection::factory()->for($this->household)->create(['name' => 'Bücher']);
        $this->price = CollectionProperty::create(['collection_id' => $this->collection->id, 'name' => 'Preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 1]);
        $this->entry = $this->entry('Momo', 10);
    }

    private function entry(string $title, int $price): Item
    {
        return Item::factory()->for($this->household)->create(['type' => Item::TYPE_NOTE, 'collection_id' => $this->collection->id, 'title' => $title, 'created_by' => $this->user->id, 'properties' => [$this->price->id => $price]]);
    }

    /** The next change belongs to another request. */
    private function later(): void
    {
        request()->attributes->replace([]);
    }

    private function price(): mixed
    {
        return $this->entry->fresh()->propertyValue($this->price);
    }

    public function test_changes_are_taken_back_and_done_again_step_by_step(): void
    {
        $table = Volt::test('collections.show', ['collection' => $this->collection->id])->assertSee('title="Rückgängig"', false);
        $table->call('updateProperty', $this->entry->id, $this->price->id, '20');
        $this->later();
        $table->call('updateTitle', $this->entry->id, 'Momo und die Zeit');

        $table->call('step', true);
        $this->assertSame('Momo', $this->entry->fresh()->title);
        $this->assertEquals(20, $this->price());
        $table->call('step', true);
        $this->assertEquals(10, $this->price());
        $table->call('step', true)->assertDispatched('toast', message: 'Es gibt nichts zum Zurücknehmen.');

        $table->call('step', false);
        $this->assertEquals(20, $this->price());
        $this->later();
        // Something new ends what could be done again.
        $table->call('updateProperty', $this->entry->id, $this->price->id, '30')->call('step', false)->assertDispatched('toast', message: 'Es gibt nichts zum Wiederholen.');
        $this->assertSame('Momo', $this->entry->fresh()->title);
        $this->assertStringNotContainsString('before', (string) CollectionChange::query()->toBase()->value('data'));
    }

    public function test_several_entries_changed_at_once_are_one_step(): void
    {
        $other = $this->entry('Krabat', 12);
        $table = Volt::test('collections.show', ['collection' => $this->collection->id])->set('selecting', true)->set('selected', [(string) $this->entry->id, (string) $other->id])
            ->set('bulkProperty', (string) $this->price->id)->set('bulkValue', '5')->call('applyBulk');
        $this->assertEquals([5, 5], [$this->price(), $other->fresh()->propertyValue($this->price)]);
        $table->call('step', true);
        $this->assertEquals([10, 12], [$this->price(), $other->fresh()->propertyValue($this->price)]);
    }

    public function test_what_others_change_stays_and_nobody_takes_back_for_others(): void
    {
        $partner = $this->addMemberTo($this->household);
        Volt::test('collections.show', ['collection' => $this->collection->id])->call('updateProperty', $this->entry->id, $this->price->id, '20');
        $this->later();
        $this->actingAs($partner);
        $this->assertNull(CollectionHistory::go($partner, $this->collection, true));
        Volt::test('collections.show', ['collection' => $this->collection->id])->call('updateProperty', $this->entry->id, $this->price->id, '50');
        $this->later();

        $this->actingAs($this->user);
        $this->assertSame(0, CollectionHistory::go($this->user, $this->collection, true));
        $this->assertEquals(50, $this->price());

        [$stranger] = $this->memberWithHousehold();
        $this->assertFalse(CollectionHistory::takeBack($stranger, $this->collection->id, (string) CollectionChange::value('step')));
    }

    public function test_a_deleted_column_comes_back_with_its_values(): void
    {
        $table = Volt::test('collections.show', ['collection' => $this->collection->id])->call('deleteProperty', $this->price->id)->assertDispatched('toast');
        $this->assertModelMissing($this->price);
        $this->assertNull($this->entry->fresh()->properties);

        $table->call('step', true)->assertSee('Preis');
        $this->assertModelExists($this->price);
        $this->assertEquals(10, $this->price());
        $table->call('step', false);
        $this->assertModelMissing($this->price);
        $table->call('step', true);
        $this->assertEquals(10, $this->price());
    }

    public function test_the_app_takes_a_deleted_column_back(): void
    {
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $token = $this->deleteJson("/api/v1/collections/{$this->collection->id}/properties/{$this->price->id}")->assertOk()->assertJsonCount(0, 'data.properties')->json('data.undo');
        $this->postJson('/api/v1/undo', ['token' => $token])->assertOk();
        $this->assertEquals(10, $this->price());
        $this->postJson('/api/v1/undo', ['token' => $token])->assertStatus(410);
    }

    public function test_only_the_last_steps_are_kept(): void
    {
        foreach (range(1, CollectionHistory::KEEP + 3) as $value) {
            $this->later();
            $this->entry->setPropertyValue($this->price, 100 + $value);
            $this->entry->save();
        }

        $this->assertSame(CollectionHistory::KEEP, CollectionChange::distinct()->count('step'));
        $this->travel(CollectionHistory::DAYS + 1)->days();
        $this->assertNull(CollectionHistory::go($this->user, $this->collection, true));
    }
}
