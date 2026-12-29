<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Collection;
use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\PageRevision;
use App\Models\RecordVersion;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Support\Backup\BackupSearch;
use App\Support\Backup\DumpReader;
use App\Support\Trash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * One record out of a backup, without touching anything of today.
 */
class BackupSearchTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $admin;

    private Household $household;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->admin, $this->household] = $this->memberWithHousehold();
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($this->admin);
        $this->directory = sys_get_temp_dir().'/e11-search-'.uniqid();
        config(['backup.path' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        Storage::disk('local')->deleteDirectory('backup-search-test');
        Storage::disk('local')->deleteDirectory('trash');

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function mine(): array
    {
        return ['household_id' => $this->household->id, 'created_by' => $this->admin->id, 'visibility' => 'shared'];
    }

    public function test_a_table_that_is_gone_comes_back_with_entries_and_files(): void
    {
        $table = Collection::factory()->create($this->mine() + ['name' => "Omas 'Schätze'"]);
        $entry = Item::factory()->create($this->mine() + ['collection_id' => $table->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Ring', 'content' => ['body' => "Zeile 1\nZeile 'zwei'; \\ Ende"]]);
        Storage::disk('local')->put('backup-search-test/foto.jpg', 'Bild');
        $file = Attachment::create(['household_id' => $this->household->id, 'item_id' => $entry->id, 'created_by' => $this->admin->id, 'path' => 'backup-search-test/foto.jpg', 'original_name' => 'foto.jpg', 'mime_type' => 'image/jpeg', 'size' => 4]);
        $before = $entry->fresh()?->getAttributes();
        $this->artisan('backup:run', ['--local' => true])->assertSuccessful();
        Trash::without(fn () => $table->delete());
        Storage::disk('local')->delete('backup-search-test/foto.jpg');

        Volt::test('trash.backup')->set('kind', 'Collection')->set('words', 'schätze')->call('find')->assertSee('Gibt es heute nicht mehr')
            ->call('take', $table->id)->assertDispatched('toast');
        $this->assertModelMissing($table);
        $this->assertTrue(Trash::restore(Trash::of($this->admin)->sole()));

        $this->assertEquals($before, $entry->fresh()?->getAttributes());
        $this->assertModelExists($file);
        $this->assertSame('Bild', Storage::disk('local')->get('backup-search-test/foto.jpg'));
    }

    public function test_what_differs_becomes_an_earlier_version(): void
    {
        $person = Contact::factory()->create($this->mine() + ['name' => 'Oma', 'phone' => '0123']);
        $page = Item::factory()->create($this->mine() + ['type' => Item::TYPE_NOTE, 'title' => 'Plan', 'content' => ['body' => 'Alt']]);
        $trip = Trip::factory()->create($this->mine() + ['title' => 'Rom']);
        TripStop::factory()->create(['trip_id' => $trip->id, 'title' => 'Forum']);
        $this->artisan('backup:database')->assertSuccessful();
        $source = (string) array_key_first(BackupSearch::sources());
        DB::table('contacts')->update(['phone' => null]);
        DB::table('items')->where('id', $page->id)->update(['content' => json_encode(['body' => 'Neu'])]);
        Trash::without(fn () => $trip->delete());

        $this->assertSame(['different', 'different', 'missing'], array_map(fn (array $of): string => BackupSearch::find($this->admin, $source, ...$of)[0]['state'], [['Contact', 'om'], ['Item', 'plan'], ['Trip', '']]));
        $this->assertSame(['changed', 'page', 'trash'], [BackupSearch::take($this->admin, $source, 'Contact', $person->id), BackupSearch::take($this->admin, $source, 'Item', $page->id), BackupSearch::take($this->admin, $source, 'Trip', $trip->id)]);
        $this->assertSame(['phone' => '0123'], RecordVersion::sole()->fields);
        $this->assertSame('Alt', PageRevision::sole()->body);
        $this->assertNull($person->refresh()->phone, 'Nothing of today is overwritten.');
        $this->assertTrue(Trash::restore(Trash::of($this->admin)->sole()));
        $this->assertSame(['Forum'], TripStop::where('trip_id', $trip->id)->pluck('title')->all());
        $page->refresh()->update(['content' => ['body' => 'Alt']]);
        $this->assertNull(BackupSearch::take($this->admin, $source, 'Item', $page->id));
    }

    public function test_an_administrator_finds_only_what_they_may_see(): void
    {
        $other = $this->addMemberTo($this->household);
        $private = Contact::factory()->create(['household_id' => $this->household->id, 'created_by' => $other->id, 'visibility' => 'private', 'name' => 'Geheim']);
        [$stranger, $elsewhere] = $this->memberWithHousehold();
        Contact::factory()->create(['household_id' => $elsewhere->id, 'created_by' => $stranger->id, 'visibility' => 'shared', 'name' => 'Fremd']);
        $this->artisan('backup:database')->assertSuccessful();
        $source = (string) array_key_first(BackupSearch::sources());

        $this->assertSame([], BackupSearch::find($this->admin, $source, 'Contact', ''));
        Volt::test('trash.backup')->set('source', $source)->set('kind', 'Contact')->call('take', $private->id)->assertNotFound();
        $this->actingAs($other);
        Volt::test('trash.index')->assertDontSee('Backup');
        Volt::test('trash.backup')->assertForbidden();
    }

    public function test_rows_written_by_mysql_are_read_as_they_were(): void
    {
        File::ensureDirectoryExists($this->directory);
        $path = $this->directory.'/x.sql.gz';
        File::put($path, (string) gzencode("-- App backup, mysql, 2026\nINSERT INTO `other` (`id`) VALUES (9);\nINSERT INTO `items` (`id`, `title`, `content`, `price`, `gone`, `empty`) VALUES (7, 'O\\'Neil; (x), \\\"y\\\"', '{\\\"a\\\":\\\"1\\\\\\\\n2\\\"}\\n', -1.5, NULL, '');\n"));

        $rows = iterator_to_array((new DumpReader($path))->rows(['items']), false);
        $this->assertSame([['items', ['id' => 7, 'title' => 'O\'Neil; (x), "y"', 'content' => '{"a":"1\\\\n2"}'."\n", 'price' => -1.5, 'gone' => null, 'empty' => '']]], $rows);
    }
}
