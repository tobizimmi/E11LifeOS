<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\CollectionView;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\NoteMarkdown;
use App\Support\Pages\LinkCards;
use App\Support\TaskPages;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Lists inside a page work in place: collections, tasks, shopping lists and the content of other pages.
 */
class PageEmbedsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private function assertNotFoundWhen(\Closure $call): void
    {
        try {
            $call();
            $this->fail('Nothing was refused.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    private function page(User $user, int $householdId, string $body, string $title = 'Projekt', string $visibility = Item::VISIBILITY_SHARED): Item
    {
        return Item::factory()->create(['household_id' => $householdId, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => $title, 'visibility' => $visibility, 'content' => ['body' => $body]]);
    }

    public function test_the_editor_shows_a_part_of_a_page_in_a_frame(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $collection = Collection::factory()->for($household)->create(['name' => 'Bücher']);
        $page = $this->page($user, $household->id, 'Seitentext');
        $partner = $this->addMemberTo($household);
        $secret = $this->page($partner, $household->id, 'Seitentext', 'Geheim', Item::VISIBILITY_PRIVATE);
        $hidden = Collection::factory()->for($household)->create(['name' => 'Verstecktes', 'visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $partner->id]);
        $this->get(route('pages.embed', ['item' => $page->id, 'type' => 'tasks']))->assertRedirect(route('login'));
        $this->actingAs($user);

        $this->get(route('pages.embed', ['item' => $page->id, 'type' => 'collection', 'collection' => $collection->id]))->assertOk()->assertSeeLivewire('collections.show')->assertDontSee('Seitentext');
        $this->get(route('pages.embed', ['item' => $page->id, 'type' => 'collection', 'collection' => $hidden->id]))->assertOk()->assertDontSee('Verstecktes');
        $this->get(route('pages.embed', ['item' => $secret->id, 'type' => 'tasks']))->assertNotFound();
        // Nothing from the address gets out of the part or into the page.
        $this->get(route('pages.embed', ['item' => $page->id, 'type' => "tasks\"} :::\n# Fremd <script>alert(1)</script>\n"]))->assertOk()->assertDontSee('<script>alert(1)', false)->assertDontSee('<h1>Fremd', false);
        $this->assertSame('Seitentext', $page->fresh()->body());
    }

    public function test_a_collection_in_a_page_is_changed_in_place_and_keeps_the_chosen_view(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Bücher']);
        $price = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 1]);
        $view = CollectionView::create(['collection_id' => $collection->id, 'name' => 'Nach Preis', 'settings' => ['viewMode' => 'list', 'sort' => (string) $price->id]]);
        $body = "```\n:::embed {type=\"tasks\"} :::\n```\n\n:::embed {type=\"calendar\"} :::\n\n:::embed {type=\"collection\" collection=\"{$collection->id}\"} :::\n\nEnde";
        $page = $this->page($user, $household->id, $body);

        Livewire::withoutLazyLoading();
        // The address belongs to the page: "sort" in it must not reach the collection.
        Livewire::withQueryParams(['sort' => 'title']);
        Volt::test('pages.index', ['item' => $page->id])->assertSee('Bücher')->assertSee('Ende');
        $embed = ['index' => 1, 'view' => '', 'mode' => ''];
        $component = Volt::test('collections.show', ['collection' => $collection->id, 'embed' => $embed])
            ->assertSet('sort', '')
            ->assertDontSee('Einstellungen')
            ->call('addEntry', null, 'Momo');
        $this->assertArrayNotHasKey('url', $component->effects);

        $entry = Item::where('collection_id', $collection->id)->sole();
        $component->call('updateProperty', $entry->id, $price->id, '12.50')->assertSee('Momo');
        $this->assertEquals(12.5, $entry->fresh()->propertyValue($price));

        $component->set('viewMode', 'cards')->assertDispatched('embed-view-chosen', index: 1, collection: $collection->id, view: '', mode: 'cards');
        $component->call('chooseEmbedView', (string) $view->id)->assertSet('viewMode', 'list')->assertDispatched('embed-view-chosen', index: 1, collection: $collection->id, view: (string) $view->id, mode: 'list');

        $parent = Volt::test('pages.index', ['item' => $page->id]);
        $parent->dispatch('embed-view-chosen', index: 0, collection: $collection->id, view: '', mode: 'cards');
        $this->assertSame($body, $page->fresh()->body());
        $parent->dispatch('embed-view-chosen', index: 1, collection: $collection->id, view: (string) $view->id, mode: 'cards');
        $this->assertStringContainsString(":::embed {type=\"collection\" collection=\"{$collection->id}\" view=\"{$view->id}\" mode=\"cards\"} :::\n\nEnde", $page->fresh()->body());

        Volt::test('collections.show', ['collection' => $collection->id, 'embed' => ['index' => 1, 'view' => (string) $view->id, 'mode' => 'cards']])
            ->assertSet('viewMode', 'cards')->assertSet('sort', (string) $price->id)->assertSet('activeView', (string) $view->id);
    }

    public function test_private_and_foreign_things_never_appear_in_a_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$stranger, $other] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        $private = Collection::factory()->for($household)->create(['name' => 'Geheimes', 'visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $user->id]);
        $foreignList = ShoppingList::create(['household_id' => $other->id, 'name' => 'Fremde Liste']);
        $secret = $this->page($user, $household->id, 'Nur für mich', 'Tresor', Item::VISIBILITY_PRIVATE);
        $page = $this->page($user, $household->id, ":::embed {type=\"collection\" collection=\"{$private->id}\"} :::\n\n:::embed {type=\"shopping\" list=\"{$foreignList->id}\"} :::\n\n:::embed {type=\"page\" page=\"{$secret->id}\"} :::");

        $this->assertCount(2, array_filter(NoteMarkdown::parts($page, $user), 'is_array'));
        $this->assertSame([], array_filter(NoteMarkdown::parts($page, $partner), 'is_array'));

        $this->actingAs($partner);
        Volt::test('pages.index', ['item' => $page->id])->assertDontSee('Geheimes')->assertDontSee('Fremde Liste')->assertDontSee('Nur für mich')->assertDontSee('Tresor');
        Volt::test('embeds.page', ['sourceId' => $secret->id])->assertDontSee('Nur für mich');
        $this->assertNotFoundWhen(fn () => Volt::test('embeds.page', ['sourceId' => $secret->id])->call('edit'));
        Volt::test('embeds.shopping', ['listId' => $foreignList->id])->assertDontSee('Fremde Liste')->set('text', 'Milch')->call('add')->assertNotFound();
        $this->assertNotFoundWhen(fn () => Volt::test('collections.show', ['collection' => $private->id, 'embed' => ['index' => 0, 'view' => '', 'mode' => '']]));
    }

    public function test_tasks_are_ticked_and_added_in_a_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = $this->page($user, $household->id, ":::embed {type=\"tasks\"} :::\n\n:::embed {type=\"tasks\" scope=\"today\"} :::");

        Volt::test('embeds.tasks', ['pageId' => $page->id])->set('text', 'Bretter kaufen')->call('add')->assertSet('text', '')->assertSee('Bretter kaufen');
        $linked = TaskPages::tasksOf($page, $user);
        $this->assertSame(['Bretter kaufen'], $linked->pluck('title')->all());

        $today = Volt::test('embeds.tasks', ['pageId' => $page->id, 'scope' => 'today'])->assertDontSee('Bretter kaufen')->set('text', 'Müll rausbringen')->call('add')->assertSee('Müll rausbringen');
        $task = Item::where('title', 'Müll rausbringen')->sole();
        $today->call('toggle', $task->id)->assertDontSee('Müll rausbringen')->assertDispatched('toast');
        $this->assertTrue($task->fresh()->done);
        $today->call('undo', $task->id)->assertSee('Müll rausbringen');

        // A page is no task, whatever id is sent.
        $this->assertNotFoundWhen(fn () => Volt::test('embeds.tasks', ['pageId' => $page->id, 'scope' => 'today'])->call('toggle', $page->id));
        Volt::test('pages.index', ['item' => $page->id])->assertSee('Bretter kaufen')->assertSee('Müll rausbringen')->assertSee('Heute fällige Aufgaben');
    }

    public function test_a_shopping_list_is_ticked_and_filled_in_a_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $list = ShoppingList::create(['household_id' => $household->id, 'name' => 'Drogerie']);

        $embed = Volt::test('embeds.shopping', ['listId' => $list->id])->set('text', '2 l Milch, Seife')->call('add')->assertSee('Milch')->assertSee('Seife');
        $bread = ShoppingListEntry::where('label', 'Seife')->sole();
        $embed->call('tick', $bread->id)->assertDontSee('Seife');
        $this->assertTrue((bool) $bread->fresh()->checked);
        $embed->call('undo', $bread->id)->assertSee('Seife');
    }

    public function test_the_content_of_a_page_stands_in_several_pages_and_is_changed_once(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $source = $this->page($user, $household->id, '', 'WLAN');
        $page = $this->page($user, $household->id, ":::embed {type=\"page\" page=\"{$source->id}\"} :::");
        // Two pages that show each other must not go round in circles.
        $source->update(['content' => ['body' => "- [ ] Router neu starten\n\n:::embed {type=\"page\" page=\"{$page->id}\"} :::"]]);

        Volt::test('pages.index', ['item' => $page->id])->assertSee('Router neu starten')->assertSee('WLAN');
        $embed = Volt::test('embeds.page', ['sourceId' => $source->id])->call('toggleTask', 0);
        $this->assertStringContainsString('- [x] Router', $source->fresh()->body());

        $embed->call('edit')->assertSee('Speichern')->set('body', 'Passwort hängt am Kühlschrank')->call('save')->assertSee('Kühlschrank');
        $this->assertSame('Passwort hängt am Kühlschrank', $source->fresh()->body());
        $this->assertStringContainsString('Kühlschrank', NoteMarkdown::toHtml($page, $user));

        // Nobody's text is overwritten.
        $embed->call('edit');
        $source->fresh()->update(['content' => ['body' => 'Von jemand anderem']]);
        $embed->set('body', 'Meins')->call('save')->assertHasNoErrors();
        $this->assertSame("Von jemand anderem\nMeins", $source->fresh()->body());

        $options = collect(Volt::test('pages.index')->call('edit', $page->id)->instance()->insertableLists());
        $this->assertTrue($options->contains('key', 'page:'.$source->id));
        $this->assertFalse($options->contains('key', 'page:'.$page->id));
        $this->assertSame(":::embed {type=\"page\" page=\"{$source->id}\"} :::", Volt::test('pages.index')->instance()->listMarkdown('page:'.$source->id));
        $this->assertSame(':::embed {type="tasks" scope="mine"} :::', Volt::test('pages.index')->instance()->listMarkdown('tasks:mine', true));
    }

    public function test_an_appointment_is_added_in_the_calendar_of_a_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = $this->page($user, $household->id, ':::embed {type="calendar" scope="7"} :::');
        $this->assertSame(['type' => 'calendar', 'id' => 7], array_intersect_key(NoteMarkdown::parts($page, $user)[0], ['type' => 1, 'id' => 1]));

        Volt::test('embeds.calendar', ['days' => 7])->assertSee('Nichts geplant')
            ->set('text', 'Zahnarzt 15 Uhr')->set('day', today()->addDays(2)->toDateString())->call('add')->assertHasNoErrors()->assertSee('Zahnarzt')->assertSee('15:00')
            ->set('text', '')->call('add')->assertHasErrors('text');
        $task = Item::where('title', 'Zahnarzt')->firstOrFail();
        $this->assertSame(today()->addDays(2)->toDateString(), $task->propertyValue($task->collection->systemProperty('due')));
    }

    public function test_a_web_address_becomes_a_card_that_asks_nobody_when_read(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        Storage::fake(Attachment::DISK);
        $picture = UploadedFile::fake()->image('x.jpg', 60, 40)->getContent();
        Http::fake(['93.184.216.34/bild.jpg' => Http::response($picture, 200, ['Content-Type' => 'image/jpeg']), '93.184.216.34/*' => Http::response('<html><head><title>x</title><meta property="og:title" content="Das &quot;beste&quot; {Haus}"><meta property="og:image" content="/bild.jpg"></head></html>')]);

        $markdown = Volt::test('pages.index')->instance()->linkCard('https://93.184.216.34/artikel?a={1}');
        $this->assertStringContainsString('title="Das ”beste” (Haus)"', $markdown);
        $page = $this->page($user, $household->id, $markdown);
        Attachment::attachReferencedTo($page, $user);
        $this->assertSame($page->id, Attachment::firstOrFail()->item_id);

        $sent = count(Http::recorded());
        $html = NoteMarkdown::toHtml($page, $user);
        $this->assertStringContainsString('href="https://93.184.216.34/artikel?a=%7B1%7D"', $html);
        $this->assertStringContainsString('/attachments/'.Attachment::firstOrFail()->id, $html);
        $this->assertStringNotContainsString('<img', NoteMarkdown::publicToHtml($page, 'token', []));
        $this->assertCount($sent, Http::recorded());

        // The app puts it in the same way, and the picture belongs to the page once it is saved.
        $this->withToken(ApiToken::issue($user, 'iPhone'));
        $line = $this->postJson(route('api.v1.links.preview'), ['url' => 'https://93.184.216.34/artikel'])->assertOk()->json('data.markdown');
        $this->putJson(route('api.v1.pages.update', $page->id), ['body' => $line])->assertOk();
        $this->assertSame($page->id, Attachment::latest('id')->firstOrFail()->item_id);
        $this->postJson(route('api.v1.links.preview'), ['url' => 'ftp://x'])->assertStatus(422);
        $sent = count(Http::recorded());

        // Neither other schemes nor the own network.
        $this->assertNull(LinkCards::markdown('javascript:alert(1)', $user, $household->id));
        $this->assertSame(':::embed {type="link" url="http://127.0.0.1/geheim"} :::', LinkCards::markdown('http://127.0.0.1/geheim', $user, $household->id));
        $this->assertSame('', trim(NoteMarkdown::toHtml($this->page($user, $household->id, ':::embed {type="link" url="javascript:alert(1)"} :::', 'Böse'), $user)));
        $this->assertCount($sent, Http::recorded());
    }
}
