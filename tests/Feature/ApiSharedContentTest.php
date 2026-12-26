<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Item;
use App\Models\ShareGroup;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API: lists, pages and collections shared through a group, seen by a member of another household.
 */
class ApiSharedContentTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_group_members_use_what_is_shared_and_nothing_else(): void
    {
        [$me, $household] = $this->memberWithHousehold();
        [$friend] = $this->memberWithHousehold();
        $group = ShareGroup::factory()->create(['name' => 'Freunde', 'created_by' => $me->id]);
        $group->members()->create(['user_id' => $friend->id, 'role' => ShareGroup::ROLE_MEMBER]);

        $list = ShoppingList::create(['household_id' => $household->id, 'name' => 'Grillfest', 'created_by' => $me->id]);
        $page = Item::factory()->create(['household_id' => $household->id, 'type' => Item::TYPE_NOTE, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Ablauf', 'content' => ['body' => 'Alt', 'cover' => 'x'], 'created_by' => $me->id]);
        $collection = Collection::create(['household_id' => $household->id, 'name' => 'Spiele', 'icon' => '🎲', 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $me->id]);
        $field = $collection->properties()->create(['name' => 'Leute', 'type' => 'number', 'position' => 1]);
        $entry = Item::create(['household_id' => $household->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Skat', 'created_by' => $me->id, 'properties' => [$field->id => 3]]);
        $secret = Item::create(['household_id' => $household->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => Item::VISIBILITY_PRIVATE, 'title' => 'Geheim', 'created_by' => $me->id]);

        $headers = $this->headersFor($friend);
        $paths = ["/api/v1/shared/lists/{$list->id}", "/api/v1/shared/pages/{$page->id}", "/api/v1/shared/collections/{$collection->id}"];

        foreach ($paths as $path) {
            $this->getJson($path, $headers)->assertNotFound();
        }

        $this->postJson("{$paths[0]}/entries", ['label' => 'Bier'], $headers)->assertNotFound();
        $this->putJson($paths[1], ['title' => 'X'], $headers)->assertNotFound();
        $this->postJson("{$paths[2]}/entries", ['title' => 'X'], $headers)->assertNotFound();

        foreach ([$list, $page, $collection] as $model) {
            $model->shares()->create(['share_group_id' => $group->id, 'shared_by' => $me->id]);
        }

        $this->postJson("{$paths[0]}/entries", ['label' => 'Kohle'], $headers)->assertCreated()->assertJsonPath('data.name', 'Grillfest')->assertJsonPath('data.entries.0.label', 'Kohle')->assertJsonPath('data.entries.0.checked', false);
        $row = ShoppingListEntry::where('shopping_list_id', $list->id)->sole();
        $this->postJson("{$paths[0]}/entries/{$row->id}/toggle", [], $headers)->assertOk()->assertJsonPath('data.entries.0.checked', true);

        $this->getJson($paths[1], $headers)->assertOk()->assertJsonPath('data.body', 'Alt');
        $this->putJson($paths[1], ['title' => 'Ablauf', 'body' => 'Neu'], $headers)->assertOk()->assertJsonPath('data.body', 'Neu');
        $this->assertSame(['body' => 'Neu', 'cover' => 'x'], array_intersect_key($page->refresh()->content, ['body' => 1, 'cover' => 1]));

        $this->getJson($paths[2], $headers)->assertOk()->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.values.0', ['name' => 'Leute', 'text' => '3']);
        $this->postJson("{$paths[2]}/entries/{$entry->id}/toggle", [], $headers)->assertOk()->assertJsonPath('data.entries.0.done', true);
        $this->postJson("{$paths[2]}/entries/{$secret->id}/toggle", [], $headers)->assertNotFound();
        $this->postJson("{$paths[2]}/entries", ['title' => 'Mau-Mau'], $headers)->assertCreated()->assertJsonPath('data.entries.0.title', 'Mau-Mau');
    }
}
