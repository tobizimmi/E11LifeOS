<?php

namespace Tests\Feature;

use App\Models\DriveFile;
use App\Models\NetworkDrive;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * On MySQL this runs without a surrounding transaction: its full-text index only knows committed rows.
 */
class DriveContentSearchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return config('database.default') === 'sqlite' ? ['sqlite'] : [];
    }

    protected function tearDown(): void
    {
        User::query()->delete();

        parent::tearDown();
    }

    public function test_documents_are_found_by_beginnings_of_words_in_their_text_and_folder(): void
    {
        $drive = NetworkDrive::factory()->create();
        DriveFile::factory()->for($drive, 'drive')->create(['name' => 'scan1.pdf', 'path' => 'Versicherung/scan1.pdf', 'content' => 'Beitragsrechnung für die Müller-Haftpflicht und Hausrat 2025/114']);
        DriveFile::factory()->for($drive, 'drive')->create(['name' => 'scan2.pdf', 'path' => 'Auto/scan2.pdf', 'content' => 'Beitragsrechnung der Werkstatt']);
        $found = fn (string $term) => DriveFile::query()->matching($term)->orderBy('name')->pluck('name')->all();

        $this->assertSame(['scan1.pdf', 'scan2.pdf'], $found('beitragsrech'));
        $this->assertSame(['scan1.pdf'], $found('Müller-Haft'));
        $this->assertSame(['scan1.pdf'], $found('beitragsrechnung versicherung'));
        $this->assertSame(['scan1.pdf'], $found('2025/114'));
        $this->assertSame(['scan2.pdf'], $found('auto werkstatt'));
        $this->assertSame([], $found('+"Beitragsrechnung" -nichts* (kaputt'));
    }
}
