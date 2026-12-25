<?php

namespace Tests\Feature;

use App\Models\DevicePushToken;
use App\Models\Household;
use App\Models\HouseholdArea;
use App\Models\Item;
use App\Models\Link;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingStore;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeEntity;
use App\Models\Space;
use App\Models\User;
use App\Support\QuickCapture;
use App\Support\Today\TaskHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ApiTogetherAndTidyTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private User $partner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        // A Saturday.
        $this->travelTo('2026-12-12 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->partner = $this->addMemberTo($this->household);
        $this->signIn($this->user);
    }

    private function signIn(User $user): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
        $this->app['auth']->forgetGuards();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $title, string $body = '', array $attributes = []): Item
    {
        return Item::create($attributes + ['household_id' => $this->household->id, 'type' => Item::TYPE_NOTE, 'title' => $title, 'content' => ['body' => $body], 'visibility' => Item::VISIBILITY_SHARED, 'created_by' => $this->user->id]);
    }

    public function test_areas_are_added_given_and_removed(): void
    {
        $data = $this->postJson('/api/v1/household/areas', ['template' => 'school'])->assertCreated()->json('data');
        $this->assertNotContains('school', array_column($data['templates'], 'key'));
        $id = $data['areas'][0]['id'];
        $this->putJson("/api/v1/household/areas/{$id}", ['user_id' => $this->partner->id])->assertOk()->assertJsonPath('data.areas.0.user_id', $this->partner->id);
        // The words stay when only the person changes.
        $this->assertContains('kita', HouseholdArea::find($id)->words);

        $this->postJson('/api/v1/household/areas', ['name' => 'Klavier', 'words' => 'klavier, noten, ab'])->assertCreated();
        $this->assertSame(['klavier', 'noten'], HouseholdArea::where('name', 'Klavier')->value('words'));

        [$stranger] = $this->memberWithHousehold();
        $this->putJson("/api/v1/household/areas/{$id}", ['user_id' => $stranger->id])->assertStatus(422);
        $this->deleteJson("/api/v1/household/areas/{$id}")->assertOk()->assertJsonCount(1, 'data.areas');
        $this->signIn($stranger);
        $this->deleteJson('/api/v1/household/areas/'.HouseholdArea::firstOrFail()->id)->assertNotFound();
    }

    public function test_the_weekly_talk(): void
    {
        $task = QuickCapture::task($this->user, $this->household->id, 'Hecke schneiden');
        $data = $this->getJson('/api/v1/household/week')->assertOk()->assertJsonCount(7, 'data.dates')->assertJsonCount(7, 'data.dinners')->assertJsonCount(2, 'data.members')->json('data');
        $this->assertSame('2026-12-12', $data['dates'][0]['date']);
        $this->assertSame('Hecke schneiden', $data['tasks'][0]['title']);

        $this->postJson("/api/v1/household/week/tasks/{$task->id}", ['user_id' => $this->partner->id])->assertOk();
        $this->assertSame($this->partner->id, (int) $task->fresh()->load('collection.properties')->propertyValue(TaskHandover::assigneeProperty($task->fresh())));
        $this->postJson("/api/v1/household/week/tasks/{$task->id}", ['done' => true])->assertOk();
        $this->assertTrue((bool) $task->fresh()->done);

        $this->postJson('/api/v1/household/week/finish')->assertOk();
        $this->assertSame('2026-12-12', $this->partner->fresh()->nav_preferences['week_sync']);

        [$stranger] = $this->memberWithHousehold();
        $this->signIn($stranger);
        $this->postJson("/api/v1/household/week/tasks/{$task->id}", ['done' => false])->assertNotFound();
    }

    public function test_suggestions_fill_the_open_days(): void
    {
        $soup = Recipe::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => 'Suppe', 'visibility' => Item::VISIBILITY_SHARED]);
        $pasta = Recipe::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => 'Nudeln', 'visibility' => Item::VISIBILITY_SHARED]);
        MealPlan::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'visibility' => Item::VISIBILITY_SHARED, 'date' => '2026-12-12', 'meal_type' => 'dinner', 'title' => 'Reste']);

        $url = '/api/v1/meal-plan/suggestions?from=2026-12-07&to=2026-12-13&meal_type=dinner';
        // Past days and the planned Saturday are left out.
        $meals = $this->getJson($url)->assertOk()->assertJsonPath('data.open_days', 1)->assertJsonCount(1, 'data.meals')->json('data.meals');
        $this->assertSame('2026-12-13', $meals[0]['date']);
        $other = $this->getJson($url.'&exclude[]='.$meals[0]['recipe_id'])->assertOk()->json('data.meals.0.recipe_id');
        $this->assertEqualsCanonicalizing([$soup->id, $pasta->id], [$meals[0]['recipe_id'], $other]);

        $this->postJson('/api/v1/meal-plan/many', ['meal_type' => 'dinner', 'meals' => [['date' => '2026-12-13', 'recipe_id' => $other], ['date' => '2026-12-14', 'recipe_id' => 999999]]])->assertCreated()->assertJsonPath('data.added', 1);
        $this->assertTrue(MealPlan::where('recipe_id', $other)->whereDate('date', '2026-12-13')->exists());
    }

    public function test_a_note_is_filed_with_one_tap_and_comes_back(): void
    {
        $inbox = Space::notesInboxFor($this->household->id);
        $garden = $this->page('Garten', 'Alles rund ums Beet');
        $supplier = $this->page('Gärtnerei Grün', 'Telefon');
        $supplier->syncTagNames(['pflanzen']);
        $note = $this->page('Rosen im Garten schneiden', 'Schere bei Gärtnerei Grün schleifen lassen. Neue Pflanzen holen.', ['space_id' => $inbox->id]);

        $help = $this->getJson("/api/v1/pages/{$note->id}/help")->assertOk()->assertJsonPath('data.unfiled', true)->assertJsonPath('data.parents.0.title', 'Garten')->assertJsonPath('data.tags', ['pflanzen'])->json('data');
        // Offered once: as a place to file or as a link.
        $this->assertContains('Gärtnerei Grün', array_column([...$help['parents'], ...$help['links']], 'title'));

        $this->postJson("/api/v1/pages/{$note->id}/tags", ['name' => 'erfunden'])->assertStatus(422);
        $this->postJson("/api/v1/pages/{$note->id}/tags", ['name' => 'pflanzen'])->assertOk();
        $this->postJson("/api/v1/pages/{$note->id}/links", ['id' => $supplier->id])->assertOk();
        $this->assertTrue(Link::where(['from_id' => $note->id, 'to_id' => $supplier->id])->exists());

        $this->postJson("/api/v1/pages/{$note->id}/file", ['parent_id' => $note->id])->assertNotFound();
        $this->postJson("/api/v1/pages/{$note->id}/file", ['parent_id' => $garden->id])->assertOk();
        $this->assertSame($garden->id, $note->fresh()->parent_id);
        // A filed page is not asked about its place again.
        $this->getJson("/api/v1/pages/{$note->id}/help")->assertJsonPath('data.unfiled', false)->assertJsonPath('data.parents', []);
        $this->postJson("/api/v1/pages/{$note->id}/unfile")->assertOk();
        $this->assertSame([null, $inbox->id], [$note->fresh()->parent_id, $note->fresh()->space_id]);

        [$stranger] = $this->memberWithHousehold();
        $this->signIn($stranger);
        $this->getJson("/api/v1/pages/{$note->id}/help")->assertNotFound();
        $this->postJson("/api/v1/pages/{$note->id}/file", ['parent_id' => $garden->id])->assertNotFound();
    }

    public function test_tidying_deletes_only_what_the_list_names_and_merging_keeps_all_texts(): void
    {
        $this->travel(-3)->days();
        $empty = $this->page('Leer');
        $full = $this->page('WLAN', 'Passwort im Tresor');
        $double = $this->page('wlan', 'Router: Keller');
        $this->travelBack();
        $this->travelTo('2026-12-12 10:00:00');

        $this->getJson('/api/v1/pages/tidy')->assertOk()->assertJsonPath('data.empty', [['id' => $empty->id, 'title' => 'Leer']])->assertJsonPath('data.duplicates.0.id', $full->id)->assertJsonCount(2, 'data.duplicates.0.pages');
        $this->postJson("/api/v1/pages/{$full->id}/merge")->assertOk()->assertJsonPath('data.id', $full->id);
        $this->assertStringContainsString('Router: Keller', $full->fresh()->body());
        $this->assertNull(Item::find($double->id));

        $this->deleteJson('/api/v1/pages/tidy', ['ids' => [$empty->id, $full->id]])->assertOk()->assertJsonPath('data.deleted', 1);
        $this->assertNotNull(Item::find($full->id));
    }

    public function test_a_store_with_its_own_order(): void
    {
        $data = $this->postJson('/api/v1/shopping/stores', ['name' => 'Markt am Eck'])->assertCreated()->json('data');
        $id = $data['store_id'];
        $this->assertSame('produce', $data['stores'][0]['aisles'][0]['key']);
        $this->putJson("/api/v1/shopping/stores/{$id}", ['aisle_order' => ['drinks', 'bakery']])->assertOk()->assertJsonPath('data.stores.0.aisles.0.key', 'drinks');
        $this->putJson("/api/v1/shopping/stores/{$id}", ['learns' => false])->assertOk()->assertJsonPath('data.stores.0.learns', false);
        $this->putJson('/api/v1/shopping/stores/current', ['store_id' => null])->assertOk()->assertJsonPath('data.store_id', null);

        $foreign = ShoppingStore::create(['household_id' => Household::factory()->create()->id, 'name' => 'Fremd']);
        $this->putJson("/api/v1/shopping/stores/{$foreign->id}", ['learns' => false])->assertNotFound();
        $this->putJson('/api/v1/shopping/stores/current', ['store_id' => $foreign->id])->assertNotFound();
    }

    public function test_focus_way_and_silent_devices(): void
    {
        $way = $this->getJson('/api/v1/growth')->assertOk()->json('data.way');
        $this->assertSame(['day', 'week', 'goals'], array_column($way, 'key'));
        $this->assertContains('impulse', array_column($way[0]['steps'], 'key'));

        $connection = SmartHomeConnection::create(['household_id' => $this->household->id, 'type' => SmartHomeConnection::HOME_ASSISTANT, 'name' => 'Zuhause', 'token' => 'x']);
        $connection->update(['device_health' => ['found' => [['entity_id' => 'light.flur', 'name' => 'Flur', 'kind' => 'silent', 'level' => null, 'since' => now()->subDay()->getTimestamp(), 'told' => true]], 'muted' => []]]);
        SmartHomeEntity::create(['household_id' => $this->household->id, 'smart_home_connection_id' => $connection->id, 'entity_id' => 'light.flur', 'name' => 'Flur', 'state' => 'on']);
        $home = $this->getJson('/api/v1/smart-home')->assertJsonCount(1, 'data.attention')->json('data');
        $this->assertSame([$home['devices'][0]['id']], $home['home']['lights']);
        $this->postJson('/api/v1/smart-home/mute', ['entity_id' => 'light.flur'])->assertOk()->assertJsonCount(0, 'data.attention')->assertJsonPath('data.muted', 1);
        $this->postJson('/api/v1/smart-home/mute', ['entity_id' => null])->assertOk()->assertJsonCount(1, 'data.attention');
        $this->signIn($this->partner);
        $this->postJson('/api/v1/smart-home/mute', ['entity_id' => 'light.flur'])->assertForbidden();
    }

    public function test_the_iphone_gets_the_buttons_of_a_task(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        config(['services.apns' => ['key_id' => 'K', 'team_id' => 'T', 'bundle_id' => 'de.example.app', 'key' => $pem]]);
        Cache::forget('apns:jwt');
        Http::fake(['api.push.apple.com/*' => Http::response('')]);
        DevicePushToken::create(['user_id' => $this->partner->id, 'token' => str_repeat('a', 64), 'environment' => 'production', 'name' => 'iPhone']);

        $task = QuickCapture::task($this->user, $this->household->id, 'Paket abholen');
        $this->postJson("/api/v1/household/week/tasks/{$task->id}", ['user_id' => $this->partner->id])->assertOk();

        $sent = Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->firstWhere('aps.category', 'task-accept-back');
        $this->assertNotNull($sent);
        // The signed address answers without a session.
        $this->flushHeaders();
        $this->postJson($sent['answers']['back'])->assertOk();
        $this->assertNull(TaskHandover::giver($task->fresh()));
    }
}
