<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Bookmark;
use App\Models\BusinessProfile;
use App\Models\ExternalLink;
use App\Models\HealthEntry;
use App\Models\HealthProfile;
use App\Models\Item;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Whoever closes an account or a household leaves no files behind, and takes none from the others.
 */
class OwnedFilesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('secure');
    }

    private function file(string $disk, string $path): string
    {
        Storage::disk($disk)->put($path, 'x');

        return $path;
    }

    public function test_closing_an_account_removes_its_files_and_keeps_those_of_shared_pages(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->addMemberTo($household);
        $journal = $this->file('local', 'journal/'.$user->id.'/a1.jpg');
        JournalEntry::factory()->create(['user_id' => $user->id, 'photos' => [$journal]]);
        $logo = $this->file('local', 'logos/b2.png');
        BusinessProfile::factory()->create(['user_id' => $user->id, 'household_id' => $household->id])->forceFill(['logo_path' => $logo])->save();
        $entry = HealthEntry::factory()->create(['health_profile_id' => HealthProfile::factory()->create(['user_id' => $user->id])->id]);
        $letter = $this->file('secure', 'external/'.$household->id.'/c3.pdf');
        $link = ExternalLink::create(['household_id' => $household->id, 'created_by' => $user->id, 'linkable_type' => 'health_entry', 'linkable_id' => $entry->id, 'kind' => ExternalLink::FILE, 'path' => $letter, 'title' => 'Befund']);
        $page = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => Item::VISIBILITY_SHARED]);
        $picture = $this->file('secure', 'attachments/'.$household->id.'/d4.jpg');
        Attachment::create(['household_id' => $household->id, 'item_id' => $page->id, 'created_by' => $user->id, 'path' => $picture, 'original_name' => 'd.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);

        $user->delete();

        Storage::disk('local')->assertMissing($journal);
        Storage::disk('local')->assertMissing($logo);
        Storage::disk('secure')->assertMissing($letter);
        $this->assertNull($link->fresh());
        Storage::disk('secure')->assertExists($picture);
        $this->assertNotNull($page->fresh());
    }

    public function test_deleting_a_household_removes_its_files_only(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$other, $elsewhere] = $this->memberWithHousehold();
        $mine = $this->file('local', 'bookmarks/1/a1.jpg');
        $theirs = $this->file('local', 'bookmarks/2/b2.jpg');
        Bookmark::factory()->create(['household_id' => $household->id, 'created_by' => $user->id])->forceFill(['image_path' => $mine])->save();
        Bookmark::factory()->create(['household_id' => $elsewhere->id, 'created_by' => $other->id])->forceFill(['image_path' => $theirs])->save();

        $household->delete();

        Storage::disk('local')->assertMissing($mine);
        Storage::disk('local')->assertExists($theirs);
    }

    public function test_photos_taken_one_after_another_are_added_and_can_be_removed(): void
    {
        [$user] = $this->memberWithHousehold();

        Volt::actingAs($user)->test('support.index')
            ->set('files', [UploadedFile::fake()->image('eins.jpg')])->set('files', [UploadedFile::fake()->image('zwei.jpg')])->assertCount('files', 2)
            ->call('removeUpload', 'files', 0)->assertCount('files', 1)
            ->call('removeUpload', 'files', 5)->assertStatus(422);
    }
}
