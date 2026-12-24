<?php

namespace Tests\Feature;

use App\Models\DriveFile;
use App\Models\Item;
use App\Models\Learning;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\NetworkDrive;
use App\Models\PaperlessInstance;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Drives\DriveFileText;
use App\Support\Drives\DriveIndexer;
use App\Support\Search\DocumentSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use ZipArchive;

class DocumentSearchTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const URL = 'https://93.184.216.34/dav/';

    private bool $offline = false;

    /**
     * @var array<string, array<string, string|null>> Folder => name => contents (null = folder)
     */
    private array $tree = [
        '' => ['Steuer' => null, '@eaDir' => null, 'notiz.txt' => 'Der Schornsteinfeger kommt im Mai'],
        'Steuer' => ['2025' => null, 'Übersicht.csv' => 'Posten;Betrag'],
        'Steuer/2025' => ['Bescheid.txt' => 'Festsetzung der Einkommensteuer'],
    ];

    private function fakeDrive(): void
    {
        Http::fake(['93.184.216.34/*' => function (Request $request) {
            if ($this->offline) {
                throw new ConnectionException('timeout');
            }

            $path = trim(rawurldecode(substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/dav/'))), '/');

            if ($request->method() !== 'PROPFIND') {
                $folder = str_contains($path, '/') ? dirname($path) : '';

                return Http::response((string) $this->tree[$folder][basename($path)]);
            }

            if (! isset($this->tree[$path])) {
                return Http::response('', 403);
            }

            $xml = '<d:response><d:href>/dav/'.implode('/', array_map('rawurlencode', explode('/', $path))).'</d:href></d:response>';

            foreach ($this->tree[$path] as $name => $contents) {
                $type = $contents === null ? '<d:collection/>' : '';
                $size = $contents === null ? '' : '<d:getcontentlength>'.strlen($contents).'</d:getcontentlength>';
                $xml .= '<d:response><d:href>/dav/'.implode('/', array_map('rawurlencode', explode('/', ltrim($path.'/'.$name, '/')))).'</d:href><d:propstat><d:prop><d:resourcetype>'.$type.'</d:resourcetype>'.$size.'</d:prop></d:propstat></d:response>';
            }

            return Http::response('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">'.$xml.'</d:multistatus>', 207);
        }]);
    }

    /**
     * @return array{0: User, 1: NetworkDrive}
     */
    private function indexedDrive(): array
    {
        [$user] = $this->memberWithHousehold();
        $drive = NetworkDrive::factory()->for($user)->create(['url' => self::URL]);
        $this->fakeDrive();
        $result = app(DriveIndexer::class)->run($drive, now()->addMinute());
        $this->assertTrue($result['complete']);

        return [$user, $drive->refresh()];
    }

    public function test_the_index_knows_all_files_with_their_text_and_leaves_out_system_folders(): void
    {
        [, $drive] = $this->indexedDrive();

        $this->assertSame(['Steuer', 'Steuer/2025', 'Steuer/2025/Bescheid.txt', 'Steuer/Übersicht.csv', 'notiz.txt'], $drive->files->pluck('path')->sort()->values()->all());
        $this->assertSame('Festsetzung der Einkommensteuer', $drive->files()->where('name', 'Bescheid.txt')->sole()->content);
        $this->assertNotNull($drive->indexed_at);

        // Fresh enough: nothing is asked again.
        $requests = count(Http::recorded());
        app(DriveIndexer::class)->run($drive, now()->addMinute());
        $this->assertCount($requests, Http::recorded());
    }

    public function test_the_next_walk_follows_changes_and_an_unreachable_drive_keeps_its_index(): void
    {
        [, $drive] = $this->indexedDrive();
        $this->travel(1)->days();

        $this->offline = true;
        $this->assertFalse(app(DriveIndexer::class)->run($drive, now()->addMinute())['complete']);
        $this->assertSame(5, $drive->files()->count());
        $this->assertNotNull($drive->refresh()->last_error);

        $this->offline = false;
        $this->tree['']['notiz.txt'] = 'Neuer, längerer Inhalt über die Heizung im Keller';
        unset($this->tree['Steuer/2025']['Bescheid.txt'], $this->tree['Steuer']['Übersicht.csv']);
        app(DriveIndexer::class)->run($drive, now()->addMinute());

        $this->assertSame(['Steuer', 'Steuer/2025', 'notiz.txt'], $drive->files()->pluck('path')->sort()->values()->all());
        $this->assertStringContainsString('Heizung', (string) $drive->files()->where('name', 'notiz.txt')->sole()->content);
        $this->assertNull($drive->refresh()->last_error);
    }

    public function test_a_walk_continues_where_the_time_ran_out(): void
    {
        [$user] = $this->memberWithHousehold();
        $drive = NetworkDrive::factory()->for($user)->create(['url' => self::URL]);
        $this->fakeDrive();

        $first = app(DriveIndexer::class)->run($drive, now()->subSecond());
        $this->assertFalse($first['complete']);
        $this->assertSame(1, $first['listed']);

        $this->artisan('drives:index')->assertSuccessful();
        $this->assertSame(5, $drive->files()->count());
        $this->assertNotNull($drive->refresh()->indexed_at);
    }

    public function test_a_folder_without_permission_does_not_lose_or_stop_anything(): void
    {
        [, $drive] = $this->indexedDrive();
        $this->travel(1)->days();
        unset($this->tree['Steuer/2025']);

        $this->assertTrue(app(DriveIndexer::class)->run($drive, now()->addMinute())['complete']);
        $this->assertTrue($drive->files()->where('path', 'Steuer/2025/Bescheid.txt')->exists());
    }

    public function test_files_are_found_by_name_and_folder_only_by_their_owner(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        $drive = NetworkDrive::factory()->for($user)->create(['url' => self::URL]);
        NetworkDrive::factory()->for($partner)->create();
        DriveFile::factory()->for($drive, 'drive')->create(['name' => 'Kaufvertrag_100%.pdf', 'path' => 'Haus/Kaufvertrag_100%.pdf']);
        DriveFile::factory()->for($drive, 'drive')->create(['name' => 'Foto.jpg', 'path' => 'Urlaub/Foto.jpg']);

        $this->actingAs($user);
        Volt::test('search-documents', ['source' => 'drives', 'heading' => 'Laufwerke'])
            ->call('search', 'haus kauf')->assertSee('Kaufvertrag_100%.pdf')->assertSee('NAS/Haus')->assertDontSee('Foto.jpg')
            ->assertSeeHtml(e(route('drives.download', ['drive' => $drive->id, 'path' => 'Haus/Kaufvertrag_100%.pdf'])))
            // Wildcards of the database are ordinary characters here.
            ->call('search', '0%.p')->assertSee('Kaufvertrag')
            ->call('search', 'F_to')->assertDontSee('Foto.jpg');

        $this->actingAs($partner);
        Volt::test('search-documents', ['source' => 'drives', 'heading' => 'Laufwerke'])->call('search', 'kaufvertrag')->assertSet('hits', []);
    }

    public function test_another_address_or_switching_off_contents_clears_what_was_stored(): void
    {
        [, $drive] = $this->indexedDrive();

        $drive->update(['search_contents' => false]);
        $this->assertSame(0, $drive->files()->whereNotNull('content')->count());
        app(DriveIndexer::class)->run($drive, now()->addMinute());
        $this->assertSame(0, $drive->files()->whereNotNull('content')->count());

        $drive->update(['name' => 'Anders']);
        $this->assertSame(5, $drive->files()->count());
        $drive->update(['url' => 'https://93.184.216.34/andere/']);
        $this->assertSame(0, $drive->files()->count());
        $this->assertNull($drive->indexed_at);
    }

    public function test_the_text_of_office_documents_and_old_encodings_is_read(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'test');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:p><w:r><w:t>Miet</w:t></w:r><w:r><w:t>vertrag</w:t></w:r></w:p><w:p><w:r><w:t>Kaution &amp; Miete</w:t></w:r></w:p></w:document>');
        $zip->addFromString('word/styles.xml', '<w:style>Unwichtig</w:style>');
        $zip->close();
        $this->assertSame('Mietvertrag Kaution & Miete', DriveFileText::extract($path, 'Vertrag.DOCX'));

        file_put_contents($path, mb_convert_encoding('Prüfbericht Öl', 'Windows-1252', 'UTF-8'));
        $this->assertSame('Prüfbericht Öl', DriveFileText::extract($path, 'a.txt'));

        file_put_contents($path, 'kein Archiv');
        $this->assertNull(DriveFileText::extract($path, 'kaputt.xlsx'));
        unlink($path);
        $this->assertFalse(DriveFileText::supports('film.mp4'));
    }

    public function test_paperless_searches_beginnings_of_words_when_whole_words_find_nothing(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $instance = PaperlessInstance::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
        Http::fake(['paperless.test/api/documents/*' => fn (Request $request) => Http::response(['results' => $request['query'] === 'haft* versich*'
            ? [['id' => 9, 'title' => 'Police', 'created' => '2024-05-01', '__search_hit__' => ['highlights' => 'Ihre <span class="match">Haftpflichtversicherung</span> &amp; mehr<script>']]]
            : []])]);

        $this->actingAs($user);
        Volt::test('search-documents', ['source' => 'paperless'])->call('search', 'haft versich')
            ->assertSee('Police')->assertSee('Ihre Haftpflichtversicherung & mehr')
            ->assertSeeHtml(route('paperless.archive', [$instance->id, 9, 'preview']));
    }

    public function test_a_source_that_fails_says_so_and_unconnected_sources_are_not_searched(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        Http::fake(fn () => Http::response('down', 503));

        $this->assertSame([], DocumentSearch::sources($user));
        Volt::test('search-documents', ['source' => 'paperless'])->call('search', 'steuer')->assertSet('failed', false);
        Http::assertNothingSent();

        PaperlessInstance::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
        Volt::test('search-documents', ['source' => 'paperless'])->call('search', 'steuer')->assertSee('Gerade nicht erreichbar.');
    }

    public function test_google_drive_is_searched_live_and_only_links_to_google_are_shown(): void
    {
        [$user] = $this->memberWithHousehold();
        NetworkDrive::factory()->for($user)->create(['type' => 'google', 'name' => 'Mein Drive', 'token' => ['access_token' => 'valid', 'expires_at' => now()->addHour()->getTimestamp()]]);
        Http::fake(['www.googleapis.com/drive/v3/files*' => Http::response(['files' => [
            ['id' => '1', 'name' => "O'Neill Vertrag", 'webViewLink' => 'https://drive.google.com/file/d/1/view', 'modifiedTime' => '2026-01-02T10:00:00Z'],
            ['id' => '2', 'name' => 'Falle', 'webViewLink' => 'https://boese.example/'],
        ]])]);

        $this->actingAs($user);
        Volt::test('search-documents', ['source' => 'google'])->call('search', "o'neill")
            ->assertSee("O'Neill Vertrag")->assertSee('02.01.2026')->assertDontSee('Falle');
        Http::assertSent(fn (Request $request) => $request['q'] === "fullText contains 'o\\'neill' and trashed = false");
    }

    public function test_mails_are_found_by_their_text_only_in_the_own_accounts(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        $account = MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);
        MailAccount::factory()->create(['user_id' => $partner->id, 'household_id' => $household->id]);
        MailMessage::factory()->create(['mail_account_id' => $account->id, 'subject' => 'Ihre Buchung', 'body_text' => 'Der Flug nach Lissabon startet um 9 Uhr']);

        $this->actingAs($user);
        Volt::test('search-documents', ['source' => 'mail'])->call('search', 'lissabon buchung')->assertSee('Ihre Buchung')->assertSee('Flug nach Lissabon');
        $this->actingAs($partner);
        Volt::test('search-documents', ['source' => 'mail'])->call('search', 'lissabon')->assertDontSee('Ihre Buchung');
    }

    public function test_the_app_search_covers_lessons_and_bookings(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        Learning::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'title' => 'Geduld lohnt', 'body' => 'Beim Zugvogel warten']);
        Transaction::factory()->create(['household_id' => $household->id, 'user_id' => $user->id, 'counterparty' => 'Zugvogel GmbH']);
        Item::factory()->note()->for($household)->create(['title' => 'Anderes']);

        $this->actingAs($user);
        Volt::test('search-palette')->set('query', 'zugvogel')->assertSee('Zugvogel GmbH')->assertSee('Geduld lohnt')->assertDontSee('Anderes');
        // Bookings are personal.
        $this->actingAs($partner);
        Volt::test('search-palette')->set('query', 'zugvogel')->assertDontSee('Zugvogel GmbH');
    }
}
