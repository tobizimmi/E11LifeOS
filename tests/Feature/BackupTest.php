<?php

namespace Tests\Feature;

use App\Jobs\RunAdminCommand;
use App\Models\Item;
use App\Support\Backup\BackupLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/e11-backup-test-'.uniqid();
        config(['backup.path' => $this->directory, 'backup.keep' => 2]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        File::delete(storage_path('app/private/backup-test.txt'));

        parent::tearDown();
    }

    public function test_a_backup_contains_the_database_and_the_uploaded_files_and_old_ones_are_removed(): void
    {
        [, $household] = $this->memberWithHousehold();
        Item::factory()->note()->for($household)->create(['title' => "Omas Rezept, mit 'Apostroph'"]);
        File::put(storage_path('app/private/backup-test.txt'), 'Anhang');

        File::ensureDirectoryExists($this->directory);
        File::put($this->directory.'/e11lifeos-2026-01-01-000000.zip', 'alt');
        File::put($this->directory.'/e11lifeos-2026-01-02-000000.zip', 'alt');

        $this->artisan('backup:run')->assertSuccessful();

        $backups = File::glob($this->directory.'/e11lifeos-*.zip');
        $this->assertCount(2, $backups);
        $this->assertFileDoesNotExist($this->directory.'/e11lifeos-2026-01-01-000000.zip');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(end($backups)));
        $sql = $zip->getFromName('database.sql');
        $this->assertMatchesRegularExpression('/CREATE TABLE [`"]items[`"]/', $sql);
        $this->assertMatchesRegularExpression("/'Omas Rezept, mit (''|\\\\')Apostroph(''|\\\\')'/", $sql);
        $this->assertSame('Anhang', $zip->getFromName('files/private/backup-test.txt'));
        $zip->close();
    }

    public function test_many_backups_of_one_day_do_not_push_out_earlier_days(): void
    {
        File::ensureDirectoryExists($this->directory);
        config(['backup.keep' => 3]);
        foreach (['2026-01-01-031500', '2026-01-02-031500', '2026-01-03-031500', '2026-01-04-031500', '2026-01-04-120000', '2026-01-04-130000'] as $at) {
            File::put($this->directory."/e11lifeos-{$at}.zip", 'alt');
        }
        $this->travelTo('2026-01-04 14:00');
        $this->artisan('backup:run', ['--local' => true])->assertSuccessful();

        $this->assertSame(['2026-01-02-031500', '2026-01-03-031500', '2026-01-04-130000', '2026-01-04-140000'], array_map(fn (string $file): string => substr(basename($file, '.zip'), 10), File::glob($this->directory.'/e11lifeos-*.zip')));
    }

    public function test_the_database_alone_is_kept_every_two_hours_and_copied_off_the_server(): void
    {
        [, $household] = $this->memberWithHousehold();
        Item::factory()->note()->for($household)->create(['title' => 'Zwischenstand']);
        File::ensureDirectoryExists($this->directory.'/database');
        foreach (range(1, 24) as $hour) {
            File::put($this->directory.sprintf('/database/e11lifeos-db-2026-01-01-%02d0000.sql.gz', $hour), 'alt');
        }
        config(['backup.remote_url' => 'https://dav.example.com/e11/', 'backup.encryption_password' => 'sehr-geheim']);
        Http::fake(['dav.example.com/*' => Http::sequence()->push('', 201)->push('<d:multistatus xmlns:d="DAV:"/>', 207)]);

        $this->artisan('backup:database')->assertSuccessful();

        $files = File::glob($this->directory.'/database/*');
        $this->assertCount(24, $files);
        $this->assertStringContainsString('Zwischenstand', (string) gzdecode((string) File::get((string) end($files))));
        $this->assertStringEndsWith('.sql.gz.enc', Http::recorded()[0][0]->url());
        $this->assertStringNotContainsString('Zwischenstand', Http::recorded()[0][0]->body());
    }

    public function test_an_admin_starts_a_backup_and_sees_whether_the_copy_off_the_server_worked(): void
    {
        [$admin] = $this->memberWithHousehold();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        Http::fake(['dav.example.com/*' => Http::sequence()->push('', 201)->push('<d:multistatus xmlns:d="DAV:"/>', 207)->push('voll', 507)]);

        // Nothing set up: the page says what is missing. (Jobs run at once in the tests.)
        Volt::test('admin.system')->call('backUpNow')->assertSee('nur auf diesem Server');

        config(['backup.remote_url' => 'https://dav.example.com/e11/', 'backup.encryption_password' => 'sehr-geheim']);
        Volt::test('admin.system')->call('backUpNow')->assertSee('außer Haus kopiert');
        Volt::test('admin.system')->call('backUpNow')->assertSee('Kopie außer Haus ist fehlgeschlagen');

        $sent = count(Http::recorded());
        $this->artisan('backup:run', ['--local' => true])->assertSuccessful();
        $this->assertCount($sent, Http::recorded());

        $this->actingAs($this->addMemberTo($admin->currentHousehold()));
        Volt::test('admin.system')->assertForbidden();
    }

    public function test_a_backup_cut_off_by_a_restart_does_not_look_as_if_it_still_ran(): void
    {
        [$admin] = $this->memberWithHousehold();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        Cache::forever(RunAdminCommand::cacheKey('backup'), ['status' => 'running', 'at' => now()->subMinutes(5)->toIso8601String(), 'output' => '']);

        $this->assertTrue(BackupLock::acquire());
        Volt::test('admin.system')->assertSee('Das Backup wird erstellt');
        $this->artisan('backup:run')->assertFailed();
        BackupLock::release();
        Volt::test('admin.system')->assertSee('Das letzte Backup wurde unterbrochen');

        File::ensureDirectoryExists($this->directory);
        File::put($this->directory.'/e11lifeos-2026-01-01-000000.zip.enc', 'halb');
        Volt::test('admin.system')->call('backUpNow')->assertSee('nur auf diesem Server');
        $this->assertSame([], File::glob($this->directory.'/*.enc'));
    }
}
