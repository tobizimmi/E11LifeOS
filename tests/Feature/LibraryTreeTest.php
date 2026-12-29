<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\LibraryMark;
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

    public function test_a_small_bar_moves_a_node_while_the_tree_stays_in_view(): void
    {
        [$first, $second] = [$this->page('Eins'), $this->page('Zwei')];
        $menu = Volt::test('layout.library')->call('openMenu', 'page:'.$first->id)->assertSee('Verschieben in')
            ->call('startMoving')->assertDontSee('Verschieben in')->assertSeeHtml('id="tree-moving"')
            ->call('shift', 1)->assertDispatched('tree-show', key: 'page:'.$first->id, path: []);
        $this->assertSame(['Zwei', 'Eins'], array_column($this->tree()->children('shared'), 'title'));

        $menu->call('moveTo', (string) $second->id)->assertDispatched('tree-show', path: ['page:'.$second->id])->call('closeMenu')->assertSet('moving', false);
        $this->assertSame($second->id, $first->fresh()->parent_id);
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

        // A protected table keeps its name and content until the areas are open; only its place may change.
        $this->user->forceFill(['vault_enabled_at' => now()])->save();
        $costs->update(['protected' => true]);
        $this->putJson('/api/v1/library/node', ['key' => 'collection:'.$costs->id, 'title' => 'X', 'icon' => null])->assertStatus(423);
        $this->deleteJson('/api/v1/library/node', ['key' => 'collection:'.$costs->id])->assertStatus(423);
        $this->assertSame('Ausgaben', $costs->fresh()->name);
        $this->postJson('/api/v1/library/move', ['key' => 'collection:'.$costs->id, 'parent' => $house->id, 'index' => 0])->assertOk();
        $this->assertSame($house->id, $costs->fresh()->parent_id);
    }

    public function test_headings_and_lines_divide_the_tree(): void
    {
        $garden = $this->page('Garten');
        $house = $this->page('Haus');
        $partner = $this->addMemberTo($this->household);
        $titles = fn (User $user, string $place = 'shared'): array => array_column((new LibraryTree($user->refresh(), $this->household->id))->children($place), 'title');

        $menu = Volt::test('layout.library')->call('openMenu', 'page:'.$house->id)->call('addMark', 'heading');
        $heading = LibraryMark::sole();
        $menu->assertSet('chosen', 'mark:'.$heading->id)->set('name', 'Zuhause')->call('rename')->assertSee('Zuhause');
        $this->assertSame(['Garten', 'Zuhause', 'Haus'], $titles($this->user));
        $this->assertSame(['Garten', 'Zuhause', 'Haus'], $titles($partner));

        $menu->call('addMark', 'divider', 'shared')->call('moveNode', 'mark:'.$heading->id, null, 0);
        $this->assertSame(['Zuhause', '', 'Garten', 'Haus'], $titles($this->user));
        $this->assertSame([], $this->tree()->search('Zuhause'));

        // Private ones, and those below a private page, are seen by nobody else.
        $menu->call('addMark', 'heading', 'private')->set('name', 'Geheimes')->call('rename');
        $this->assertSame(['Geheimes'], $titles($this->user, 'private'));
        $this->assertSame([], $titles($partner, 'private'));
        $diary = $this->page('Tagebuch', ['visibility' => Item::VISIBILITY_PRIVATE]);
        $below = $this->page('Januar', ['visibility' => Item::VISIBILITY_PRIVATE, 'parent_id' => $diary->id]);
        $menu->call('openMenu', 'page:'.$below->id)->call('addMark', 'heading')->set('name', 'Winter')->call('rename');
        $this->assertSame(['Winter', 'Januar'], $titles($this->user, 'page:'.$diary->id));
        $menu->call('openMenu', 'mark:'.$heading->id)->call('moveTo', (string) $diary->id)->call('closeMenu');
        $this->assertNotContains('Zuhause', $titles($partner));
        $this->actingAs($partner);
        Volt::test('layout.library')->call('openMenu', 'mark:'.$heading->id)->assertNotFound();
        $this->actingAs($this->user);

        // They go with the page they stand below and can be deleted alone.
        $menu->call('openMenu', 'mark:'.$heading->id)->call('delete');
        $this->assertModelMissing($heading);
        $diary->delete();
        $this->assertFalse(LibraryMark::where('title', 'Winter')->exists());
        $this->assertModelExists($garden);
    }

    public function test_the_app_adds_headings_and_older_ones_do_not_see_them(): void
    {
        $house = $this->page('Haus');
        $partner = $this->addMemberTo($this->household);
        $secret = $this->page('Geheim', ['visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $partner->id]);
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));

        $made = $this->postJson('/api/v1/library/marks?marks=1', ['kind' => 'heading', 'title' => 'Zuhause', 'above' => 'page:'.$house->id])->assertCreated()->assertJsonPath('data.nodes.0.type', 'heading')->assertJsonPath('data.nodes.1.index', 1)->json('data.made');
        $this->getJson('/api/v1/library')->assertOk()->assertJsonCount(1, 'data.nodes')->assertJsonPath('data.nodes.0.title', 'Haus');
        $this->putJson('/api/v1/library/node?marks=1', ['key' => $made, 'title' => 'Daheim', 'icon' => null])->assertOk()->assertJsonPath('data.nodes.0.title', 'Daheim');
        $this->postJson('/api/v1/library/move?marks=1', ['key' => $made, 'parent' => null, 'index' => 1])->assertOk()->assertJsonPath('data.nodes.1.title', 'Daheim');
        $this->postJson('/api/v1/library/duplicate', ['key' => $made])->assertUnprocessable();
        $this->postJson('/api/v1/library/favorite', ['key' => $made])->assertUnprocessable();
        $this->postJson('/api/v1/library/marks', ['kind' => 'heading', 'above' => 'shared'])->assertUnprocessable();
        $this->postJson('/api/v1/library/marks', ['kind' => 'divider', 'above' => 'page:'.$secret->id])->assertNotFound();

        $undo = $this->deleteJson('/api/v1/library/node', ['key' => $made])->assertOk()->json('data.undo');
        $this->assertSame(0, LibraryMark::count());
        $this->postJson('/api/v1/undo', ['token' => $undo])->assertOk();
        $this->assertSame('Daheim', LibraryMark::sole()->title);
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
