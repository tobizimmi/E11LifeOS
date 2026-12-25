<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\RecipeNote;
use App\Models\User;
use App\Support\MealPlanBuilder;
use App\Support\MealSuggestions;
use App\Support\PdfTheme;
use App\Support\RecipeMeals;
use App\Support\RecipePdfLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RecipeMealsAndNotesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recipe(string $title, array $attributes = []): Recipe
    {
        return Recipe::factory()->for($this->household)->create(['title' => $title, 'created_by' => $this->user->id] + $attributes);
    }

    public function test_notes_are_only_visible_to_their_author(): void
    {
        $recipe = $this->recipe('Lasagne');
        $page = Volt::test('recipes.notes', ['recipeId' => $recipe->id])->set('body', 'Weniger Salz')->call('add')->assertHasNoErrors()->assertSee('Weniger Salz');
        $note = RecipeNote::sole();
        $page->call('edit', $note->id)->set('editBody', 'Viel weniger Salz')->call('save')->assertSee('Viel weniger Salz')
            ->call('delete', $note->id)->assertDontSee('Viel weniger Salz')->call('undo')->assertSee('Viel weniger Salz');

        $note = RecipeNote::sole();
        $partner = $this->addMemberTo($this->household);
        $this->actingAs($partner);
        $this->get(route('recipes.show', $recipe))->assertOk()->assertDontSee('Viel weniger Salz');

        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $partner->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $this->getJson("/api/v1/recipes/{$recipe->id}", $headers)->assertOk()->assertJsonPath('data.notes', []);
        $this->putJson("/api/v1/recipes/{$recipe->id}/notes/{$note->id}", ['body' => 'x'], $headers)->assertNotFound();
        $this->deleteJson("/api/v1/recipes/{$recipe->id}/notes/{$note->id}", [], $headers)->assertNotFound();
        $own = $this->postJson("/api/v1/recipes/{$recipe->id}/notes", ['body' => 'Mehr Käse'], $headers)->assertCreated()->json('data.id');
        $this->getJson("/api/v1/recipes/{$recipe->id}", $headers)->assertJsonPath('data.notes.0.body', 'Mehr Käse')->assertJsonCount(1, 'data.notes');
        $this->deleteJson("/api/v1/recipes/{$recipe->id}/notes/{$own}", [], $headers)->assertOk();
        $this->assertSame('Viel weniger Salz', $note->refresh()->body);
    }

    /**
     * @param  list<string>  $meals
     */
    #[DataProvider('titles')]
    public function test_the_meal_is_read_from_the_title_unless_chosen(string $title, array $meals): void
    {
        $this->assertSame($meals, RecipeMeals::of($this->recipe($title)));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function titles(): array
    {
        return [
            'dip' => ['Kräuterquark-Dip', ['side']],
            'sauce' => ['Knoblauchsoße', ['side']],
            'dish with sauce' => ['Nudeln mit Tomatensoße', ['lunch', 'dinner']],
            'rice is no ice cream' => ['Gebratener Reis', ['lunch', 'dinner']],
            'breakfast' => ['Overnight Oats mit Beeren', ['breakfast']],
            'cake' => ['Apfelkuchen', ['snack']],
            'savoury cake' => ['Zwiebelkuchen', ['lunch', 'dinner']],
        ];
    }

    public function test_the_choice_in_the_form_and_the_category_decide(): void
    {
        $recipe = $this->recipe('Omas Bestes');
        $category = RecipeCategory::create(['household_id' => $this->household->id, 'name' => 'Frühstück']);
        $recipe->categories()->attach($category);
        $this->assertSame(['breakfast'], RecipeMeals::of($recipe->fresh()));

        Volt::test('recipes.form', ['recipe' => $recipe->id])->assertSet('mealTypes', ['breakfast'])
            ->set('mealTypes', ['nonsense'])->call('save')->assertHasErrors('mealTypes.0')
            ->set('mealTypes', ['dinner', 'breakfast'])->call('save')->assertHasNoErrors();
        $this->assertSame(['breakfast', 'dinner'], $recipe->fresh()->meal_types);
    }

    public function test_the_week_suggestion_only_uses_recipes_that_suit_the_meal(): void
    {
        $porridge = $this->recipe('Porridge');
        $this->recipe('Hummus');
        $curry = $this->recipe('Curry');

        $this->assertSame([$porridge->id], collect(MealSuggestions::forDates($this->user, $this->household->id, ['2026-12-08', '2026-12-09'], mealType: 'breakfast'))->pluck('recipe.id')->all());
        $this->assertSame([$curry->id], collect(MealSuggestions::forDates($this->user, $this->household->id, ['2026-12-08', '2026-12-09'], mealType: 'dinner'))->pluck('recipe.id')->all());
    }

    public function test_the_ai_planner_links_own_recipes_but_never_foreign_ones(): void
    {
        $curry = $this->recipe('Curry');
        $this->recipe('Porridge');
        $secret = Recipe::factory()->for($this->household)->privateTo($this->addMemberTo($this->household))->create(['title' => 'Geheim']);

        $this->assertSame([[$curry->id, ['lunch', 'dinner']]], array_map(fn (array $row): array => [$row['id'], $row['meals']], MealPlanBuilder::cookbookFor($this->user, $this->household->id, ['dinner'])));

        $result = ['recipes' => [
            ['day' => 1, 'meal_type' => 'dinner', 'title' => 'Curry', 'cookbook_id' => $curry->id, 'servings' => 3],
            ['day' => 2, 'meal_type' => 'breakfast', 'title' => 'Neue Idee', 'cookbook_id' => $secret->id, 'ingredients' => [], 'instructions' => []],
        ]];
        $saved = MealPlanBuilder::createRecipes($this->user, $this->household->id, $result);
        MealPlanBuilder::addToPlan($this->user, $this->household->id, today()->startOfWeek(), $result, $saved);

        $this->assertSame(1, MealPlanBuilder::keptCount($saved));
        $this->assertSame($curry->id, MealPlan::where('title', 'Curry')->sole()->recipe_id);
        $new = MealPlan::where('title', 'Neue Idee')->sole()->recipe;
        $this->assertNotSame($secret->id, $new->id);
        $this->assertSame(['breakfast'], $new->meal_types);
    }

    public function test_a_dish_moves_to_another_day_and_back(): void
    {
        $entry = MealPlan::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'date' => '2026-12-08', 'meal_type' => 'dinner', 'title' => 'Pizza']);

        $page = Volt::test('recipes.plan')->call('moveEntry', $entry->id, '2026-12-11')->assertDispatched('toast');
        $this->assertSame('2026-12-11', $entry->refresh()->date->toDateString());
        $page->call('undoMove')->call('undoMove');
        $this->assertSame('2026-12-08', $entry->refresh()->date->toDateString());
        $page->call('moveEntry', $entry->id, 'morgen');
        $this->assertSame('2026-12-08', $entry->refresh()->date->toDateString());
    }

    public function test_the_pdf_leaves_no_hole_and_keeps_short_recipes_on_one_page(): void
    {
        $steps = fn (int $count): array => array_fill(0, $count, ['text' => 'Alles gut verrühren und bei mittlerer Hitze etwa zehn Minuten köcheln lassen, dabei gelegentlich umrühren.']);
        $ingredients = array_fill(0, 12, ['amount' => '100', 'unit' => 'g', 'name' => 'Karotten, fein gewürfelt']);

        $short = $this->recipe('Kurz', ['ingredients' => $ingredients, 'instructions' => $steps(12), 'nutrition' => ['calories' => 500, 'protein' => 20], 'source_url' => 'https://example.test/kurz']);
        $this->assertSame(1, RecipePdfLayout::pages((string) $this->get(route('recipes.pdf', $short))->assertOk()->getContent()));

        // Long recipes continue on page two, and the first page holds steps already.
        $long = $this->recipe('Lang', ['ingredients' => $ingredients, 'instructions' => $steps(30)]);
        $this->assertSame(2, RecipePdfLayout::pages((string) $this->get(route('recipes.pdf', $long))->assertOk()->getContent()));

        // A box longer than the page would run off it: then the ingredients go above the steps.
        $layout = PdfTheme::defaults('recipe');
        $this->assertTrue(RecipePdfLayout::ingredientsFitBesideSteps($short, $short->scaledIngredients(), $layout, false));
        $this->assertFalse(RecipePdfLayout::ingredientsFitBesideSteps($short, array_fill(0, 40, $short->scaledIngredients()[0]), $layout, false));
    }
}
