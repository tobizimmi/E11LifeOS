<?php

namespace Tests\Feature;

use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\User;
use App\Support\CookbookPlan;
use App\Support\ModuleSettings;
use App\Support\Navigation;
use App\Support\ViewLevel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ModuleSettingsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_settings_page_lists_every_area_the_member_may_use(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $response = $this->get(route('profile'))->assertOk()->assertSee('data-settings="account"', false)->assertSee('data-settings="recipes"', false)->assertSee('PDF-Design')->assertSee('für den ganzen Haushalt');
        $modules = ModuleSettings::for($user);
        $this->assertSame([], array_diff(array_column($modules, 'key'), array_keys(Navigation::modules($user))));

        foreach ($modules as $module) {
            $response->assertSee('data-tab="'.$module['key'].'"', false);

            foreach (array_filter($module['links'], fn (array $link): bool => ! str_contains($link['url'], '#')) as $link) {
                $page = $this->get($link['url']);
                // Sensitive areas ask for the password first.
                $page->isRedirect() ? $page->assertRedirect(route('password.confirm')) : $page->assertOk();
            }
        }

        $this->get(route('recipes.index'))->assertSee('#tab-recipes', false);
        $this->get(route('shopping-list.index', ['stores' => 1]))->assertSee('Läden');
        $this->assertNotContains('recipes', array_column(ModuleSettings::for(User::factory()->create()), 'key'));
    }

    public function test_the_view_level_of_an_area_is_set_in_the_settings(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('settings.modules')->call('setLevel', 'recipes', 'simple')->assertHasNoErrors();
        $this->assertSame(['simple', 'all'], [ViewLevel::of($user->fresh(), 'recipes'), ViewLevel::of($user->fresh(), 'tasks')]);
        Volt::test('settings.modules')->call('setLevel', 'recipes', 'erfunden')->assertStatus(422);
    }

    public function test_a_category_colour_marks_its_chapter(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $category = RecipeCategory::create(['household_id' => $household->id, 'name' => 'Suppen', 'color' => 'red;x']);
        Recipe::factory()->for($household)->create()->categories()->attach($category);
        $this->actingAs($user);
        $colour = fn (): ?string => CookbookPlan::for($user, $household->id, [])->parts()[0][0]['color'];

        $this->assertNull($colour()); // Older values are no colour.
        Volt::test('recipes.category-list')->call('changeColor', $category->id, RecipeCategory::COLORS[3]);
        $this->assertSame(RecipeCategory::COLORS[3], $colour());
        Volt::test('recipes.category-list')->call('changeColor', $category->id, 'url(x)');
        $this->assertNull($category->fresh()->color);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        $this->assertThrows(fn () => Volt::test('recipes.category-list')->call('changeColor', $category->id, RecipeCategory::COLORS[0]), ModelNotFoundException::class);
    }
}
