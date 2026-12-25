<?php

namespace Tests\Feature;

use App\Models\Cookbook;
use App\Models\Household;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\User;
use App\Support\CookbookPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class CookbookBuilderTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function recipe(string $title, ?RecipeCategory $category = null, array $with = []): Recipe
    {
        $recipe = Recipe::factory()->for($this->household)->create(['title' => $title] + $with);

        if ($category) {
            $recipe->categories()->attach($category);
        }

        return $recipe;
    }

    private function category(string $name, int $position): RecipeCategory
    {
        return RecipeCategory::create(['household_id' => $this->household->id, 'name' => $name, 'position' => $position]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function printed(): array
    {
        $plan = CookbookPlan::for($this->user, $this->household->id, Cookbook::sole()->settings);

        return collect($plan->parts())->flatten(1)->mapWithKeys(fn (array $chapter): array => [(string) $chapter['title'] => $chapter['recipes']->pluck('title')->all()])->all();
    }

    public function test_chapters_follow_the_categories_and_the_members_changes(): void
    {
        [$soups, $cakes] = [$this->category('Suppen', 1), $this->category('Kuchen', 2)];
        $this->recipe('Linsensuppe', $soups)->categories()->attach($cakes); // In two categories, printed once.
        $this->recipe('Apfelkuchen', $cakes);
        $cheese = $this->recipe('Käsekuchen', $cakes);
        $this->recipe('Brot');
        $this->recipe('Archiviert', $soups, ['archived_at' => now()]);

        $component = Volt::test('recipes.cookbook')->assertSee('4 Rezepte')->assertSee('in 3 Kapiteln');
        $this->assertSame(['Suppen' => ['Linsensuppe'], 'Kuchen' => ['Apfelkuchen', 'Käsekuchen'], 'Weitere Rezepte' => ['Brot']], $this->printed());

        $component->call('moveChapter', 'c'.$cakes->id, 0)->call('renameChapter', 'c'.$cakes->id, 'Süßes')->call('toggleChapter', 'other')
            ->set('newChapter', 'Omas Klassiker')->call('addChapter');
        $own = Cookbook::sole()->settings['own'][0];
        $component->call('moveRecipe', $cheese->id, $own);
        $this->assertSame(['Süßes' => ['Apfelkuchen'], 'Suppen' => ['Linsensuppe'], 'Omas Klassiker' => ['Käsekuchen']], $this->printed());

        // New recipes find their chapter, a removed own chapter gives its recipes back.
        $this->recipe('Zwetschgenkuchen', $cakes);
        $component->call('removeChapter', $own)->call('toggleRecipe', $cheese->id)->assertSee('Weggelassen');
        $this->assertSame(['Süßes' => ['Apfelkuchen', 'Zwetschgenkuchen'], 'Suppen' => ['Linsensuppe']], $this->printed());
    }

    public function test_recipes_are_grouped_by_meal_and_time(): void
    {
        $this->recipe('Porridge', with: ['meal_types' => ['breakfast'], 'prep_time' => 5, 'cook_time' => 5]);
        $this->recipe('Gulasch', with: ['meal_types' => ['lunch', 'dinner'], 'prep_time' => 30, 'cook_time' => 120]);
        $this->recipe('Hummus', with: ['meal_types' => ['side'], 'prep_time' => null, 'cook_time' => null]);

        $component = Volt::test('recipes.cookbook')->set('group', 'meal');
        $this->assertSame(['Frühstück' => ['Porridge'], 'Hauptgerichte' => ['Gulasch'], 'Beilagen & Dips' => ['Hummus']], $this->printed());
        $component->set('group', 'time');
        $this->assertSame(['Bis 30 Minuten' => ['Porridge'], 'Länger als eine Stunde' => ['Gulasch'], 'Weitere Rezepte' => ['Hummus']], $this->printed());
        $component->set('group', 'quatsch')->assertSet('group', 'category');
    }

    public function test_a_large_book_comes_complete_in_parts_with_page_numbers(): void
    {
        $soups = $this->category('Suppen', 1);
        Recipe::factory()->count(61)->for($this->household)->create()->each(fn (Recipe $recipe) => $recipe->categories()->attach($soups));
        Volt::test('recipes.cookbook')->assertSee('PDF Teil 1')->assertSee('PDF Teil 2')->assertDontSee('PDF Teil 3');
        $book = Cookbook::sole();

        $response = $this->get(route('recipes.cookbook', ['book' => $book->id, 'part' => 2]))->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('-2.pdf', (string) $response->headers->get('Content-Disposition'));
        // Cover, contents, chapter page, one recipe, index.
        $this->assertSame(5, preg_match_all('#/Type /Page\b(?!s)#', $response->getContent()));
        $this->get(route('recipes.cookbook', ['book' => $book->id, 'part' => 3]))->assertNotFound();

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger)->get(route('recipes.cookbook', ['book' => $book->id]))->assertNotFound();
        $this->assertSame([], CookbookPlan::for($stranger, $stranger->currentHousehold()->id, ['scope' => 'ids', 'ids' => Recipe::pluck('id')->all()])->parts());
    }

    public function test_a_selection_from_the_list_opens_as_a_book_of_its_own(): void
    {
        [$first, $second] = [$this->recipe('Eins'), $this->recipe('Zwei')];

        $this->get(route('recipes.cookbook.plan', ['ids' => $first->id]))->assertOk()->assertSee('Ausgewählte Rezepte')->assertSee('1 Rezept');
        $this->get(route('recipes.cookbook.plan', ['ids' => $second->id]))->assertOk();
        $this->assertSame([$second->id], Cookbook::sole()->settings['ids']);
        $this->get(route('recipes.index'))->assertSee(route('recipes.cookbook.plan'), false);
    }
}
