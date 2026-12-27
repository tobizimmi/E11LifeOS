<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RoutineTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_page_loads(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->actingAs($user)->get(route('routine.index'))->assertOk()->assertSee(__('Daily routine'));
    }

    public function test_the_morning_routine_walks_through_its_steps(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('routine.index')
            ->call('setMode', 'morning')
            ->assertSet('step', 0)
            ->assertSee(__('Your day at a glance'))
            ->call('next')
            ->assertSet('step', 1)
            ->assertSee(__('Clear what is overdue'))
            ->call('back')
            ->assertSet('step', 0);
    }

    public function test_a_task_can_be_completed_and_postponed_from_the_routine(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $due = Collection::tasksFor($household->id)->systemProperty('due');

        $overdue = Item::factory()->todo()->for($household)->create(['title' => 'Überfällig A']);
        $overdue->setPropertyValue($due, now()->subDay()->toDateString());
        $overdue->save();

        $this->actingAs($user);

        $component = Volt::test('routine.index')->call('setMode', 'morning');
        $component->call('toggleTask', $overdue->id);
        $this->assertTrue($overdue->fresh()->done);

        $another = Item::factory()->todo()->for($household)->create(['title' => 'Überfällig B']);
        $another->setPropertyValue($due, now()->subDay()->toDateString());
        $another->save();

        $component->call('postpone', $another->id);
        $this->assertSame(now()->addDay()->toDateString(), $another->fresh()->propertyValue($due));
    }

    public function test_the_evening_routine_reaches_the_habits_step(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('routine.index')
            ->call('setMode', 'evening')
            ->assertSee(__('How the day went'))
            ->call('next')
            ->call('next')
            ->assertSee(__('Plan tomorrow'))
            ->assertSee(now()->addDay()->translatedFormat('l, j. F'))
            ->call('next')
            ->assertSee(__('Your habits'));
    }
}
