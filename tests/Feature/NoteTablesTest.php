<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\PageRevision;
use App\Models\User;
use App\Support\NoteMarkdown;
use App\Support\Pages\NoteTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Plain tables in pages: they scroll sideways and become collections without losing anything.
 */
class NoteTablesTest extends TestCase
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

    private function page(string $body, string $visibility = Item::VISIBILITY_SHARED): Item
    {
        return Item::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Gutschein Speicher', 'visibility' => $visibility, 'content' => ['body' => $body]]);
    }

    public function test_a_table_becomes_a_private_collection_in_the_same_place(): void
    {
        $body = "Vorher\n\n| Gutscheinart | Gutscheinnummer | Wert | Gültigkeitsdatum | Notiz |\n| --- | --- | --- | --- | --- |\n"
            ."| **Rewe** | 0012345678 | 25,50 € | 31.12.2027 | erste<br>zweite |\n| Ikea \\| Online | 4711 | 10 € |  | [Shop](https://example.test/a) |\n|  |  |  |  |  |\n<!--colwidths:100,0,0,0,0-->\n\nNachher";
        $page = $this->page($body, Item::VISIBILITY_PRIVATE);
        $key = NoteTables::find($body)[0]['key'];

        Volt::test('pages.index', ['item' => $page->id])->assertSee('Filtern, sortieren und rechnen')->call('tableToCollection', 0, $key);

        $collection = Collection::where('parent_id', $page->id)->firstOrFail();
        $this->assertTrue($collection->isPrivate());
        $this->assertSame('Gutscheinart', $collection->title_name);
        $this->assertSame(['text', 'number', 'date', 'long_text'], $collection->properties->pluck('type')->all());
        $entries = Item::where('collection_id', $collection->id)->orderBy('position')->get();
        $this->assertSame(['Rewe', 'Ikea | Online'], $entries->pluck('title')->all());
        $this->assertSame([Item::VISIBILITY_PRIVATE], $entries->pluck('visibility')->unique()->all());
        $this->assertEquals(['0012345678', 25.5, '2027-12-31', "erste\nzweite"], array_values($entries[0]->properties));
        $this->assertStringContainsString('https://example.test/a', (string) $entries[1]->propertyValue($collection->properties[3]));
        $this->assertSame("Vorher\n\n:::embed {type=\"collection\" collection=\"{$collection->id}\"} :::\n\nNachher", $page->fresh()->body());
        $this->assertSame($body, PageRevision::where('item_id', $page->id)->firstOrFail()->body);
    }

    public function test_empty_columns_get_their_kind_from_their_name(): void
    {
        $page = $this->page("| Gutscheinart | Gutscheinnummer | Bilder | Gültigkeitsdatum | Betrag |\n|---|---|---|---|---|\n|  |  |  |  |  |");
        $collection = NoteTables::convert($page, NoteTables::find($page->body())[0], $this->user);

        $this->assertSame(['text', 'image', 'date', 'number'], $collection->properties()->pluck('type')->all());
        $this->assertSame(0, $collection->items()->count());
    }

    public function test_codes_keep_every_digit_and_pictures_are_copied(): void
    {
        Storage::fake(Attachment::DISK);
        $page = $this->page('');
        $file = Attachment::storeUpload(UploadedFile::fake()->image('bon.jpg'), $this->household->id, $page->id, $this->user->id);
        $page->update(['content' => ['body' => "| Name | PLZ | Zahl | Foto |\n|---|---|---|---|\n| A | 45678 | 45678 | {$file->markdown()} |"]]);
        $collection = NoteTables::convert($page, NoteTables::find($page->body())[0], $this->user);
        $entry = $collection->items()->firstOrFail();

        $this->assertSame(['number', 'number', CollectionProperty::TYPE_IMAGE], $collection->properties->pluck('type')->all());
        $this->assertEquals(45678, $entry->propertyValue($collection->properties[1]));
        $copy = Attachment::findOrFail($entry->propertyValue($collection->properties[2])[0]);
        $this->assertNotSame($file->id, $copy->id);
        $this->assertSame($entry->id, $copy->item_id);
        Storage::disk(Attachment::DISK)->assertExists([$file->path, $copy->path]);
    }

    public function test_only_the_table_that_was_seen_is_changed(): void
    {
        $page = $this->page("```\n| a | b |\n|---|---|\n```\n\n| Eins | Zwei |\n|---|---|\n| 1 | 2 |\n\n:::callout {type=\"tip\"}\n| Drei | [[Seite|Name]] |\n|---|---|\n| 3 | 4 |\n:::");
        $tables = NoteTables::find($page->body());
        $this->assertSame([['Eins', 'Zwei'], ['Drei', '[[Seite|Name]]']], array_column($tables, 'head'));

        $component = Volt::test('pages.index', ['item' => $page->id]);
        $component->call('tableToCollection', 0, $tables[1]['key']);
        $component->call('tableToCollection', 0, '', 3);
        $this->assertSame(0, Collection::where('parent_id', $page->id)->count());

        $component->call('tableToCollection', 1, '', 2);
        $this->assertStringContainsString("| Eins | Zwei |\n|---|---|\n| 1 | 2 |\n\n:::callout {type=\"tip\"}\n:::embed", $page->fresh()->body());
    }

    public function test_a_table_is_changed_right_while_writing(): void
    {
        $page = $this->page('Alt');
        Volt::test('pages.index', ['item' => $page->id])->call('write')
            ->call('finishWithCollection', 'Gutscheine', "| Name | Wert |\n| --- | --- |\n| Rewe | 25 |", 0, 1)->assertSet('writing', false);

        $this->assertSame('Gutscheine', Collection::where('parent_id', $page->id)->firstOrFail()->name);
        $this->assertStringStartsWith(':::embed {type="collection"', $page->fresh()->body());
    }

    public function test_tables_scroll_and_have_no_button_where_it_would_not_work(): void
    {
        $page = $this->page("| a | b |\n|---|---|\n| 1 | 2 |\n\n> | c | d |\n> |---|---|\n> | 3 | 4 |");
        $html = NoteMarkdown::toHtml($page, $this->user);
        $this->assertSame(2, substr_count($html, '<div class="note-table"><table>'));
        $this->assertStringNotContainsString('tableToCollection', $html);
        // A table in a quote cannot be told apart safely.
        $this->assertStringNotContainsString('tableToCollection', implode('', NoteMarkdown::parts($page, $this->user)));
    }

    public function test_the_app_gets_the_line_for_its_text_and_strangers_nothing(): void
    {
        $source = "| Name | Menge |\n| --- | --- |\n| Brot | 2 |";
        $page = $this->page($source, Item::VISIBILITY_PRIVATE);
        $partner = $this->addMemberTo($this->household);
        $answer = $this->withToken(ApiToken::issue($this->user, 'iPhone'))->postJson("/api/v1/pages/{$page->id}/table", ['source' => $source])->assertCreated()->json('data');
        $this->assertSame(":::embed {type=\"collection\" collection=\"{$answer['id']}\"} :::", $answer['embed']);
        $this->assertSame($source, $page->fresh()->body());

        $this->app['auth']->forgetGuards();
        $this->withToken(ApiToken::issue($partner, 'iPhone'))->postJson("/api/v1/pages/{$page->id}/table", ['source' => $source])->assertNotFound();
        $this->assertSame(1, Collection::where('parent_id', $page->id)->count());
    }
}
