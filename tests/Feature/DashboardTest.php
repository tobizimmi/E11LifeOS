<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Dashboard;
use App\Models\Item;
use App\Models\OdysseyPlan;
use App\Models\ShoppingListEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_dashboard_summarizes_the_household(): void
    {
        [$user, $household] = $this->memberWithHousehold();

        Item::factory()->todo()->for($household)->create(['title' => 'Fenster putzen']);
        Item::factory()->todo()->for($household)->create(['title' => 'Schon erledigt', 'done' => true]);
        Item::factory()->note()->for($household)->create(['title' => 'Packliste Urlaub']);
        Item::factory()->inbox()->for($household)->create(['title' => 'Arzttermin ausmachen']);
        ShoppingListEntry::factory()->for($household)->create(['label' => 'Kaffee']);
        ShoppingListEntry::factory()->for($household)->create(['label' => 'Schon gekauft', 'checked' => true]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSeeVolt('quick-capture')
            ->assertSee(['Fenster putzen', 'Packliste Urlaub', 'Arzttermin ausmachen', 'Kaffee'])
            ->assertDontSee(['Schon erledigt', 'Schon gekauft']);
    }

    public function test_the_dashboard_hides_other_members_private_items(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);

        Item::factory()->todo()->for($household)->privateTo($owner)->create(['title' => 'Überraschungsparty planen']);

        $this->actingAs($partner);

        Volt::test('dashboard')
            ->assertViewHas('openTodoCount', 0)
            ->assertDontSee('Überraschungsparty planen');
    }

    public function test_tasks_can_be_completed_from_the_dashboard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $todo = Item::factory()->todo()->for($household)->create();

        $this->actingAs($user);

        Volt::test('dashboard')->call('toggleTodo', $todo->id);

        $this->assertTrue($todo->fresh()->done);
    }

    public function test_a_task_can_be_moved_to_tomorrow_from_the_dashboard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $todo = Item::factory()->todo()->for($household)->create();
        $this->actingAs($user);

        Volt::test('dashboard')->call('postponeTodo', $todo->id);

        $this->assertSame(now()->addDay()->toDateString(), $todo->fresh()->dueDate());
    }

    public function test_overdue_tasks_are_surfaced_on_the_dashboard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $todo = Item::factory()->todo()->for($household)->create(['title' => 'Längst überfällig']);
        $todo->setPropertyValue(Collection::tasksFor($household->id)->systemProperty('due'), now()->subWeek()->toDateString());
        $todo->save();

        $this->actingAs($user);

        Volt::test('dashboard')->assertSee('Längst überfällig');
    }

    public function test_the_odyssey_next_step_is_shown_on_the_dashboard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current', 'next_step' => 'Werkstatt anschauen']);

        $this->actingAs($user);

        Volt::test('dashboard')->call('loadWidgets')->assertSee('Werkstatt anschauen');
    }

    public function test_a_task_can_be_added_inline_from_the_dashboard(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('dashboard')
            ->set('newTask', 'Neue Dashboard-Aufgabe')
            ->call('addDashboardTask')
            ->assertSet('newTask', '');

        $titles = Item::where('household_id', $household->id)->where('type', Item::TYPE_TODO)->get()->pluck('title');
        $this->assertTrue($titles->contains('Neue Dashboard-Aufgabe'));
    }

    public function test_dashboards_can_be_created_and_become_active(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $component = Volt::test('dashboard')
            ->set('newDashboardName', 'Arbeit')
            ->call('createDashboard');

        $this->assertSame(2, Dashboard::where('user_id', $user->id)->count());
        $new = Dashboard::where('user_id', $user->id)->where('name', 'Arbeit')->sole();
        $component->assertSet('activeDashboardId', $new->id);
    }

    public function test_cards_are_saved_per_dashboard(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $component = Volt::test('dashboard')->call('createDashboard');
        $newId = $component->get('activeDashboardId');

        $component->call('toggleWidget', 'tasks');

        $this->assertNotContains('tasks', Dashboard::findOrFail($newId)->widgetKeys());
        $other = Dashboard::where('user_id', $user->id)->where('id', '!=', $newId)->first();
        $this->assertContains('tasks', $other->widgetKeys());
    }

    public function test_a_device_specific_dashboard_is_auto_selected(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $component = Volt::test('dashboard')->call('createDashboard');
        $mobileId = $component->get('activeDashboardId');
        $component->call('setDashboardDevice', $mobileId, 'mobile');

        $component->set('activeDashboardId', null)->call('autoSelectForDevice', 'mobile')->assertSet('activeDashboardId', $mobileId);
    }

    public function test_users_without_a_household_see_a_hint(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(__('You are not a member of a household yet. Ask a household member for an invite code.'));
    }
}
