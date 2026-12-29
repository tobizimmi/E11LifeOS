<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Recipe;
use App\Models\RecipeRevision;
use App\Models\ShareGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The last three states of a recipe are kept and can be brought back.
 */
class RecipeHistoryTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, Household, Recipe}
     */
    private function recipe(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'title' => 'Brot', 'servings' => 2,
            'ingredients' => [['amount' => '', 'unit' => '', 'name' => 'Teig', 'isSection' => true], ['amount' => '500', 'unit' => 'g', 'name' => 'Mehl']], 'instructions' => [['text' => 'Kneten'], ['text' => 'Backen']]]);
        Auth::login($user);

        return [$user, $household, $recipe];
    }

    private function signIn(User $user): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
    }

    public function test_the_last_three_states_are_kept(): void
    {
        [, , $recipe] = $this->recipe();

        foreach (['Eins', 'Zwei', 'Drei', 'Vier', 'Fünf'] as $title) {
            $recipe->update(['title' => $title]);
            $this->travel(11)->minutes();
        }

        $this->assertSame(['Vier', 'Drei', 'Zwei'], $recipe->revisions->map->title()->all());
    }

    public function test_small_corrections_count_as_one_but_a_loss_is_always_noted(): void
    {
        [, , $recipe] = $this->recipe();
        $recipe->update(['title' => 'Brot 1']);
        $recipe->update(['title' => 'Brot 2', 'cooked_count' => 4]);
        $this->assertSame(['Brot'], $recipe->revisions()->get()->map->title()->all());

        $recipe->update(['ingredients' => []]);
        $this->assertSame(['Brot 2', 'Brot'], $recipe->revisions()->get()->map->title()->all());
        $this->assertSame(['Teig:', '500 g Mehl'], $recipe->revisions()->firstOrFail()->ingredientLines());
    }

    public function test_what_is_not_part_of_the_recipe_makes_no_state(): void
    {
        [, , $recipe] = $this->recipe();
        $recipe->update(['cooked_count' => 1, 'archived_at' => now(), 'nutrition' => ['calories' => 100]]);
        // The same rows with their keys in another order, as MySQL returns them.
        $recipe->update(['ingredients' => [['name' => 'Teig', 'unit' => '', 'amount' => '', 'isSection' => true], ['name' => 'Mehl', 'unit' => 'g', 'amount' => '500']]]);

        $this->assertSame(0, $recipe->revisions()->count());
        $recipe->update(['instructions' => [['text' => 'Backen'], ['text' => 'Kneten']]]);
        $this->assertSame(1, $recipe->revisions()->count(), 'The order of the steps counts.');
    }

    public function test_the_last_state_with_contents_is_never_pushed_out(): void
    {
        [, , $recipe] = $this->recipe();
        $recipe->update(['description' => 'Leer', 'ingredients' => [], 'instructions' => []]);

        foreach (range(1, 5) as $number) {
            $this->travel(11)->minutes();
            $recipe->update(['title' => 'Leer '.$number]);
        }

        $this->assertSame(3, $recipe->revisions()->count());
        $this->assertSame(['Teig:', '500 g Mehl'], $recipe->revisions()->reorder('id')->firstOrFail()->ingredientLines());
    }

    public function test_a_state_is_brought_back_in_the_browser_and_that_can_be_undone(): void
    {
        [$user, , $recipe] = $this->recipe();
        $recipe->update(['title' => 'Kaputt', 'ingredients' => [], 'instructions' => []]);

        $page = Volt::actingAs($user)->test('recipes.show', ['recipe' => $recipe->id])->set('showHistory', true)->assertSee('500 g Mehl')
            ->call('restoreRevision', $recipe->revisions()->firstOrFail()->id);

        $recipe->refresh();
        $this->assertSame('Brot', $recipe->title);
        $this->assertEquals([['amount' => '', 'unit' => '', 'name' => 'Teig', 'isSection' => true], ['amount' => '500', 'unit' => 'g', 'name' => 'Mehl']], $recipe->ingredients);
        $this->assertSame(['Kneten', 'Backen'], $recipe->steps());
        $page->assertSee('Mehl');
    }

    public function test_the_app_lists_and_restores_them(): void
    {
        [$user, , $recipe] = $this->recipe();
        $this->signIn($user);
        $this->putJson("/api/v1/recipes/{$recipe->id}", ['title' => 'Neu', 'ingredients' => ['1 kg Mehl'], 'instructions' => ['Fertig']])->assertOk();

        $revision = $this->getJson("/api/v1/recipes/{$recipe->id}/revisions")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ingredients', ['Teig:', '500 g Mehl'])->assertJsonPath('data.0.steps', ['Kneten', 'Backen'])->assertJsonPath('data.0.name', $user->name)->json('data.0.id');
        $this->postJson("/api/v1/recipes/{$recipe->id}/revisions/{$revision}/restore")->assertOk()->assertJsonPath('data.title', 'Brot');
        $this->assertSame(['Neu', 'Brot'], $recipe->revisions()->get()->map->title()->all());
    }

    public function test_others_neither_see_nor_restore_them(): void
    {
        [$owner, , $recipe] = $this->recipe();
        $revision = RecipeRevision::factory()->create(['recipe_id' => $recipe->id]);
        [$guest, $other] = $this->memberWithHousehold();
        $other->setAddon('recipes', true);
        $group = ShareGroup::factory()->create(['created_by' => $owner->id]);
        $group->members()->create(['user_id' => $guest->id, 'role' => ShareGroup::ROLE_MEMBER]);
        $recipe->shareGroups()->attach($group, ['shared_by' => $owner->id]);
        $foreign = RecipeRevision::factory()->create();

        $this->signIn($guest);
        $this->getJson("/api/v1/recipes/{$recipe->id}/revisions")->assertForbidden();
        $this->postJson("/api/v1/recipes/{$recipe->id}/revisions/{$revision->id}/restore")->assertForbidden();
        Volt::actingAs($guest)->test('recipes.show', ['recipe' => $recipe->id])->assertDontSee(__('Earlier versions'))->call('restoreRevision', $revision->id)->assertForbidden();

        $this->signIn($owner);
        $this->postJson("/api/v1/recipes/{$recipe->id}/revisions/{$foreign->id}/restore")->assertNotFound();
    }
}
