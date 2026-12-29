<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Household;
use App\Models\ShareGroup;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\Shopping\MyLists;
use App\Support\SmartCapture;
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

    public function test_a_shared_list_says_who_added_what_and_when(): void
    {
        $this->owner->update(['name' => 'Anna']);
        $entry = $this->party->entries()->sole();
        $entry->forceFill(['created_by' => $this->owner->id, 'created_at' => today()->setTime(14, 5)])->save();
        Volt::actingAs($this->owner)->test('shopping-list.index')->call('selectList', $this->party->id)->assertDontSee('Anna, heute 14:05')
            ->call('startEdit', $entry->id)->assertSee('Eingetragen: Anna, heute 14:05');

        $this->share();
        Volt::actingAs($this->friend)->test('shopping-list.index')->call('selectList', $this->party->id)->assertSee('Anna, heute 14:05');
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'))->getJson("/api/v1/shopping/lists/{$this->party->id}")->assertOk()->assertJsonPath('data.items.0.by', 'Anna')->assertJsonPath('data.together', true);
    }

    public function test_only_the_owning_household_decides_about_the_list_itself(): void
    {
        $this->share();
        $mine = ShoppingList::defaultFor($this->other->id);
        $entry = $this->party->entries()->sole();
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
        Volt::actingAs($this->friend)->test('shopping-list.index')->call('selectList', $this->party->id)->call('makeStandard')->assertSee('Deine Standardliste');
        SmartCapture::capture($this->friend->refresh(), $this->other->id, 'Einkauf: Senf');
        $this->assertSame([$this->home->id, $this->party->id], array_values(ShoppingListEntry::where('label', 'Senf')->sole()->only(['household_id', 'shopping_list_id'])));

        // The pantry and the like never tell another household something.
        $this->assertSame($this->other->id, MyLists::ownStandard($this->friend, $this->other->id)->household_id);

        $this->party->shares()->delete();
        SmartCapture::capture($this->friend, $this->other->id, 'Einkauf: Ketchup');
        $this->assertSame($this->other->id, ShoppingListEntry::where('label', 'Ketchup')->sole()->household_id);
        Volt::actingAs($this->friend)->test('shopping-list.index')->assertDontSee('Grillfest')->call('selectList', $this->party->id)->assertNotFound();
    }

    public function test_the_app_accepts_chooses_and_changes(): void
    {
        $this->withToken(ApiToken::issue($this->friend, 'iPhone'));
        $path = "/api/v1/shopping/lists/{$this->party->id}";
        $this->getJson($path)->assertNotFound();
        $this->putJson("$path/mine", ['standard' => true])->assertNotFound();
        $this->share();

        $this->getJson('/api/v1/shopping/lists')->assertOk()->assertJsonPath('data.invitations.0.name', 'Grillfest')->assertJsonCount(1, 'data.lists');
        $this->putJson("$path/mine", ['standard' => true])->assertOk()->assertJsonPath('data.lists.0.name', 'Grillfest')->assertJsonPath('data.lists.0.household', $this->home->name)->assertJsonCount(0, 'data.invitations');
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
