<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Household;
use App\Models\Recipe;
use App\Models\ShareGroup;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\Shopping\MyLists;
use App\Support\SmartCapture;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Shopping lists another household shares: an invitation first, then the same view, and a standard list.
 */
class MyShoppingListsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $owner;

    private User $friend;

    private Household $home;

    private Household $other;

    private ShoppingList $party;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->home] = $this->memberWithHousehold();
        [$this->friend, $this->other] = $this->memberWithHousehold();
        $this->party = ShoppingList::create(['household_id' => $this->home->id, 'name' => 'Grillfest', 'icon' => '🎉', 'created_by' => $this->owner->id]);
        ShoppingListEntry::create(['household_id' => $this->home->id, 'shopping_list_id' => $this->party->id, 'label' => 'Kohle', 'quantity' => '3 kg', 'note' => 'Buche']);
        $this->party->reminders()->create(['text' => 'Pfand mitnehmen']);
        ShoppingList::defaultFor($this->other->id);
    }

    private function share(): void
    {
        $group = ShareGroup::create(['name' => 'Freunde', 'icon' => '👥', 'created_by' => $this->owner->id]);
        $group->users()->attach([$this->owner->id => ['role' => 'owner'], $this->friend->id => ['role' => 'member']]);
        $this->party->shares()->create(['share_group_id' => $group->id, 'shared_by' => $this->owner->id]);
        $this->friend->refresh();
    }

    public function test_an_accepted_list_stands_with_the_own_ones_and_looks_the_same(): void
    {
        $this->share();
        $this->assertSame(1, $this->friend->notifications()->count());
        $this->assertSame(0, $this->owner->notifications()->count());
        $this->assertCount(1, MyLists::shown($this->friend, $this->other->id));

        $page = Volt::actingAs($this->friend)->test('shopping-list.index')->assertSee('teilt die Einkaufsliste')->call('acceptList', $this->party->id)
            ->assertDontSee('teilt die Einkaufsliste')->assertSee('3 kg')->assertSee('Buche')->assertSee('Pfand mitnehmen')->assertDontSee('Einkauf einplanen?');
        $this->assertSame(['Grillfest'], MyLists::shown($this->friend, $this->other->id)->where('household_id', $this->home->id)->pluck('name')->all());

        $entry = $this->party->entries()->sole();
        $page->call('startEdit', $entry->id)->set('edit.quantity', '5 kg')->call('saveEdit')->assertHasNoErrors()
            ->call('delete', $entry->id)->call('undoDelete')->call('declineList', $this->party->id)->assertSet('listId', ShoppingList::defaultFor($this->other->id)->id);
        $back = $this->party->entries()->sole();
        $this->assertSame(['5 kg', $this->home->id], [$back->quantity, $back->household_id]);
    }

    public function test_a_list_with_the_same_name_is_asked_for_and_never_takes_the_place_of_the_own_one(): void
    {
        $this->owner->update(['name' => 'Anna']);
        $mine = ShoppingList::defaultFor($this->other->id);
        ShoppingListEntry::create(['household_id' => $this->other->id, 'shopping_list_id' => $mine->id, 'label' => 'Eigenes Brot']);
        $this->party->update(['name' => $mine->name]);
        $this->share();

        // Opened from the group: the own list stays, the other one only asks.
        $page = Volt::actingAs($this->friend)->withQueryParams(['list' => $this->party->id])->test('shopping-list.index')
            ->assertSet('listId', $mine->id)->assertSee('Eigenes Brot')->assertDontSee('Kohle')->assertSee('teilt die Einkaufsliste');
        $page->call('selectList', $this->party->id)->assertSet('listId', $mine->id)->assertDontSee('Kohle');

        $page->call('declineList', $this->party->id)->assertDontSee('teilt die Einkaufsliste')
            ->call('selectList', $this->party->id)->assertSee('teilt die Einkaufsliste')->assertDontSee('Kohle');

        $page->call('acceptList', $this->party->id)->assertSee('Kohle')->assertSee($mine->name.' · Anna')
            ->call('selectList', $mine->id)->assertSee('Eigenes Brot')->assertDontSee('Kohle');
        $this->assertSame(1, $mine->entries()->count());
    }

    public function test_taking_the_tick_away_ends_the_access_at_once(): void
    {
        $this->share();
        MyLists::accept($this->friend, $this->party);
        $mine = ShoppingList::defaultFor($this->other->id);
        $entry = $this->party->entries()->sole();
        $page = Volt::actingAs($this->friend)->test('shopping-list.index')->call('selectList', $this->party->id)->assertSee('Kohle');
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'))->getJson('/api/v1/shopping/lists')->assertJsonCount(2, 'data.lists');

        Volt::actingAs($this->owner)->test('sharing.panel', ['type' => 'shopping', 'id' => $this->party->id])->call('toggle', ShareGroup::sole()->id);

        // Also on a page that is still open, and in the app.
        $this->actingAs($this->friend);
        $page->call('$refresh')->assertDontSee('Kohle');
        $this->assertThrows(fn () => $page->call('toggle', $entry->id), ModelNotFoundException::class);
        Volt::test('shopping-list.index')->set('label', 'Senf')->call('add');
        $this->assertSame($mine->id, ShoppingListEntry::where('label', 'Senf')->sole()->shopping_list_id);
    }

    public function test_the_app_has_no_access_either_once_it_is_no_longer_shared(): void
    {
        $this->share();
        MyLists::accept($this->friend, $this->party);
        $entry = $this->party->entries()->sole();
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'))->getJson("/api/v1/shopping/lists/{$this->party->id}")->assertOk();
        $this->party->shares()->delete();

        $this->getJson('/api/v1/shopping/lists')->assertJsonCount(1, 'data.lists')->assertJsonCount(0, 'data.invitations');
        $this->postJson("/api/v1/shopping/lists/{$this->party->id}/entries", ['label' => 'X'])->assertNotFound();
        $this->putJson("/api/v1/shopping/entries/{$entry->id}", ['checked' => true])->assertNotFound();
        $this->postJson("/api/v1/shopping/{$entry->id}/toggle")->assertNotFound();
        $this->assertFalse($entry->fresh()->checked);
    }

    public function test_a_shared_list_says_who_added_what_and_when(): void
    {
        $this->owner->update(['name' => 'Anna']);
        $entry = $this->party->entries()->sole();
        $entry->forceFill(['created_by' => $this->owner->id, 'created_at' => today()->setTime(14, 5)])->save();
        Volt::actingAs($this->owner)->test('shopping-list.index')->call('selectList', $this->party->id)->assertDontSee('Anna, heute 14:05')
            ->call('startEdit', $entry->id)->assertSee('Eingetragen: Anna, heute 14:05');

        $this->share();
        MyLists::accept($this->friend, $this->party);
        Volt::actingAs($this->friend)->test('shopping-list.index')->call('selectList', $this->party->id)->assertSee('Anna, heute 14:05');
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'))->getJson("/api/v1/shopping/lists/{$this->party->id}")->assertOk()->assertJsonPath('data.items.0.by', 'Anna')->assertJsonPath('data.together', true);
    }

    public function test_only_the_owning_household_decides_about_the_list_itself(): void
    {
        $this->share();
        $mine = ShoppingList::defaultFor($this->other->id);
        $entry = $this->party->entries()->sole();
        MyLists::accept($this->friend, $this->party);
        $page = fn () => Volt::actingAs($this->friend)->test('shopping-list.index')->call('selectList', $this->party->id);

        foreach (['editList' => [], 'createShareLink' => [], 'revokeShareLink' => [], 'setShareLinkExpiry' => ['7'], 'setListStore' => [''], 'addNeed' => [], 'planTrip' => [today()->addDay()->toDateString()]] as $action => $parameters) {
            $page()->call($action, ...$parameters)->assertForbidden();
        }

        $page()->call('deleteList', $this->party->id)->assertNotFound();
        $page()->call('startEdit', $entry->id)->set('edit.list', (string) $mine->id)->call('saveEdit')->assertNotFound();
        $this->assertSame($this->party->id, $entry->fresh()->shopping_list_id);
        $this->assertNull($this->party->fresh()->share_token);
    }

    public function test_quick_items_go_to_the_standard_list_until_it_is_no_longer_shared(): void
    {
        $this->share();
        Volt::actingAs($this->friend)->test('shopping-list.index')->call('acceptList', $this->party->id)->call('makeStandard')->assertSee('Deine Standardliste');
        SmartCapture::capture($this->friend->refresh(), $this->other->id, 'Einkauf: Senf');
        $this->assertSame([$this->home->id, $this->party->id], array_values(ShoppingListEntry::where('label', 'Senf')->sole()->only(['household_id', 'shopping_list_id'])));

        // The pantry and the like never tell another household something.
        $this->assertSame($this->other->id, MyLists::ownStandard($this->friend, $this->other->id)->household_id);

        $this->party->shares()->delete();
        SmartCapture::capture($this->friend, $this->other->id, 'Einkauf: Ketchup');
        $this->assertSame($this->other->id, ShoppingListEntry::where('label', 'Ketchup')->sole()->household_id);
        Volt::actingAs($this->friend)->test('shopping-list.index')->assertDontSee('Grillfest')->call('selectList', $this->party->id)->assertNotFound();
    }

    public function test_the_ingredients_of_a_recipe_go_onto_a_chosen_shared_list(): void
    {
        $recipe = Recipe::factory()->create(['household_id' => $this->other->id, 'created_by' => $this->friend->id, 'title' => 'Fondue', 'servings' => 2, 'ingredients' => [['amount' => '400', 'unit' => 'g', 'name' => 'Gruyère', 'isSection' => false]]]);
        $this->share();
        $page = fn () => Volt::actingAs($this->friend)->test('recipes.show', ['recipe' => $recipe->id])->call('chooseIngredients');
        // The question stands below the ingredients, next to the button, where it is seen on a phone.
        $this->assertMatchesRegularExpression('/selectedIngredients" value=.*Auf welche Liste\?.*type="submit"/s', $page()->html());
        $page()->assertSee('Auf welche Liste?')->assertDontSee('Grillfest')->assertSee('1 geteilte Liste wartet auf deine Antwort')
            // Not accepted: nothing goes there.
            ->set('shoppingListId', $this->party->id)->call('addToShoppingList');
        $this->assertSame($this->other->id, ShoppingListEntry::where('label', 'Gruyère')->sole()->household_id);

        MyLists::accept($this->friend, $this->party);
        $page()->assertSee('Grillfest')->set('shoppingListId', $this->party->id)->assertSee('Auf „Grillfest · '.$this->owner->name.'“ setzen')->call('addToShoppingList');
        $this->assertTrue($this->party->entries()->where('label', 'Gruyère')->exists());
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'))->postJson('/api/v1/meal-plan/shopping', ['list_id' => 999999])->assertNotFound();
        $this->postJson('/api/v1/meal-plan/shopping', ['list_id' => $this->party->id])->assertOk();
    }

    public function test_the_app_accepts_chooses_and_changes(): void
    {
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'));
        $path = "/api/v1/shopping/lists/{$this->party->id}";
        $this->getJson($path)->assertNotFound();
        $this->putJson("$path/mine", ['standard' => true])->assertNotFound();
        $this->share();

        $this->getJson('/api/v1/shopping/lists')->assertOk()->assertJsonPath('data.invitations.0.name', 'Grillfest')->assertJsonCount(1, 'data.lists');
        $this->getJson($path)->assertNotFound();
        $this->putJson("$path/mine", ['standard' => true])->assertUnprocessable();
        $this->putJson("$path/mine", ['accepted' => true, 'standard' => true])->assertOk()->assertJsonPath('data.lists.0.name', 'Grillfest')->assertJsonPath('data.lists.0.household', $this->home->name)->assertJsonCount(0, 'data.invitations');
        $this->getJson('/api/v1/shopping')->assertOk()->assertJsonPath('data.items.0.quantity', '3 kg');
        $this->getJson($path)->assertOk()->assertJsonPath('data.notes.0.text', 'Pfand mitnehmen')->assertJsonMissingPath('data.trip');
        $id = $this->postJson('/api/v1/shopping', ['label' => 'Senf', 'quantity' => '2'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/shopping/entries/{$id}", ['quantity' => '4'])->assertOk()->assertJsonPath('data.quantity', '4');
        $this->putJson("/api/v1/shopping/entries/{$id}", ['list_id' => ShoppingList::defaultFor($this->other->id)->id])->assertUnprocessable();
        $this->postJson('/api/v1/shopping/notes', ['text' => 'Karte', 'list' => $this->party->id])->assertCreated();

        foreach (['put' => ['name' => 'X'], 'delete' => []] as $method => $data) {
            $this->json($method, $path, $data)->assertNotFound();
        }

        $this->postJson("$path/share", ['days' => 7])->assertNotFound();
        $this->putJson("$path/mine", ['accepted' => false])->assertOk()->assertJsonPath('data.shared.0.name', 'Grillfest')->assertJsonCount(1, 'data.lists');
    }
}
