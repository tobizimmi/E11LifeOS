<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\CollectionView;
use App\Models\Item;
use App\Models\ShareGroup;
use App\Models\Space;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API: saved views, worked-out fields and import of collections; comments, links and sharing.
 */
class ApiCollectionsTogetherTest extends TestCase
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

    private function collection(User $user, int $household): Collection
    {
        return Collection::create(['household_id' => $household, 'name' => 'Projekte', 'icon' => '🚀', 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $user->id]);
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function entry(Collection $collection, User $user, string $title, array $values = []): Item
    {
        return Item::create(['household_id' => $collection->household_id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => Item::VISIBILITY_SHARED, 'title' => $title, 'created_by' => $user->id, 'properties' => $values]);
    }

    public function test_views_are_saved_changed_and_deleted(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $collection = $this->collection($user, $household->id);
        $status = $collection->properties()->create(['name' => 'Status', 'type' => CollectionProperty::TYPE_SELECT, 'options' => [['id' => 'open', 'name' => 'Offen', 'color' => 'gray']], 'position' => 1]);
        $path = "/api/v1/collections/{$collection->id}";

        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.start_view', 'table')->assertJsonPath('data.me', $user->id)->assertJsonPath('data.views', []);
        $id = $this->postJson($path.'/views', ['name' => 'Offene', 'settings' => ['viewMode' => 'board', 'groupBy' => (string) $status->id, 'search' => null, 'unknown' => 'x', 'filters' => [['property' => (string) $status->id, 'operator' => 'is', 'value' => 'open'], ['property' => '999', 'operator' => 'is', 'value' => 'x']]]], $headers)
            ->assertCreated()->assertJsonPath('data.0.name', 'Offene')->assertJsonPath('data.0.settings.search', '')->assertJsonCount(1, 'data.0.settings.filters')->assertJsonMissingPath('data.0.settings.unknown')->json('data.0.id');

        // Settings the app leaves out stay.
        CollectionView::findOrFail($id)->update(['settings' => ['tag' => 'wichtig'] + CollectionView::findOrFail($id)->settings]);
        $this->putJson("{$path}/views/{$id}", ['name' => 'Alle offenen', 'settings' => ['viewMode' => 'calendar']], $headers)->assertOk()
            ->assertJsonPath('data.0.name', 'Alle offenen')->assertJsonPath('data.0.settings.viewMode', 'calendar')->assertJsonPath('data.0.settings.tag', 'wichtig');
        $this->postJson($path.'/views', ['name' => 'X', 'settings' => ['viewMode' => 'kaputt']], $headers)->assertStatus(422);

        $this->putJson($path, ['default_view' => 'board'], $headers)->assertOk()->assertJsonPath('data.start_view', 'board')->assertJsonPath('data.name', 'Projekte');

        [$stranger] = $this->memberWithHousehold();
        $strange = $this->headersFor($stranger);
        $this->postJson($path.'/views', ['name' => 'X'], $strange)->assertNotFound();
        $this->deleteJson("{$path}/views/{$id}", [], $strange)->assertNotFound();
        $this->getJson($path.'/facts', $strange)->assertNotFound();

        $undo = $this->deleteJson("{$path}/views/{$id}", [], $this->headersFor($user))->assertOk()->json('data.undo');
        $this->assertNull(CollectionView::find($id));
        $this->postJson('/api/v1/undo', ['token' => $undo], $this->headersFor($user))->assertOk();
        $this->assertNotNull(CollectionView::find($id));
    }

    public function test_facts_hold_what_only_the_server_can_work_out(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $collection = $this->collection($user, $household->id);
        $price = $collection->properties()->create(['name' => 'Preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 1]);
        $double = $collection->properties()->create(['name' => 'Doppelt', 'type' => CollectionProperty::TYPE_FORMULA, 'options' => ['formula' => '{Preis} * 2'], 'position' => 2]);
        $relation = $collection->properties()->create(['name' => 'Gehört zu', 'type' => CollectionProperty::TYPE_RELATION, 'position' => 3]);
        $page = Item::create(['household_id' => $household->id, 'type' => Item::TYPE_NOTE, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Hausbau', 'created_by' => $user->id]);
        $entry = $this->entry($collection, $user, 'Bohrer', [$price->id => 12, $relation->id => ['item:'.$page->id]]);
        $entry->syncTagNames(['werkzeug']);
        $this->entry($collection, $user, 'Leer');

        $facts = $this->getJson("/api/v1/collections/{$collection->id}/facts", $headers)->assertOk()->assertJsonCount(2, 'data')->json('data');
        $known = collect($facts)->firstWhere('id', $entry->id);
        $this->assertSame(['werkzeug'], $known['tags']);
        $this->assertSame('24', $known['values'][$double->id]);
        $this->assertSame('Hausbau', $known['values'][$relation->id]);
    }

    public function test_a_table_is_read_first_and_then_imported(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $collection = $this->collection($user, $household->id);
        $path = "/api/v1/collections/{$collection->id}/import";
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('buecher.csv', "Titel;Preis;Notiz\nDune;12,50;gut\nHobbit;9,90;\n");

        $this->post($path.'/read', ['file' => $file()], $headers + ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.rows', 2)->assertJsonPath('data.columns.0.target', 'title')->assertJsonPath('data.columns.1.target', 'new')->assertJsonPath('data.columns.1.examples', ['12,50', '9,90']);
        $this->assertSame(0, $collection->items()->count());

        $this->post($path, ['file' => $file(), 'mapping' => ['title', 'new', 'property:999']], $headers + ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.imported', 2);
        $price = $collection->properties()->sole();
        $this->assertSame('Preis', $price->name);
        $this->assertSame(12.5, Item::where('title', 'Dune')->sole()->propertyValue($price));

        $this->post($path.'/read', ['file' => UploadedFile::fake()->create('bild.png', 5, 'image/png')], $headers + ['Accept' => 'application/json'])->assertStatus(422);
        [$stranger] = $this->memberWithHousehold();
        $this->post($path.'/read', ['file' => $file()], $this->headersFor($stranger) + ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_comments_are_written_seen_and_only_deleted_by_their_author(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $entry = $this->entry($this->collection($user, $household->id), $user, 'Keller aufräumen');
        $partner = $this->addMemberTo($household);
        $path = "/api/v1/items/{$entry->id}/comments";
        $this->mock(WebPush::class, fn (MockInterface $push) => $push->shouldReceive('send')->once()->withArgs(fn (User $to, string $title) => $to->is($user) && str_contains($title, $partner->name)));

        $id = $this->postJson($path, ['body' => ' Ich übernehme. '], $this->headersFor($partner))->assertCreated()->assertJsonPath('data.comments.0.body', 'Ich übernehme.')->assertJsonPath('data.comments.0.mine', true)->json('data.comments.0.id');
        $headers = $this->headersFor($user);
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.comments.0.author', $partner->name)->assertJsonPath('data.comments.0.mine', false);
        $this->deleteJson("{$path}/{$id}", [], $headers)->assertForbidden();
        $this->postJson($path, ['body' => ''], $headers)->assertStatus(422);

        [$stranger] = $this->memberWithHousehold();
        $this->getJson($path, $this->headersFor($stranger))->assertNotFound();

        $this->deleteJson("{$path}/{$id}", [], $this->headersFor($partner))->assertOk();
        $this->getJson($path, $this->headersFor($user))->assertJsonPath('data.comments', []);
    }

    public function test_entries_are_linked_and_work_tasks_stay_hidden(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $entry = $this->entry($this->collection($user, $household->id), $user, 'Bohrer');
        $page = Item::create(['household_id' => $household->id, 'type' => Item::TYPE_NOTE, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Hausbau', 'created_by' => $user->id]);
        $space = Space::create(['household_id' => $household->id, 'created_by' => $user->id, 'name' => 'Arbeit', 'context' => Space::CONTEXT_WORK]);
        $work = Item::create(['household_id' => $household->id, 'collection_id' => Collection::tasksFor($household->id)->id, 'type' => Item::TYPE_TODO, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Hausbau Kunde', 'created_by' => $user->id, 'space_id' => $space->id]);
        $path = "/api/v1/links/item/{$entry->id}";

        $this->getJson($path.'/search?q=hausbau', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'item:'.$page->id);
        $this->postJson($path, ['key' => 'item:'.$page->id], $headers)->assertCreated()->assertJsonPath('data.linked.0.title', 'Hausbau')->assertJsonPath('data.linked.0.removable', true);
        $this->postJson($path, ['key' => 'item:'.$work->id], $headers)->assertStatus(423);
        $this->getJson("/api/v1/items/{$work->id}/comments", $headers)->assertStatus(423);
        // Both sides show it.
        $this->getJson("/api/v1/links/item/{$page->id}", $headers)->assertJsonPath('data.linked.0.title', 'Bohrer');
        $this->deleteJson($path, ['key' => 'item:'.$page->id], $headers)->assertOk()->assertJsonPath('data.linked', []);
        $this->postJson($path, ['key' => 'quatsch'], $headers)->assertStatus(422);

        [$stranger] = $this->memberWithHousehold();
        $foreign = $this->headersFor($stranger);
        $this->getJson($path, $foreign)->assertNotFound();
        $own = Item::create(['household_id' => $stranger->currentHousehold()->id, 'type' => Item::TYPE_NOTE, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Fremd', 'created_by' => $stranger->id]);
        $this->postJson("/api/v1/links/item/{$own->id}", ['key' => 'item:'.$page->id], $foreign)->assertNotFound();
    }

    public function test_the_creator_shares_with_groups(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = $this->collection($user, $household->id);
        $group = ShareGroup::create(['name' => 'Freunde', 'icon' => '🎉', 'created_by' => $user->id]);
        $group->members()->create(['user_id' => $user->id, 'role' => ShareGroup::ROLE_OWNER]);
        $foreign = ShareGroup::create(['name' => 'Fremde', 'icon' => '👥', 'created_by' => $user->id]);
        $path = "/api/v1/sharing/collection/{$collection->id}";
        $headers = $this->headersFor($user);

        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.manages', true)->assertJsonPath('data.groups.0.shared', false)->assertJsonCount(1, 'data.groups');
        $this->postJson("{$path}/groups/{$group->id}", [], $headers)->assertCreated()->assertJsonPath('data.groups.0.shared', true)->assertJsonPath('data.shared_with', ['Freunde']);
        $this->postJson("{$path}/groups/{$group->id}", [], $headers)->assertCreated();
        $this->assertSame(1, $collection->shares()->count());
        $this->postJson("{$path}/groups/{$foreign->id}", [], $headers)->assertNotFound();

        // Members of the group find it among what is shared with them.
        [$friend] = $this->memberWithHousehold();
        $group->members()->create(['user_id' => $friend->id, 'role' => ShareGroup::ROLE_MEMBER]);
        $this->getJson('/api/v1/groups', $this->headersFor($friend))->assertJsonPath('data.shared_with_me.0.type', 'collection')->assertJsonPath('data.shared_with_me.0.target', $collection->id)->assertJsonPath('data.shared_with_me.0.own_household', false);

        // Others in the household see it, but do not decide.
        $partner = $this->headersFor($this->addMemberTo($household));
        $this->getJson($path, $partner)->assertOk()->assertJsonPath('data.manages', false)->assertJsonPath('data.groups', [])->assertJsonPath('data.manager', $user->name);
        $this->deleteJson("{$path}/groups/{$group->id}", [], $partner)->assertForbidden();

        $this->deleteJson("{$path}/groups/{$group->id}", [], $this->headersFor($user))->assertOk()->assertJsonPath('data.shared_with', []);
        $this->getJson("/api/v1/sharing/quatsch/{$collection->id}", $this->headersFor($user))->assertNotFound();
        $this->getJson('/api/v1/sharing/collection/'.Collection::tasksFor($household->id)->id, $this->headersFor($user))->assertNotFound();
    }
}
