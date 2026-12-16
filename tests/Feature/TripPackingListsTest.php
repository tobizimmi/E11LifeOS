<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\Collection;
use App\Models\Item;
use App\Models\Trip;
use App\Support\Life\TripPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class TripPackingListsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_each_member_keeps_a_personal_list_only_they_see(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $ben = $this->addMemberTo($household);
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);

        $this->actingAs($anna);
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')
            ->set('item.label', 'Zelt')->call('addItem')
            ->set('packingList', 'mine')->set('template', 'beach')->call('applyTemplate')
            ->set('item.label', 'Tagebuch')->call('addItem')
            ->assertSee('Tagebuch')->assertDontSee('Zelt');

        $diary = $trip->packingItems()->where('label', 'Tagebuch')->sole();
        $this->assertSame($anna->id, $diary->owner_id);
        $this->assertNull($trip->packingItems()->where('label', 'Zelt')->sole()->owner_id);
        $this->assertTrue($trip->packingItems()->where('owner_id', $anna->id)->where('category', 'clothes')->exists());

        $this->actingAs($ben);
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')->assertSee('Zelt')->assertDontSee('Tagebuch')
            ->set('packingList', 'mine')->assertDontSee('Tagebuch')
            ->call('togglePacked', $diary->id)->assertNotFound();
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')->call('deleteItem', $diary->id)->assertNotFound();
        $this->assertFalse($diary->fresh()->packed);

        $this->get(route('trips.itinerary', $trip))->assertOk()->assertSee('Zelt')->assertDontSee('Tagebuch');
    }

    public function test_an_own_template_works_for_trips_tasks_and_pages(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $ben = $this->addMemberTo($household);
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);
        $other = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);

        $this->actingAs($anna);
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')
            ->set('item.label', 'Stirnlampe')->set('item.category', 'electronics')->call('addItem')
            ->set('item.label', 'Isomatte')->set('item.category', 'other')->call('addItem')
            ->set('templateName', 'Zeltwochenende')->set('templatePrivate', true)->call('saveTemplate')->assertHasNoErrors();

        $template = ChecklistTemplate::sole();
        $this->assertTrue($template->isPrivate());
        $this->assertSame([['Stirnlampe', 'electronics', 1, false], ['Isomatte', 'other', 1, false]], $template->packing);

        Volt::test('trips.show', ['trip' => $other->id])->set('tab', 'packing')->assertSee('Zeltwochenende')
            ->set('template', 'own-'.$template->id)->call('applyTemplate');
        $this->assertSame('electronics', $other->packingItems()->where('label', 'Stirnlampe')->sole()->category);

        Volt::test('tasks.index')->call('openTemplates')->assertSee('Zeltwochenende')
            ->call('chooseTemplate', 'own-'.$template->id)->call('applyTemplate');
        $task = Item::where('type', Item::TYPE_TODO)->where('title', 'Zeltwochenende')->sole();
        $this->assertSame(['Stirnlampe', 'Isomatte'], array_column($task->subtasks(), 'text'));

        Volt::test('pages.index')->call('createFromTemplate', 'checklist:'.$template->id)->assertSet('body', "- [ ] Stirnlampe\n- [ ] Isomatte");

        // Private: the other member neither sees nor uses it.
        $this->actingAs($ben);
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')->assertDontSee('Zeltwochenende')
            ->set('template', 'own-'.$template->id)->call('applyTemplate')->assertNotFound();
        Volt::test('pages.index')->call('createFromTemplate', 'checklist:'.$template->id)->assertNotFound();
    }

    public function test_quantities_scale_to_the_trip_length_and_round_up(): void
    {
        $this->assertSame(10, TripPlanner::scaledQuantity(7, true, 10));
        $this->assertSame(6, TripPlanner::scaledQuantity(4, true, 10));   // ceil(40/7) = 6
        $this->assertSame(2, TripPlanner::scaledQuantity(1, true, 10));   // ceil(10/7) = 2
        $this->assertSame(1, TripPlanner::scaledQuantity(1, false, 10));  // fixed, never scales
        $this->assertSame(5, TripPlanner::scaledQuantity(5, true, 7));    // a 7-day trip keeps the base

        [$anna, $household] = $this->memberWithHousehold();
        // Ten days (arrival + nine nights).
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'starts_on' => Carbon::parse('2026-07-01'), 'ends_on' => Carbon::parse('2026-07-10')]);

        TripPlanner::addItems($trip, [['Shirt', 'clothes', 4, true], ['Passport', 'documents', 1, false]]);

        $this->assertSame(6, $trip->packingItems()->where('label', 'Shirt')->sole()->quantity);
        $this->assertSame(1, $trip->packingItems()->where('label', 'Passport')->sole()->quantity);
    }

    public function test_a_multi_quantity_item_is_packed_with_the_counter(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);
        $item = $trip->packingItems()->create(['label' => 'Socks', 'category' => 'clothes', 'quantity' => 3, 'position' => 1]);

        $this->actingAs($anna);
        $component = Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing');

        $component->call('adjustPacked', $item->id, 1)->call('adjustPacked', $item->id, 1);
        $this->assertSame(2, $item->fresh()->packed_count);
        $this->assertFalse($item->fresh()->packed);

        $component->call('adjustPacked', $item->id, 1);
        $item->refresh();
        $this->assertSame(3, $item->packed_count);
        $this->assertTrue($item->packed);

        // Never below zero or above the quantity.
        $component->call('adjustPacked', $item->id, 1);
        $this->assertSame(3, $item->fresh()->packed_count);

        $component->call('unpackAll');
        $item->refresh();
        $this->assertSame(0, $item->packed_count);
        $this->assertFalse($item->packed);
    }

    public function test_packing_quantities_appear_in_tasks_and_pages(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $template = ChecklistTemplate::create([
            'household_id' => $household->id,
            'created_by' => $anna->id,
            'name' => 'Sommer',
            'icon' => '🧳',
            'visibility' => Item::VISIBILITY_SHARED,
            'tasks' => [['title' => 'Sommer', 'offset' => -1, 'subtasks' => ['Shirt', 'Passport']]],
            'packing' => [['Shirt', 'clothes', 4, true], ['Passport', 'documents', 1, false]],
        ]);

        // The count is shown when more than one is needed; a single item stays plain.
        $this->assertSame(['Shirt × 4', 'Passport'], $template->taskPlan()[0]['subtasks']);
        $this->assertSame("- [ ] Shirt × 4\n- [ ] Passport", $template->toMarkdown());

        $this->actingAs($anna);
        Volt::test('tasks.index')->call('openTemplates')->call('chooseTemplate', 'own-'.$template->id)->call('applyTemplate');
        $task = Item::where('type', Item::TYPE_TODO)->where('title', 'Sommer')->sole();

        // In a task the "× 4" becomes a real quantity counter: clean label plus qty, packed starts at 0.
        [$shirt, $passport] = $task->subtasks();
        $this->assertSame(['Shirt', 4, 0, false], [$shirt['text'], $shirt['qty'], $shirt['packed'], $shirt['done']]);
        $this->assertSame('Passport', $passport['text']);
        $this->assertArrayNotHasKey('qty', $passport);
    }

    public function test_a_quantity_subtask_is_packed_with_the_counter(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $this->actingAs($anna);
        $tasks = Collection::tasksFor($household->id);
        $task = Item::factory()->todo()->create(['household_id' => $household->id, 'collection_id' => $tasks->id, 'title' => 'Packen']);

        $component = Volt::test('tasks.index')->call('openTask', $task->id)->call('addSubtask', $task->id, 'Wasser × 3');
        $subtask = $task->fresh()->subtasks()[0];
        $this->assertSame(['Wasser', 3, 0, false], [$subtask['text'], $subtask['qty'], $subtask['packed'], $subtask['done']]);

        // Each + raises the packed count; done flips once it reaches the quantity, and it never overshoots.
        $component->call('adjustSubtask', $task->id, $subtask['id'], 1)->call('adjustSubtask', $task->id, $subtask['id'], 1);
        $this->assertSame([2, false], [($s = $task->fresh()->subtasks()[0])['packed'], $s['done']]);
        $component->call('adjustSubtask', $task->id, $subtask['id'], 1)->call('adjustSubtask', $task->id, $subtask['id'], 1);
        $this->assertSame([3, true], [($s = $task->fresh()->subtasks()[0])['packed'], $s['done']]);

        // The checkbox toggle empties a full counter; the minus button never drops below zero.
        $component->call('toggleSubtask', $task->id, $subtask['id']);
        $this->assertSame([0, false], [($s = $task->fresh()->subtasks()[0])['packed'], $s['done']]);
        $component->call('adjustSubtask', $task->id, $subtask['id'], -1);
        $this->assertSame(0, $task->fresh()->subtasks()[0]['packed']);
    }

    public function test_the_packing_template_editor_creates_a_scaling_template(): void
    {
        [$anna, $household] = $this->memberWithHousehold();
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'starts_on' => Carbon::parse('2026-07-01'), 'ends_on' => Carbon::parse('2026-07-10')]);

        $this->actingAs($anna);
        Volt::test('trips.packing-templates')
            ->call('startCreating', 'quantity')
            ->set('form.name', 'Sommer')
            ->set('form.items', [
                ['label' => 'Shirt', 'category' => 'clothes', 'quantity' => 7, 'scale' => true],
                ['label' => 'Charger', 'category' => 'electronics', 'quantity' => 1, 'scale' => false],
            ])
            ->call('save')->assertHasNoErrors();

        $template = ChecklistTemplate::where('name', 'Sommer')->sole();
        $this->assertSame([['Shirt', 'clothes', 7, true], ['Charger', 'electronics', 1, false]], $template->packing);

        // Applied to a ten-day trip the scaling item grows, the fixed one does not.
        Volt::test('trips.show', ['trip' => $trip->id])->set('tab', 'packing')
            ->set('template', 'own-'.$template->id)->call('applyTemplate');

        $this->assertSame(10, $trip->packingItems()->where('label', 'Shirt')->sole()->quantity);
        $this->assertSame(1, $trip->packingItems()->where('label', 'Charger')->sole()->quantity);
    }

    public function test_a_simple_checklist_has_no_quantities_and_the_mode_can_be_switched(): void
    {
        [$anna] = $this->memberWithHousehold();
        $this->actingAs($anna);

        Volt::test('trips.packing-templates')
            ->call('startCreating', 'simple')
            ->assertSet('mode', 'simple')
            ->set('form.name', 'Morgenroutine')
            ->set('form.items', [['label' => 'Zähne putzen', 'category' => 'other', 'quantity' => 1, 'scale' => false]])
            ->call('save')->assertHasNoErrors();

        $template = ChecklistTemplate::where('name', 'Morgenroutine')->sole();
        $this->assertNull($template->packing);
        $this->assertSame(['Zähne putzen'], $template->taskPlan()[0]['subtasks']);

        // Editing opens in simple mode; switching to quantities and saving stores a packing list.
        Volt::test('trips.packing-templates')->call('edit', $template->id)->assertSet('mode', 'simple')
            ->call('setMode', 'quantity')
            ->set('form.items.0.quantity', 3)
            ->call('save')->assertHasNoErrors();

        $this->assertSame([['Zähne putzen', 'other', 3, false]], $template->fresh()->packing);
    }
}
