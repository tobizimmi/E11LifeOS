<?php

namespace Tests\Feature;

use App\Models\Recipe;
use App\Models\ShareGroup;
use App\Models\User;
use App\Support\RecipeImporter;
use App\Support\Security\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Recipes API (read-only, gated by the "recipes" addon): browse and open recipes.
 */
class ApiRecipesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        UrlGuard::resolveUsing(fn (string $host): array => in_array($host, ['localhost', 'router.local'], true) ? ['127.0.0.1'] : ['93.184.216.34']); // Tests run without DNS.
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function tokenFor(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
    }

    public function test_recipes_are_listed_and_shown(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $recipe = Recipe::factory()->create([
            'household_id' => $household->id,
            'created_by' => $user->id,
            'title' => 'Pfannkuchen',
            'ingredients' => [['name' => 'Mehl', 'amount' => '250 g']],
            'instructions' => ['Teig rühren', 'Backen'],
        ]);

        $this->getJson('/api/v1/recipes', $headers)->assertOk()->assertJsonPath('data.0.title', 'Pfannkuchen');

        $this->getJson("/api/v1/recipes/{$recipe->id}", $headers)->assertOk()
            ->assertJsonPath('data.title', 'Pfannkuchen')
            ->assertJsonCount(2, 'data.instructions');
    }

    public function test_recipes_of_another_household_are_hidden(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$other, $otherHousehold] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        Recipe::factory()->create(['household_id' => $otherHousehold->id, 'created_by' => $other->id, 'title' => 'Fremd']);

        $this->getJson('/api/v1/recipes', $headers)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_recipes_can_be_created_updated_and_deleted(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $id = $this->postJson('/api/v1/recipes', [
            'title' => 'Chili',
            'servings' => 4,
            'difficulty' => 'easy',
            'ingredients' => ['Bohnen', 'Hackfleisch'],
            'instructions' => ['Anbraten', 'Köcheln'],
        ], $headers)->assertCreated()
            ->assertJsonPath('data.title', 'Chili')
            ->assertJsonPath('data.servings', 4)
            ->assertJsonCount(2, 'data.ingredients')
            ->json('data.id');

        $this->assertDatabaseHas('recipes', ['id' => $id, 'household_id' => $household->id, 'created_by' => $user->id]);

        // An invalid difficulty is rejected.
        $this->postJson('/api/v1/recipes', ['title' => 'X', 'difficulty' => 'extreme'], $headers)->assertStatus(422);

        // Partial update keeps other fields.
        $this->putJson("/api/v1/recipes/{$id}", [
            'title' => 'Chili con Carne',
            'instructions' => ['Anbraten', 'Köcheln', 'Servieren'],
        ], $headers)->assertOk()
            ->assertJsonPath('data.title', 'Chili con Carne')
            ->assertJsonPath('data.servings', 4)
            ->assertJsonCount(3, 'data.instructions');

        // Deletion removes it.
        $this->deleteJson("/api/v1/recipes/{$id}", [], $headers)->assertOk();
        $this->assertDatabaseMissing('recipes', ['id' => $id]);

        // Another household's recipe cannot be edited or deleted.
        [$other, $otherHousehold] = $this->memberWithHousehold();
        $foreign = Recipe::factory()->create(['household_id' => $otherHousehold->id, 'created_by' => $other->id, 'title' => 'Fremd']);
        $this->putJson("/api/v1/recipes/{$foreign->id}", ['title' => 'Hack'], $headers)->assertNotFound();
        $this->deleteJson("/api/v1/recipes/{$foreign->id}", [], $headers)->assertNotFound();
    }

    public function test_lines_from_the_app_become_ingredients_everywhere(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];
        $id = $this->postJson('/api/v1/recipes', ['title' => 'Kuchen', 'servings' => 2, 'ingredients' => ['Für den Teig:', '250 g Mehl', '2 Eier']], $headers)->assertCreated()
            ->assertJsonPath('data.ingredients.1', ['amount' => '250', 'unit' => 'g', 'name' => 'Mehl'])->json('data.id');
        $recipe = Recipe::findOrFail($id);
        $this->assertSame([['Für den Teig', '', true], ['Mehl', '500', false], ['Eier', '4', false]], array_map(fn (array $row): array => [$row['name'], $row['amount'], $row['isSection']], $recipe->scaledIngredients(4)));

        // What did not change keeps its row: the heading and a unit nobody knows.
        $recipe->update(['ingredients' => [['name' => 'Belag', 'isSection' => true], ['amount' => '1', 'unit' => 'Kugel', 'name' => 'Mozzarella']]]);
        $this->putJson("/api/v1/recipes/{$id}", ['ingredients' => ['Belag', '1 Kugel Mozzarella', '3 Tomaten']], $headers)->assertOk();
        // MySQL keeps JSON keys in its own order.
        $this->assertEquals([['name' => 'Belag', 'isSection' => true], ['amount' => '1', 'unit' => 'Kugel', 'name' => 'Mozzarella'], ['amount' => '3', 'unit' => '', 'name' => 'Tomaten']], $recipe->refresh()->ingredients);

        // Recipes saved as lines before are read as well, also in the form of the browser.
        $recipe->update(['ingredients' => ['250 g Mehl']]);
        $this->actingAs($user);
        Volt::test('recipes.form', ['recipe' => $id])->assertSet('ingredients.0.name', 'Mehl')->call('save');
        $this->assertEquals([['amount' => '250', 'unit' => 'g', 'name' => 'Mehl']], $recipe->refresh()->ingredients);
    }

    public function test_recipes_shared_by_another_household_are_not_changed_or_deleted(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$friend, $other] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $recipe = Recipe::factory()->create(['household_id' => $other->id, 'created_by' => $friend->id, 'title' => 'Omas Kuchen', 'source_url' => 'https://rezepte.example/kuchen']);
        $group = ShareGroup::factory()->create(['name' => 'Freunde', 'created_by' => $friend->id]);
        $group->members()->create(['user_id' => $user->id, 'role' => ShareGroup::ROLE_MEMBER]);
        $recipe->shareGroups()->attach($group, ['shared_by' => $friend->id]);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $this->getJson("/api/v1/recipes/{$recipe->id}", $headers)->assertOk();
        $this->putJson("/api/v1/recipes/{$recipe->id}", ['title' => 'Meiner'], $headers)->assertForbidden();
        $this->postJson("/api/v1/recipes/{$recipe->id}/nutrition", ['from' => 'page'], $headers)->assertForbidden();
        $this->deleteJson("/api/v1/recipes/{$recipe->id}", [], $headers)->assertForbidden();
        $this->assertSame('Omas Kuchen', $recipe->fresh()?->title);
    }

    public function test_recipe_cover_image_is_listed_and_served(): void
    {
        Storage::fake(Recipe::IMAGE_DISK);
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        Storage::disk(Recipe::IMAGE_DISK)->put('recipes/cover.jpg', 'imagedata');
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'image_path' => 'recipes/cover.jpg']);

        $this->getJson('/api/v1/recipes', $headers)->assertOk()->assertJsonPath('data.0.image_path', "/recipes/{$recipe->id}/image");
        $this->get("/api/v1/recipes/{$recipe->id}/image", $headers)->assertOk();
    }

    public function test_nutrition_is_taken_from_the_original_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'source_url' => 'https://rezepte.example/suppe', 'nutrition' => null]);
        $this->mock(RecipeImporter::class, fn (MockInterface $importer) => $importer->shouldReceive('nutritionFromUrl')->twice()->andReturn(['calories' => 320.0], []));

        $this->getJson("/api/v1/recipes/{$recipe->id}", $headers)->assertOk()->assertJsonPath('data.nutrition_source', true);
        $this->postJson("/api/v1/recipes/{$recipe->id}/nutrition", ['from' => 'page'], $headers)->assertOk()->assertJsonPath('data.nutrition.calories', 320)->assertJsonPath('data.nutrition_source', false);
        // A page without values changes nothing.
        $this->postJson("/api/v1/recipes/{$recipe->id}/nutrition", ['from' => 'page'], $headers)->assertUnprocessable();
        $this->assertEquals(320, $recipe->refresh()->nutrition['calories']);
        $this->postJson('/api/v1/recipes/'.Recipe::factory()->create()->id.'/nutrition', ['from' => 'page'], $headers)->assertNotFound();
    }
}
