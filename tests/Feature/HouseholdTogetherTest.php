<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Household;
use App\Models\HouseholdArea;
use App\Models\Item;
use App\Models\ItemActivity;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\ShoppingStore;
use App\Models\User;
use App\Support\CalendarEvents;
use App\Support\Life\HouseholdAreas;
use App\Support\MealSuggestions;
use App\Support\Shopping\StoreRoute;
use App\Support\Today\Decisions;
use App\Support\Today\TaskHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class HouseholdTogetherTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private User $partner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        // A Saturday.
        $this->travelTo('2026-12-12 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->partner = $this->addMemberTo($this->household);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function task(string $title, ?int $for = null, array $values = []): Item
    {
        $collection = Collection::tasksFor($this->household->id)->load('properties');
        $task = new Item(['household_id' => $this->household->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_TODO, 'title' => $title, 'created_by' => $this->user->id] + $values);
        $task->setRelation('collection', $collection);

        if ($for) {
            $task->setPropertyValue($collection->systemProperty('assignee'), $for);
        }

        $task->save();

        return $task;
    }

    private function person(Item $task): ?int
    {
        $task = $task->fresh(['collection.properties']);

        return $task->propertyValue($task->collection->systemProperty('assignee'));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function links(User $user, Item $task): array
    {
        return array_column(TaskHandover::buttons($user, $task, ['accept', 'back']), 'url');
    }

    public function test_a_given_task_is_accepted_or_handed_back_right_from_the_notification(): void
    {
        $task = $this->task('Paket holen', $this->partner->id);
        $this->assertSame($this->user->id, TaskHandover::giver($task->fresh()));
        $this->assertContains('given:'.$task->id, array_column(Decisions::for($this->partner, $this->household->id)['entries'], 'key'));

        [$accept, $back] = $this->links($this->partner, $task);
        auth()->logout();
        $this->postJson(str_replace('/accept', '/back', $accept))->assertForbidden();
        $this->postJson($accept)->assertOk();
        $this->assertNull(TaskHandover::giver($task->fresh()));
        $this->assertSame($this->partner->id, $this->person($task));

        $this->actingAs($this->user);
        $second = $this->task('Oma anrufen', $this->partner->id);
        auth()->logout();
        $this->postJson($this->links($this->partner, $second)[1])->assertOk();
        $this->assertSame($this->user->id, $this->person($second));
        $this->assertStringContainsString('gibt eine Aufgabe zurück', $this->user->notifications()->latest('id')->get()->pluck('data.title')->implode('|'));

        // It is no longer theirs: the old link does nothing any more.
        $this->postJson($this->links($this->partner, $second)[1])->assertOk()->assertJsonPath('message', 'Diese Aufgabe liegt nicht mehr bei dir.');
        $this->assertSame($this->user->id, $this->person($second));
        $this->assertNull(TaskHandover::answer($this->partner, $second->id, 'done'));
    }

    public function test_the_activity_log_still_sees_who_a_task_was_given_to(): void
    {
        $task = $this->task('Paket holen');
        $task->setPropertyValue($task->collection->systemProperty('assignee'), $this->partner->id);
        $task->save();

        $this->assertSame($this->user->id, TaskHandover::giver($task->fresh()));
        $this->assertGreaterThan(1, ItemActivity::where('item_id', $task->id)->count());
    }

    public function test_new_shared_tasks_go_to_whoever_looks_after_them(): void
    {
        Volt::test('household.areas')->call('addTemplate', 'school')->call('addTemplate', 'school')->call('addTemplate', 'health');
        $this->assertSame(2, HouseholdArea::count());
        $school = HouseholdArea::where('name', 'Schule & Kita')->sole();
        Volt::test('household.areas')->call('give', $school->id, (string) $this->partner->id)->call('give', $school->id, '99999')->assertStatus(422);

        $this->assertSame($this->partner->id, $this->person($this->task('Elternabend am Dienstag')));
        $this->assertNull($this->person($this->task('Klavier stimmen')));
        $this->assertSame($this->user->id, $this->person($this->task('Schulranzen kaufen', $this->user->id)));
        $this->assertNull($this->person($this->task('Schule: Überraschung', null, ['visibility' => Item::VISIBILITY_PRIVATE])));

        [, $other] = $this->memberWithHousehold();
        $this->assertNull(HouseholdAreas::match($other->id, 'Elternabend'));
    }

    public function test_the_weekly_talk_walks_through_everything_and_counts_for_all(): void
    {
        $this->assertContains('weeksync', array_column(Decisions::for($this->user, $this->household->id)['entries'], 'key'));
        $task = $this->task('Keller aufräumen');
        $recipe = Recipe::factory()->for($this->household)->create(['title' => 'Curry', 'created_by' => $this->user->id]);

        $page = Volt::test('household.week')->assertSee('Was steht an?')->call('go', 1)->call('suggestMeals')->assertSee('Curry')->call('takeMeals')
            ->call('go', 2)->assertSee('Keller aufräumen')->call('give', $task->id, (string) $this->partner->id);
        $this->assertSame($recipe->id, MealPlan::sole()->recipe_id);
        $this->assertSame($this->partner->id, $this->person($task));

        $page->call('go', 3)->assertSee('Ist es fair verteilt?')->call('go', 4)->assertSee('Die Woche ist geplant.');
        $this->assertNotContains('weeksync', array_column(Decisions::for($this->partner->refresh(), $this->household->id)['entries'], 'key'));
    }

    public function test_full_evenings_get_something_quick(): void
    {
        $quick = Recipe::factory()->for($this->household)->create(['title' => 'Omelett', 'prep_time' => 5, 'cook_time' => 10]);
        Recipe::factory()->for($this->household)->create(['title' => 'Braten', 'prep_time' => 30, 'cook_time' => 180]);

        foreach (range(1, 5) as $round) {
            $this->assertSame($quick->id, MealSuggestions::forDates($this->user, $this->household->id, ['2026-12-14'], mealType: 'dinner', busy: ['2026-12-14'])['2026-12-14']['recipe']->id);
        }

        $this->assertSame([], MealSuggestions::busyEvenings($this->user, $this->household->id, ['2026-12-14']));
        $this->assertArrayHasKey(CalendarEvents::LIFE, CalendarEvents::sources($this->user));
    }

    public function test_the_store_learns_its_way_between_two_trips(): void
    {
        $store = ShoppingStore::create(['household_id' => $this->household->id, 'name' => 'REWE']);
        $list = ShoppingList::create(['household_id' => $this->household->id, 'name' => 'Woche', 'store_id' => $store->id]);
        [$a, $b, $c, $d] = array_slice($store->aisleOrder(), 0, 4);
        $trip = function (array $aisles) use ($list): void {
            foreach ($aisles as $aisle) {
                ShoppingListEntry::factory()->for($this->household)->create(['shopping_list_id' => $list->id, 'aisle' => $aisle, 'label' => 'Ware '.$aisle])->update(['checked' => true]);
                $this->travel(2)->minutes();
            }
        };

        $trip([$d, $a, $b]);
        $this->travel(2)->days();
        $trip([$d, $b, $a]);
        // While shopping the order stays as it is; after two trips the clear part changes.
        $this->assertSame([$a, $b, $c, $d], array_slice($store->refresh()->aisleOrder(), 0, 4));
        $this->travel(2)->hours();
        StoreRoute::settle($store);
        $this->assertSame([$d, $a, $c, $b], array_slice($store->refresh()->aisleOrder(), 0, 4));

        // Sorting by hand wins, and switched off nothing is noted.
        StoreRoute::forget($store);
        $store->update(['learns' => false]);
        $trip([$a, $b, $c]);
        $this->assertNull($store->refresh()->trip);
    }
}
