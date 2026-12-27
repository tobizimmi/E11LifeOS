<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\FocusEntry;
use App\Models\Household;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\Pantry;
use App\Support\Shopping\ShoppingTrip;
use App\Support\ShoppingLists;
use App\Support\Today\FamilyDay;
use App\Support\Today\TaskHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FamilyDayAndPantryRefillTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const DAY = '2027-01-05';

    private User $anna;

    private User $ben;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::DAY.' 08:00');
        [$this->anna, $this->household] = $this->memberWithHousehold();
        $this->ben = $this->addMemberTo($this->household);
        $this->actingAs($this->anna);
    }

    private function task(string $title, ?User $for = null, bool $private = false): Item
    {
        $tasks = Collection::tasksFor($this->household->id);
        $task = Item::factory()->todo()->for($this->household)->create(['title' => $title, 'collection_id' => $tasks->id, 'estimate_minutes' => 30, 'created_by' => $private ? $for?->id : $this->anna->id, 'visibility' => $private ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED]);
        $task->setPropertyValue($tasks->systemProperty('due'), self::DAY);
        $task->setPropertyValue($tasks->systemProperty('assignee'), $private ? null : $for?->id);
        $task->saveQuietly();

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private function dayOf(User $member): array
    {
        return collect((new FamilyDay($this->anna, $this->household->id, today()))->show()['members'])->firstWhere('id', $member->id);
    }

    public function test_the_days_stand_side_by_side_and_open_tasks_wait_for_somebody(): void
    {
        $this->task('Einkauf wegräumen', $this->anna);
        $this->task('Müll rausbringen', $this->ben);
        $this->task('Kita-Zettel ausfüllen');

        $this->assertSame([['Einkauf wegräumen'], 90], [array_column($this->dayOf($this->anna)['rows'], 'title'), $this->dayOf($this->anna)['left']]);
        $this->assertSame(['Müll rausbringen'], array_column($this->dayOf($this->ben)['rows'], 'title'));
        $this->get(route('tasks.family'))->assertOk()->assertSee('Wer übernimmt das?')->assertSee('Kita-Zettel ausfüllen');
        $this->get(route('tasks.day'))->assertSee(route('tasks.family'));
    }

    public function test_what_is_private_shows_only_as_busy_and_only_when_wanted(): void
    {
        $this->task('Geschenk für Anna', $this->ben, private: true);
        FocusEntry::create(['household_id' => $this->household->id, 'user_id' => $this->ben->id, 'date' => self::DAY, 'kind' => 'own', 'title' => 'Überraschung vorbereiten', 'duration_minutes' => 60, 'start_minute' => 600]);

        $day = $this->dayOf($this->ben);
        $this->assertSame([[], [], 0, false], [$day['rows'], $day['busy'], $day['planned'], $day['shares']]);

        FamilyDay::saveBusy($this->ben, true);
        $day = $this->dayOf($this->ben);
        $this->assertSame([[], [['time' => '10:00', 'minutes' => 60], ['time' => null, 'minutes' => 30]], 90], [$day['rows'], $day['busy'], $day['planned']]);
        $this->get(route('tasks.family'))->assertSee('Belegt')->assertDontSee('Geschenk für Anna')->assertDontSee('Überraschung vorbereiten');
    }

    public function test_a_task_is_handed_over_with_one_tap_and_taken_back(): void
    {
        $task = $this->task('Müll rausbringen', $this->anna);
        $page = Volt::test('tasks.family')->call('give', $task->id, $this->ben->id)->assertDispatched('toast');
        $this->assertSame(['Müll rausbringen'], array_column($this->dayOf($this->ben)['rows'], 'title'));
        $this->assertSame($this->anna->id, TaskHandover::giver($task->fresh()), 'Ben can accept or hand it back.');

        $page->call('takeBack');
        $this->assertSame([], $this->dayOf($this->ben)['rows']);
        $this->assertNull(TaskHandover::giver($task->fresh()));
    }

    public function test_only_shared_tasks_and_members_of_the_household_count(): void
    {
        [$stranger] = $this->memberWithHousehold();
        $secret = $this->task('Geheim', $this->ben, private: true);
        $task = $this->task('Müll rausbringen');
        $this->withToken(ApiToken::issue($this->anna, 'iPhone'));

        $this->postJson('/api/v1/day/family', ['task' => $secret->id, 'member' => $this->anna->id])->assertNotFound();
        $this->postJson('/api/v1/day/family', ['task' => $task->id, 'member' => $stranger->id])->assertUnprocessable();
        $this->postJson('/api/v1/day/family', ['task' => $task->id, 'member' => $this->ben->id])->assertOk()->assertJsonPath('data.before', null);
        $this->getJson('/api/v1/day/family')->assertOk()->assertJsonPath('data.members.1.rows.0.title', 'Müll rausbringen')->assertJsonPath('data.busy', false);
        $this->putJson('/api/v1/day/family/busy', ['on' => true])->assertOk();
        $this->assertTrue(FamilyDay::showsBusy($this->anna->refresh()));
    }

    // ── Pantry ───────────────────────────────────────────────────────────

    private function buy(string $label, ?string $quantity, bool $toPantry = true): ShoppingListEntry
    {
        $list = ShoppingList::defaultFor($this->household->id);
        $list->update(['to_pantry' => $toPantry]);
        $entry = ShoppingLists::add($list, $label, $quantity, $this->anna->id);
        $entry->update(['checked' => true]);

        return $entry;
    }

    private function stockOf(string $name): ?float
    {
        return Pantry::stock($this->anna, $this->household->id)->firstWhere('name', $name)['quantity'] ?? null;
    }

    public function test_what_is_bought_goes_to_the_pantry_only_when_the_list_does_that(): void
    {
        $this->buy('Butter', null, toPantry: false);
        $this->assertNull($this->stockOf('Butter'));

        Pantry::add($this->anna, $this->household->id, ['name' => 'Mehl', 'kind' => 'food', 'quantity' => 250.0, 'unit' => 'g', 'minimum' => null, 'place' => '', 'best_before' => null]);
        $flour = $this->buy('Mehl', '1 kg');
        $this->assertSame(1250.0, $this->stockOf('Mehl'));
        $flour->update(['checked' => false]);
        $this->assertSame(250.0, $this->stockOf('Mehl'));

        $this->buy('Mehl', '2 Packungen');
        $this->assertSame(250.0, $this->stockOf('Mehl'), 'Packs say nothing about grams.');
    }

    public function test_a_slip_is_taken_back_but_the_next_round_leaves_the_pantry_alone(): void
    {
        $milk = $this->buy('Milch', '2');
        $this->assertSame(2.0, $this->stockOf('Milch'));
        $milk->update(['checked' => false]);
        $this->assertNull($this->stockOf('Milch'), 'It was not there before.');

        $milk->update(['checked' => true]);
        ShoppingTrip::refill(fn () => $milk->update(['checked' => false]));
        $this->assertSame(2.0, $this->stockOf('Milch'));
        $milk->update(['checked' => true]);
        $this->assertSame(4.0, $this->stockOf('Milch'));
    }

    public function test_the_list_form_and_the_app_switch_it_on(): void
    {
        Volt::test('shopping-list.index')->call('editList')->set('listForm.to_pantry', true)->call('saveList')->assertHasNoErrors();
        $list = ShoppingList::defaultFor($this->household->id);
        $this->assertTrue($list->to_pantry);
        $this->withToken(ApiToken::issue($this->anna, 'iPhone'));
        $this->putJson('/api/v1/shopping/lists/'.$list->id, ['to_pantry' => false])->assertOk()->assertJsonPath('data.to_pantry', false);
    }
}
