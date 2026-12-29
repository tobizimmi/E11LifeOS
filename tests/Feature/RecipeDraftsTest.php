<?php

namespace Tests\Feature;

use App\Models\Recipe;
use App\Models\RecipeDraft;
use App\Models\TrashEntry;
use App\Support\RecipeAi;
use App\Support\RecipeImages;
use App\Support\Trash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RecipeDraftsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['services.anthropic.key' => 'test-key']);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(bool $hasList = true): array
    {
        return ['found' => true, 'title' => 'Zimtschnecken', 'description' => '', 'servings' => 15, 'prepTime' => 30, 'cookTime' => 35,
            'ingredients' => $hasList ? [['amount' => '21', 'unit' => 'g', 'name' => 'Hefe', 'isSection' => false]] : [['amount' => '', 'unit' => '', 'name' => 'Hefe', 'isSection' => false]],
            'steps' => ['Kneten.'], 'nutrition' => [], 'hasIngredientList' => $hasList, 'unclear' => []];
    }

    public function test_photos_chosen_one_after_another_are_all_read(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $this->mock(RecipeAi::class, fn (MockInterface $ai) => $ai->shouldReceive('extractFromImages')->once()->withArgs(fn (array $images): bool => count($images) === 2)->andReturn($this->answer()));

        Volt::test('recipes.import')->set('source', 'photo')
            ->set('photos', [UploadedFile::fake()->image('seite1.jpg')])
            ->set('photos', [UploadedFile::fake()->image('falsch.jpg')])
            ->set('photos', [UploadedFile::fake()->image('seite2.jpg')])
            ->assertCount('photos', 3)->assertSee('3 Fotos gewählt')
            ->call('removePhoto', 1)->assertCount('photos', 2)
            ->call('import')->assertHasNoErrors()->assertRedirect(route('recipes.create', ['draft' => RecipeDraft::sole()->id]));
    }

    public function test_a_missing_page_with_the_ingredients_is_pointed_out(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $this->mock(RecipeAi::class, fn (MockInterface $ai) => $ai->shouldReceive('extractFromImages')->andReturn($this->answer(false)));

        Volt::test('recipes.import')->set('source', 'photo')->set('photos', [UploadedFile::fake()->image('seite2.jpg')])->call('import');
        Volt::test('recipes.form', ['draftId' => RecipeDraft::sole()->id])->assertSee('Auf dem Foto ist keine Zutatenliste')->assertSet('ingredients.0.name', 'Hefe');
    }

    public function test_an_import_survives_reloading_until_it_is_saved(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $image = RecipeImages::store(UploadedFile::fake()->image('foto.jpg'), $household->id);
        $draft = RecipeDraft::fromImport($this->answer() + ['imagePath' => $image, 'sourceType' => 'IMAGE'], $household->id, $user->id);

        Volt::test('recipes.form', ['draftId' => $draft->id])->assertSet('title', 'Zimtschnecken')->set('title', 'Sallys Zimtschnecken')->call('keepDraft');
        Volt::test('recipes.index')->assertSee('Entwürfe')->assertSee('Sallys Zimtschnecken');

        // Opened again after reloading, then saved; a late call does not begin a new draft.
        Volt::test('recipes.form', ['draftId' => $draft->id])->assertSet('title', 'Sallys Zimtschnecken')->assertSet('ingredients.0.amount', '21')
            ->call('save')->assertHasNoErrors()->call('keepDraft');
        $recipe = Recipe::sole();
        $this->assertSame([$image, 'IMAGE', 15], [$recipe->image_path, $recipe->source_type, $recipe->servings]);
        Storage::disk('local')->assertExists($image);
        $this->assertSame([0, 0], [RecipeDraft::count(), TrashEntry::count()]);
    }

    public function test_a_begun_recipe_is_kept_and_a_discarded_one_comes_back_from_the_trash(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        $form = Volt::test('recipes.form')->call('keepDraft');
        $this->assertSame(0, RecipeDraft::count());
        $form->set('title', 'Omas Kuchen')->set('steps.0', 'Rühren')->call('keepDraft')->set('steps.0', 'Rühren und backen')->call('keepDraft');
        $draft = RecipeDraft::sole();
        $this->assertSame('Rühren und backen', $draft->data['steps'][0]);

        // Another member neither sees nor changes it.
        $this->actingAs($this->addMemberTo($household));
        Volt::test('recipes.index')->assertDontSee('Omas Kuchen')->call('discardDraft', $draft->id);
        Volt::test('recipes.form', ['draftId' => $draft->id])->assertSet('title', '');
        $this->assertSame(1, RecipeDraft::count());

        $this->actingAs($user);
        Volt::test('recipes.index')->call('discardDraft', $draft->id)->assertDontSee('Omas Kuchen');
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $this->assertSame('Omas Kuchen', RecipeDraft::sole()->title);
    }

    public function test_the_uploaded_pages_stay_with_the_recipe_for_the_household_only(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        [$stranger] = $this->memberWithHousehold();
        $mate = $this->addMemberTo($household);
        $this->mock(RecipeAi::class, function (MockInterface $ai): void {
            $ai->shouldReceive('extractFromImages')->andReturn($this->answer());
            $ai->shouldReceive('extractFromPdf')->andReturn($this->answer());
        });
        $disk = Storage::disk('local');
        $this->actingAs($user);

        Volt::test('recipes.import')->set('source', 'photo')->set('photos', [UploadedFile::fake()->image('eins.jpg', 1200, 900), UploadedFile::fake()->image('zwei.jpg')])->call('import');
        $draft = RecipeDraft::sole();
        $this->assertCount(2, $draft->original_images);
        $form = Volt::test('recipes.form', ['draftId' => $draft->id])->assertSee('Original des Imports');
        $this->get(route('recipes.draft-original', [$draft, 0]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($mate)->get(route('recipes.draft-original', [$draft, 0]))->assertNotFound();

        $this->actingAs($user);
        $form->call('save')->assertHasNoErrors();
        $recipe = Recipe::sole();
        $this->assertSame($draft->original_images, $recipe->original_images);
        array_map($disk->assertExists(...), $recipe->original_images);
        $this->get(route('recipes.show', $recipe))->assertOk()->assertSee('Original des Imports');
        $this->actingAs($mate)->get(route('recipes.original', [$recipe, 1]))->assertOk();
        $this->actingAs($stranger)->get(route('recipes.original', [$recipe, 1]))->assertNotFound();

        // A copy has files of its own; one page can be removed; the rest goes with the recipe.
        $this->actingAs($user);
        $copy = $recipe->duplicateFor($user);
        $this->assertCount(2, $copy->original_images);
        $this->assertSame([], array_intersect($copy->original_images, $recipe->original_images));
        [$first, $second] = $recipe->original_images;
        Volt::test('recipes.show', ['recipe' => $recipe->id])->call('removeOriginal', 0);
        $disk->assertMissing($first);
        $this->assertSame([$second], $recipe->refresh()->original_images);
        $recipe->delete();
        $disk->assertMissing($second);
        array_map($disk->assertExists(...), $copy->original_images);
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $disk->assertExists($second);

        // From the app, here a PDF.
        $this->app['auth']->forgetGuards();
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $id = $this->post('/api/v1/recipes/import', ['source' => 'pdf', 'pdf' => UploadedFile::fake()->createWithContent('rezept.pdf', "%PDF-1.4\nx")], ['Accept' => 'application/json'])->assertCreated()->json('data.ids.0');
        $this->getJson("/api/v1/recipes/{$id}")->assertOk()->assertJsonPath('data.originals', [['pdf' => true, 'path' => "/recipes/{$id}/originals/0"]]);
        $this->assertSame("%PDF-1.4\nx", $this->get("/api/v1/recipes/{$id}/originals/0")->assertOk()->assertHeader('Content-Type', 'application/pdf')->streamedContent());
    }
}
