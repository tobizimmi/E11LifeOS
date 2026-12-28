<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\InsertableLists;
use App\Support\LibraryTree;
use App\Support\PageTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Pages and collections in one tree that each member arranges, and templates for pages.
 */
class LibraryTreeTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $title, array $attributes = []): Item
    {
        return Item::factory()->for($this->household)->create($attributes + ['type' => Item::TYPE_NOTE, 'title' => $title, 'created_by' => $this->user->id]);
    }

    private function table(string $name): Collection
    {
        return Collection::factory()->for($this->household)->create(['name' => $name, 'created_by' => $this->user->id]);
    }

    private function tree(): LibraryTree
    {
        return new LibraryTree($this->user->refresh(), $this->household->id);
    }

    public function test_a_table_can_stand_below_a_page_and_between_pages(): void
    {
        $house = $this->page('Haus');
        $garden = $this->page('Garten');
        $costs = $this->table('Kosten');
        $menu = Volt::test('layout.library')->assertSeeInOrder(['Garten', 'Haus', 'Kosten']);

        $menu->call('moveNode', 'collection:'.$costs->id, null, 1);
        $this->assertSame(['Garten', 'Kosten', 'Haus'], array_column($this->tree()->children('shared'), 'title'));

        $menu->call('openMenu', 'collection:'.$costs->id)->call('moveTo', (string) $house->id)->call('closeMenu');
        $this->assertSame($house->id, $costs->fresh()->parent_id);
        $this->get(route('collections.show', $costs))->assertOk()->assertSee('Haus');
        $this->get(route('pages.index', ['item' => $house->id]))->assertOk()->assertSee('Kosten');

        // The table stays when its page goes.
        $house->delete();
        $this->assertNull($costs->fresh()->parent_id);
        $this->assertNotNull($garden->fresh());
    }

    public function test_a_page_is_renamed_copied_and_deleted_in_the_tree(): void
    {
        $page = $this->page('Haus', ['content' => ['body' => 'Text']]);
        $menu = Volt::test('layout.library')->call('openMenu', 'page:'.$page->id)->set('name', 'Wohnung')->set('icon', '🏢')->call('rename');
        $this->assertSame(['Wohnung', '🏢'], [$page->fresh()->title, $page->fresh()->icon]);

        $menu->call('openMenu', 'page:'.$page->id)->call('duplicate');
        $this->assertSame('Text', Item::where('title', 'Wohnung (Kopie)')->firstOrFail()->body());

        $menu->call('openMenu', 'page:'.$page->id)->call('delete');
        $this->assertModelMissing($page);
    }

    public function test_every_member_arranges_the_parts_and_favourites_alone(): void
    {
        $table = $this->table('Kosten');
        Volt::test('layout.library')->call('openMenu', 'collection:'.$table->id)->call('toggleFavorite')->call('closeMenu')->call('moveSection', 'spaces', -1)->call('toggleSection', 'private');

        $this->assertSame(['Kosten'], array_column($this->tree()->favorites(), 'title'));
        $this->assertSame(['favorites', 'pages', 'spaces', 'private'], LibraryTree::preferences($this->user)['order']);
        $this->assertSame(['private'], LibraryTree::preferences($this->user)['hidden']);
        $partner = $this->addMemberTo($this->household);
        $this->assertSame([], (new LibraryTree($partner, $this->household->id))->favorites());
        $this->assertSame([], LibraryTree::preferences($partner)['hidden']);
    }

    public function test_the_private_things_of_others_stay_out(): void
    {
        $partner = $this->addMemberTo($this->household);
        $secret = $this->page('Geheim', ['visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $partner->id]);
        $mine = $this->table('Kosten');
        $mine->update(['parent_id' => $secret->id]);

        Volt::test('layout.library')->assertDontSee('Geheim')->assertSee('Kosten')->call('moveNode', 'page:'.$secret->id, null, 0)->assertDispatched('toast');
        $this->assertNull($this->tree()->node('page:'.$secret->id));
        Volt::test('layout.library')->call('openMenu', 'page:'.$secret->id)->assertNotFound();
    }

    public function test_the_app_gets_and_changes_the_tree(): void
    {
        $house = $this->page('Haus');
        $costs = $this->table('Kosten');
        $token = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];

        $nodes = $this->postJson('/api/v1/library/move', ['key' => 'collection:'.$costs->id, 'parent' => $house->id, 'index' => 0], $token)->assertOk()->json('data.nodes');
        $this->assertSame([['Haus', 0], ['Kosten', 1]], array_map(fn (array $node): array => [$node['title'], $node['depth']], $nodes));
        $this->postJson('/api/v1/library/move', ['key' => 'page:'.$house->id, 'parent' => $house->id, 'index' => 0], $token)->assertStatus(422);
        $this->assertSame(['page:'.$house->id], $this->postJson('/api/v1/library/favorite', ['key' => 'page:'.$house->id], $token)->json('data.favorites'));
    }

    public function test_the_app_renames_copies_deletes_and_arranges(): void
    {
        $house = $this->page('Haus', ['content' => ['body' => 'Text']]);
        $costs = $this->table('Kosten');
        $partner = $this->addMemberTo($this->household);
        $secret = $this->page('Geheim', ['visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $partner->id]);
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));

        $this->putJson('/api/v1/library/node', ['key' => 'page:'.$house->id, 'title' => 'Wohnung', 'icon' => '🏢'])->assertOk();
        $this->putJson('/api/v1/library/node', ['key' => 'collection:'.$costs->id, 'title' => 'Ausgaben', 'icon' => null])->assertOk();
        $this->assertSame(['Wohnung', '🏢', 'Ausgaben'], [$house->fresh()->title, $house->fresh()->icon, $costs->fresh()->name]);

        $made = $this->postJson('/api/v1/library/duplicate', ['key' => 'page:'.$house->id])->assertCreated()->json('data.made');
        $this->assertSame('Text', Item::findOrFail((int) substr($made, 5))->body());
        $undo = $this->deleteJson('/api/v1/library/node', ['key' => 'page:'.$house->id])->assertOk()->json('data.undo');
        $this->assertModelMissing($house);
        $this->postJson('/api/v1/undo', ['token' => $undo])->assertOk();
        $this->assertModelExists($house);

        $this->putJson('/api/v1/library/sections', ['order' => ['private', 'pages'], 'hidden' => ['spaces']])->assertOk()->assertJsonPath('data.sections.0.key', 'private')->assertJsonPath('data.sections.3.hidden', true);
        $this->putJson('/api/v1/library/sections', ['order' => ['quatsch'], 'hidden' => []])->assertUnprocessable();

        foreach (['put' => ['title' => 'X', 'icon' => null], 'delete' => []] as $method => $more) {
            $this->json($method, '/api/v1/library/node', ['key' => 'page:'.$secret->id] + $more)->assertNotFound();
        }

        $this->postJson('/api/v1/library/duplicate', ['key' => 'page:'.$secret->id])->assertNotFound();
        $this->assertSame('Geheim', $secret->fresh()->title);

        // A protected table stays as it is until the areas are open.
        $this->user->forceFill(['vault_enabled_at' => now()])->save();
        $costs->update(['protected' => true]);
        $this->putJson('/api/v1/library/node', ['key' => 'collection:'.$costs->id, 'title' => 'X', 'icon' => null])->assertStatus(423);
        $this->deleteJson('/api/v1/library/node', ['key' => 'collection:'.$costs->id])->assertStatus(423);
        $this->assertSame('Ausgaben', $costs->fresh()->name);
    }

    public function test_the_app_sets_how_a_page_looks(): void
    {
        $page = $this->page('Haus', ['content' => ['body' => 'Text']]);
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));

        $this->putJson("/api/v1/pages/{$page->id}/look", ['key' => 'cover', 'value' => 'ocean'])->assertOk()->assertJsonPath('data.look.cover', 'ocean');
        $this->putJson("/api/v1/pages/{$page->id}/look", ['key' => 'cover', 'value' => 'url(x)'])->assertUnprocessable();
        // Text the app sends leaves the look alone.
        $this->putJson("/api/v1/pages/{$page->id}", ['body' => 'Neu'])->assertOk();
        $this->getJson("/api/v1/pages/{$page->id}/state")->assertOk()->assertJsonPath('data.look.cover', 'ocean');
        $this->assertSame('Neu', $page->fresh()->body());
    }

    public function test_a_page_becomes_a_template_with_words_that_are_filled_in(): void
    {
        $this->travelTo('2027-01-04 09:30');
        $page = $this->page('Woche {{woche}}', ['content' => ['body' => 'Am {{ datum }} ({{wochentag}}) von {{ich}}, {{unbekannt}}']]);
        $page->syncTagNames(['planung']);
        Volt::test('pages.index', ['item' => $page->id])->call('saveAsTemplate', $page->id);

        $template = PageTemplates::own($this->user, $this->household->id)->sole();
        $this->assertNotSame($page->id, $template->id);
        Volt::test('pages.index')->call('createFromTemplate', 'page:'.$template->id)
            ->assertSet('title', 'Woche 1')->assertSet('body', 'Am 04.01.2027 (Montag) von '.$this->user->name.', {{unbekannt}}')->assertSet('tagsInput', 'planung');
        $this->assertStringContainsString('04.01.2027', (string) InsertableLists::markdown($this->user, $this->household->id, 'pagetemplate:page:'.$template->id));

        Volt::test('pages.index')->set('showTemplates', true)->assertSee('Vorlage bearbeiten')->call('removeTemplate', $template->id);
        $this->assertSame([], PageTemplates::own($this->user, $this->household->id)->all());
    }
}
