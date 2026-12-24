<?php

namespace Tests\Feature;

use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class NavigationPreferencesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_members_pin_and_hide_modules_and_presets_slim_down_the_menu(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $this->get(route('dashboard'))->assertOk()->assertSee(route('vehicles.index'))->assertSee(__('All areas'));

        Volt::test('navigation.settings')
            ->call('togglePinned', 'shopping')
            ->call('toggleHidden', 'vehicles')
            ->call('toggleHidden', 'dashboard')->assertNotFound();

        $this->assertSame(['pinned' => ['shopping'], 'hidden' => ['vehicles']], Navigation::preferences($user->fresh()));
        $this->get(route('dashboard'))->assertOk()->assertSee(__('Favourites'))->assertDontSee(route('vehicles.index').'"', false);
        // Hidden modules still open directly.
        $this->get(route('vehicles.index'))->assertOk();

        // Hiding a pinned module unpins it.
        Volt::test('navigation.settings')->call('toggleHidden', 'shopping');
        $this->assertSame([], Navigation::preferences($user->fresh())['pinned']);

        Volt::test('navigation.settings')->call('applyPreset', 'minimal');
        $hidden = Navigation::preferences($user->fresh())['hidden'];
        $this->assertNotContains('tasks', $hidden);
        $this->assertContains('trips', $hidden);

        Volt::test('navigation.settings')->call('applyPreset', 'everything');
        $this->assertSame([], Navigation::preferences($user->fresh())['hidden']);
    }

    public function test_meal_plan_is_its_own_menu_entry_gated_by_the_recipes_addon(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        // The recipes addon is on by default, so the weekly meal plan is reachable as its own item.
        $this->assertArrayHasKey('meal_plan', Navigation::modules($user));
        $this->get(route('dashboard'))->assertOk()->assertSee(route('recipes.plan'));

        // Visiting the plan counts towards the meal-plan entry, not the recipes one.
        foreach (range(1, 5) as $visit) {
            $this->get(route('recipes.plan'))->assertOk();
        }
        $this->assertContains('meal_plan', Navigation::frequent($user));

        // Without the recipes addon the entry disappears again.
        $household->setAddon('recipes', false);
        $this->assertArrayNotHasKey('meal_plan', Navigation::modules($user->fresh()));
    }

    public function test_often_visited_modules_are_suggested(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        foreach (range(1, 5) as $visit) {
            $this->get(route('trips.index'))->assertOk();
        }

        $this->assertSame(['trips'], Navigation::frequent($user));
        $this->get(route('dashboard'))->assertSee(__('Often used'));
    }

    public function test_members_choose_the_two_places_of_the_phone_tab_bar(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $this->assertSame(['tasks', 'shopping'], Navigation::tabs($user));

        Volt::test('navigation.settings')->call('setTab', 0, 'calendar')->assertDispatched('navigation-changed');
        $this->assertSame(['calendar', 'shopping'], Navigation::tabs($user->fresh()));

        // Choosing the module of the other place swaps both; the rest of the menu stays as it is.
        Volt::test('navigation.settings')->call('togglePinned', 'trips')->call('setTab', 1, 'calendar');
        $this->assertSame(['shopping', 'calendar'], Navigation::tabs($user->fresh()));
        $this->assertSame(['trips'], Navigation::preferences($user->fresh())['pinned']);

        Volt::test('navigation.settings')->call('setTab', 2, 'mail')->assertNotFound();
        Volt::test('navigation.settings')->call('setTab', 0, 'dashboard')->assertNotFound();
        Volt::test('navigation.settings')->call('setTab', 0, 'unknown')->assertNotFound();
    }

    public function test_the_phone_has_the_side_menu_and_the_tab_bar(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('aria-controls="e11-sidebar"', false)
            ->assertSee('id="e11-sidebar"', false)
            ->assertSee(__('Quick navigation'));
    }

    public function test_a_tab_whose_module_is_no_longer_available_falls_back_to_a_default(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        Navigation::setTab($user, 0, 'recipes');
        $this->assertSame(['recipes', 'shopping'], Navigation::tabs($user));

        $household->setAddon('recipes', false);
        $this->assertSame(['shopping', 'tasks'], Navigation::tabs($user->fresh()));
    }

    public function test_pinned_modules_are_sorted_and_all_areas_lists_hidden_ones_too(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('navigation.settings')
            ->call('togglePinned', 'trips')->call('togglePinned', 'health')->call('togglePinned', 'mail')
            ->call('movePinned', 'mail', 0)->call('movePinned', 'work', 0)
            ->call('toggleHidden', 'vehicles');

        $this->assertSame(['mail', 'trips', 'health'], Navigation::preferences($user->fresh())['pinned']);
        $this->get(route('navigation.settings'))->assertOk()->assertSee(__('Hidden from the menu'))->assertSee(route('vehicles.index'))->assertSee(route('pages.index'));
    }
}
