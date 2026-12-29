<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\Recipe;
use App\Models\SavingsGoal;
use App\Models\Space;
use App\Models\TrashEntry;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Support\Admin\HouseholdAdmin;
use App\Support\Trash;
use App\Support\UndoDelete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Deleted things stay in the trash for 30 days, with their files and everything that went with them.
 */
class TrashTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('secure');
        Storage::fake('local');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->household->setAddon('recipes', true);
        $this->actingAs($this->user);
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function entry(array $values): Item
    {
        return Item::factory()->create($values + ['household_id' => $this->household->id, 'created_by' => $this->user->id, 'visibility' => Item::VISIBILITY_SHARED]);
    }

    public function test_a_recipe_comes_back_with_its_pictures(): void
    {
        Storage::disk('local')->put('recipes/1/a.jpg', 'Bild A');
        Storage::disk('local')->put('recipes/1/b.jpg', 'Bild B');
        $recipe = Recipe::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => 'Brot', 'image_path' => 'recipes/1/a.jpg', 'additional_images' => ['recipes/1/b.jpg']]);
        $before = $recipe->fresh()?->getAttributes();

        Volt::test('recipes.show', ['recipe' => $recipe->id])->call('delete');
        $this->assertModelMissing($recipe);
        Storage::disk('local')->assertMissing(['recipes/1/a.jpg', 'recipes/1/b.jpg']);

        $entry = TrashEntry::sole();
        Volt::test('trash.index')->assertSee('Brot')->assertSee('2 Dateien')->call('restore', $entry->id)->assertSee('Der Papierkorb ist leer.');

        $this->assertEquals($before, $recipe->fresh()?->getAttributes());
        $this->assertSame(['Bild A', 'Bild B'], [Storage::disk('local')->get('recipes/1/a.jpg'), Storage::disk('local')->get('recipes/1/b.jpg')]);
        $this->assertSame([], Storage::disk('local')->allFiles('trash'));
        $this->assertSame([], Storage::disk('secure')->allFiles('trash'));
    }

    public function test_a_whole_table_comes_back_with_entries_files_and_undo(): void
    {
        $table = Collection::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Bücher']);
        $entries = collect(range(1, 3))->map(fn (int $n): Item => $this->entry(['collection_id' => $table->id, 'type' => Item::TYPE_ENTRY, 'title' => "Buch $n", 'content' => ['body' => "Text $n"]]));
        Storage::disk('secure')->put('attachments/x.pdf', 'Datei');
        $file = Attachment::create(['household_id' => $this->household->id, 'item_id' => $entries[1]->id, 'created_by' => $this->user->id, 'path' => 'attachments/x.pdf', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 5]);

        $token = UndoDelete::delete($this->user, $table);
        $this->assertSame(0, Item::whereKey($entries->pluck('id'))->count());
        $this->assertSame([3, 1], [TrashEntry::sole()->parts, TrashEntry::sole()->files]);
        Storage::disk('secure')->delete('attachments/x.pdf');

        $this->assertTrue(UndoDelete::restore($this->user, (string) $token));
        $this->assertSame(['Buch 1', 'Buch 2', 'Buch 3'], Item::where('collection_id', $table->id)->orderBy('id')->pluck('title')->all());
        $this->assertModelExists($file);
        $this->assertSame('Datei', Storage::disk('secure')->get('attachments/x.pdf'));
        $this->assertSame(0, TrashEntry::count());
    }

    public function test_a_part_needs_what_it_belongs_to_but_not_what_it_points_to(): void
    {
        $trip = Trip::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => 'Rom']);
        $stop = TripStop::factory()->create(['trip_id' => $trip->id, 'title' => 'Forum']);
        $stop->delete();
        $trip->delete();
        [$ofTrip, $ofStop] = [TrashEntry::where('kind', 'Trip')->sole(), TrashEntry::where('kind', 'TripStop')->sole()];
        $this->assertFalse(Trash::restore($ofStop));
        $this->assertTrue(Trash::restore($ofTrip));
        $this->assertTrue(Trash::restore($ofStop));

        $space = Space::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id]);
        $page = $this->entry(['type' => Item::TYPE_NOTE, 'title' => 'Seite', 'space_id' => $space->id]);
        $page->delete();
        Trash::without(fn () => $space->delete());
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $this->assertNull($page->fresh()?->space_id);
    }

    public function test_the_household_sees_what_was_shared_and_nobody_else_does(): void
    {
        $shared = $this->entry(['type' => Item::TYPE_NOTE, 'title' => 'Gemeinsam']);
        $private = $this->entry(['type' => Item::TYPE_NOTE, 'title' => 'Geheim', 'visibility' => Item::VISIBILITY_PRIVATE]);
        $goal = SavingsGoal::factory()->create(['user_id' => $this->user->id, 'name' => 'Boot']);
        foreach ([$shared, $private, $goal] as $record) {
            $record->delete();
        }
        [$ofShared, $ofPrivate] = TrashEntry::orderBy('id')->get();

        $this->signIn($this->addMemberTo($this->household));
        $this->getJson('/api/v1/trash')->assertOk()->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.title', 'Gemeinsam')->assertJsonPath('data.entries.0.mine', false);
        $this->deleteJson("/api/v1/trash/{$ofShared->id}")->assertNotFound();
        $this->postJson("/api/v1/trash/{$ofPrivate->id}/restore")->assertNotFound();
        $this->postJson("/api/v1/trash/{$ofShared->id}/restore")->assertOk();
        $this->assertModelExists($shared);

        [$stranger] = $this->memberWithHousehold();
        $this->signIn($stranger);
        $this->getJson('/api/v1/trash')->assertOk()->assertJsonCount(0, 'data.entries');

        $this->signIn($this->user);
        $this->assertEqualsCanonicalizing(['Geheim', 'Boot'], array_column($this->getJson('/api/v1/trash')->json('data.entries'), 'title'));
        $this->deleteJson("/api/v1/trash/{$ofPrivate->id}")->assertOk();
        $this->assertModelMissing($ofPrivate);
    }

    public function test_protected_areas_stay_hidden_while_they_are_closed(): void
    {
        SavingsGoal::factory()->create(['user_id' => $this->user->id, 'name' => 'Boot'])->delete();
        $table = Collection::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Verträge', 'protected' => true]);
        $this->entry(['collection_id' => $table->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Strom'])->delete();
        $this->assertSame(['finance', 'finance'], TrashEntry::pluck('area')->all());

        config(['security.require_vault' => true]);
        $this->signIn($this->user);
        $this->getJson('/api/v1/trash')->assertDontSee('Boot')->assertDontSee('Strom');
    }

    public function test_after_thirty_days_and_with_the_household_it_is_gone_for_good(): void
    {
        Storage::disk('local')->put('recipes/1/a.jpg', 'Bild');
        Recipe::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => 'Alt', 'image_path' => 'recipes/1/a.jpg'])->delete();
        $this->travel(29)->days();
        $this->artisan('trash:prune')->assertSuccessful();
        $this->assertSame(1, TrashEntry::count());
        $this->travel(2)->days();
        $this->artisan('trash:prune')->assertSuccessful();
        $this->assertSame([0, [], []], [TrashEntry::count(), Storage::disk('local')->allFiles('trash'), Storage::disk('secure')->allFiles('trash')]);

        $this->entry(['type' => Item::TYPE_NOTE, 'title' => 'Seite']);
        HouseholdAdmin::delete(User::factory()->create(['is_admin' => true]), $this->household, false);
        $this->assertSame([], Storage::disk('secure')->allFiles('trash'));
    }

    public function test_nothing_is_kept_of_an_empty_page_or_a_closed_account(): void
    {
        $this->entry(['type' => Item::TYPE_NOTE, 'title' => '', 'content' => null])->delete();
        $this->entry(['type' => Item::TYPE_NOTE, 'title' => 'Privat', 'visibility' => Item::VISIBILITY_PRIVATE]);
        $this->user->delete();

        $this->assertSame(0, TrashEntry::count());
        $this->assertSame([], Storage::disk('secure')->allFiles('trash'));
    }
}
