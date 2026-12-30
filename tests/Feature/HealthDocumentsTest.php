<?php

namespace Tests\Feature;

use App\Models\HealthDocument;
use App\Models\HealthDocumentFile;
use App\Models\HealthEntry;
use App\Models\HealthProfile;
use App\Models\TrashEntry;
use App\Support\Security\Vault;
use App\Support\Trash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class HealthDocumentsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const PDF = "%PDF-1.4\nMeniskusriss links\n%%EOF";

    /** Files that were written during a test, below the folder of the member. */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            Storage::disk(HealthDocument::DISK)->deleteDirectory($folder);
        }

        parent::tearDown();
    }

    private function pdf(string $name = 'Befund Knie.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    /**
     * What really lies on the disk, without the decryption.
     */
    private function raw(string $path): string
    {
        return (string) file_get_contents(Storage::disk(HealthDocument::DISK)->path($path));
    }

    private function profileFor(int $userId): HealthProfile
    {
        $this->folders[] = HealthDocument::FOLDER.'/'.$userId;

        return HealthProfile::factory()->create(['user_id' => $userId]);
    }

    public function test_a_finding_is_stored_encrypted_and_opens_for_its_member_only(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $profile = $this->profileFor($user->id);
        $appointment = HealthEntry::factory()->create(['health_profile_id' => $profile->id, 'kind' => HealthEntry::APPOINTMENT, 'title' => 'Orthopäde']);
        $foreign = HealthEntry::factory()->create();
        $this->actingAs($user);

        $page = Volt::test('health.index', ['tab' => 'appointments'])->call('newDocument', $appointment->id)
            ->assertSet('tab', 'documents')->assertSet('document.health_entry_id', (string) $appointment->id)
            ->call('addDocuments')->assertHasErrors('documentFiles')
            ->set('documentFiles', [$this->pdf()])
            ->set('document.title', 'MRT Knie')->set('document.kind', 'imaging')->set('document.document_on', '2026-05-04')->set('document.doctor', 'Dr. Braun')->set('document.notes', 'Kontrolle')
            ->set('document.health_entry_id', (string) $foreign->id)->call('addDocuments')->assertHasErrors('document.health_entry_id')
            ->set('document.health_entry_id', (string) $appointment->id)->call('addDocuments')->assertHasNoErrors()
            ->assertSee('MRT Knie')->assertSee('Dr. Braun');

        // The unencrypted copy of the upload is gone at once.
        $left = array_filter(FileUploadConfiguration::storage()->allFiles(), fn (string $path): bool => str_contains((string) FileUploadConfiguration::storage()->get($path), 'Meniskusriss'));
        $this->assertSame([], array_values($left));

        $document = HealthDocument::sole();
        $this->assertSame([$user->id, $appointment->id, 'imaging'], [$document->user_id, $document->health_entry_id, $document->kind]);
        $this->assertStringNotContainsString('Meniskusriss', $this->raw($document->path));
        $row = json_encode(DB::table('health_documents')->first());
        // Whole texts: three letters alone turn up in encrypted text by chance now and then.
        foreach (['MRT Knie', 'Dr. Braun', 'Kontrolle', 'Befund Knie'] as $secret) {
            $this->assertStringNotContainsString($secret, $row);
        }

        $page->set('tab', 'appointments')->assertSee('MRT Knie');

        $this->get(route('health.documents.show', $document))->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $response = $this->get(route('health.documents.show', $document))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment', (string) $this->get(route('health.documents.show', ['document' => $document, 'download' => 1]))->headers->get('Content-Disposition'));

        $this->actingAs($this->addMemberTo($household));
        $this->get(route('health.documents.show', $document))->assertNotFound();
        Volt::test('health.index', ['profileId' => $profile->id, 'tab' => 'documents'])->assertDontSee('MRT Knie');
    }

    public function test_the_files_are_behind_the_protected_area(): void
    {
        $this->assertSame(Vault::HEALTH, Vault::areaOf('health.documents.show'));
        $this->assertSame(Vault::HEALTH, Vault::areaOf('health.documents.file'));

        config(['security.require_vault' => true]);
        [$user] = $this->memberWithHousehold();
        $document = HealthDocument::factory()->create(['health_profile_id' => $this->profileFor($user->id)->id]);
        Storage::disk(HealthDocument::DISK)->put($document->path, self::PDF);
        $this->folders[] = HealthDocument::FOLDER.'/1';

        $response = $this->actingAs($user)->get(route('health.documents.show', $document));
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_several_files_belong_together_and_dangerous_types_are_refused(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->profileFor($user->id);
        $this->actingAs($user);

        Volt::test('health.index', ['tab' => 'documents'])
            ->set('documentFiles', [UploadedFile::fake()->createWithContent('seite.html', '<script>alert(1)</script>')])->assertHasErrors('documentFiles.0')->call('removeDocumentFile', 0)
            ->set('documentFiles', [$this->pdf('a.pdf'), UploadedFile::fake()->image('b.jpg')])->set('document.title', 'Labor')->call('addDocuments')->assertHasNoErrors()
            ->set('documentFiles', [$this->pdf('Arztbrief Mai.pdf')])->call('addDocuments')->assertHasNoErrors();

        $this->assertSame([['Labor', 1], ['Arztbrief Mai', 0]], HealthDocument::withCount('files')->orderBy('id')->get()->map(fn (HealthDocument $document): array => [$document->title, $document->files_count])->all());
    }

    public function test_a_deleted_finding_and_a_deleted_person_come_back_with_their_files(): void
    {
        [$user] = $this->memberWithHousehold();
        $profile = $this->profileFor($user->id);
        $this->actingAs($user);
        $page = Volt::test('health.index', ['tab' => 'documents'])->set('documentFiles', [$this->pdf()])->set('document.title', 'MRT Knie')->call('addDocuments');
        $document = HealthDocument::sole();
        $page->call('editDocument', $document->id)->assertSet('document.title', 'MRT Knie')->set('document.title', 'MRT Knie links')->call('updateDocument')->assertHasNoErrors()->assertSee('MRT Knie links');

        $page->call('deleteDocument', $document->id);
        $this->assertSame(0, HealthDocument::count());
        $this->assertFalse(Storage::disk(HealthDocument::DISK)->exists($document->path));
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $this->assertSame(self::PDF, Storage::disk(HealthDocument::DISK)->get($document->path));

        $profile->delete();
        $this->assertFalse(Storage::disk(HealthDocument::DISK)->exists($document->path));
        $entry = TrashEntry::sole();
        $this->assertSame([Vault::HEALTH, false], [$entry->area, $entry->shared]);
        $this->assertTrue(Trash::restore($entry));
        $this->assertSame('MRT Knie links', HealthDocument::sole()->title);
        $this->assertSame(self::PDF, Storage::disk(HealthDocument::DISK)->get($document->path));

        $user->delete();
        $this->assertFalse(Storage::disk(HealthDocument::DISK)->exists($document->path));
    }

    public function test_the_app_uploads_changes_opens_and_deletes_documents(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $profile = $this->profileFor($user->id);
        $token = fn (string $email): string => $this->postJson('/api/v1/auth/login', ['username' => $email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withToken($token($user->email));
        $address = '/api/v1/health/profiles/'.$profile->id.'/documents';

        // Only after the password or Face ID.
        $this->post($address, ['kind' => 'lab', 'files' => [$this->pdf()]], ['Accept' => 'application/json'])->assertStatus(423);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();

        $this->post($address, ['kind' => 'lab'], ['Accept' => 'application/json'])->assertUnprocessable();
        $data = $this->post($address, ['kind' => 'lab', 'title' => 'Blutbild', 'doctor' => 'Dr. Meier', 'document_on' => '2026-05-04', 'files' => [$this->pdf()]], ['Accept' => 'application/json'])->assertCreated()->json('data.documents');
        $this->assertSame(['Blutbild', 'Dr. Meier', '2026-05-04', 'Befund Knie.pdf'], [$data[0]['title'], $data[0]['doctor'], $data[0]['document_on'], $data[0]['file']]);

        // What is not sent stays.
        $this->putJson($address.'/'.$data[0]['id'], ['title' => 'Großes Blutbild'])->assertOk()->assertJsonPath('data.documents.0.title', 'Großes Blutbild')
            ->assertJsonPath('data.documents.0.kind', 'lab')->assertJsonPath('data.documents.0.doctor', 'Dr. Meier')->assertJsonPath('data.documents.0.document_on', '2026-05-04');
        $this->assertSame(self::PDF, $this->get('/api/v1/health/documents/'.$data[0]['id'])->assertOk()->streamedContent());

        $partner = $this->addMemberTo($household);
        $this->app['auth']->forgetGuards();
        $this->withToken($token($partner->email))->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $this->getJson('/api/v1/health/documents/'.$data[0]['id'])->assertNotFound();
        $this->deleteJson($address.'/'.$data[0]['id'])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withToken($token($user->email))->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $this->deleteJson($address.'/'.$data[0]['id'])->assertOk()->assertJsonCount(0, 'data.documents');
        $this->assertSame(1, TrashEntry::count());
    }

    public function test_files_are_added_and_removed_later(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->profileFor($user->id);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $disk = Storage::disk(HealthDocument::DISK);
        $page = Volt::test('health.index', ['tab' => 'documents'])->set('documentFiles', [$this->pdf('eins.pdf')])->set('document.title', 'MRT')->call('addDocuments');
        $document = HealthDocument::sole();
        $names = fn (): array => array_values(array_map(fn (HealthDocument|HealthDocumentFile $file): string => $file->original_name, $document->refresh()->allFiles()));

        // The only file cannot be removed; new ones join it, also one after another.
        $page->call('editDocument', $document->id)->call('removeStoredFile', 0)->assertStatus(422);
        Volt::test('health.index', ['tab' => 'documents'])->call('editDocument', $document->id)
            ->set('documentFiles', [$this->pdf('zwei.pdf')])->set('documentFiles', [UploadedFile::fake()->image('drei.jpg')])->call('updateDocument')->assertHasNoErrors()->assertSee('zwei.pdf');
        $this->assertSame(['eins.pdf', 'zwei.pdf', 'drei.jpg'], $names());
        $second = $document->files->first();
        $this->assertStringNotContainsString('Meniskusriss', $this->raw($second->path));
        $this->assertStringNotContainsString('zwei', (string) DB::table('health_document_files')->value('original_name'));
        $this->assertSame(self::PDF, $this->get(route('health.documents.show', [$document, $second->id]))->assertOk()->streamedContent());

        // Without the first one the next takes its place, and it comes back from the trash.
        $first = $document->path;
        Volt::test('health.index', ['tab' => 'documents'])->call('editDocument', $document->id)->call('removeStoredFile', 0);
        $this->assertSame(['zwei.pdf', 'drei.jpg'], $names());
        $disk->assertMissing($first);
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        $this->assertEqualsCanonicalizing(['eins.pdf', 'zwei.pdf', 'drei.jpg'], $names());
        $disk->assertExists($first);

        // The whole document goes and comes back with all of them.
        $paths = array_map(fn (HealthDocument|HealthDocumentFile $file): string => $file->path, $document->allFiles());
        $document->delete();
        array_map($disk->assertMissing(...), $paths);
        $this->assertTrue(Trash::restore(TrashEntry::sole()));
        array_map($disk->assertExists(...), $paths);
        $this->assertCount(3, HealthDocument::sole()->allFiles());

        [$other] = $this->memberWithHousehold();
        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])->get(route('health.documents.show', [$document->id, HealthDocumentFile::min('id')]))->assertNotFound();
    }

    public function test_the_app_adds_and_removes_files(): void
    {
        [$user] = $this->memberWithHousehold();
        $profile = $this->profileFor($user->id);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $address = '/api/v1/health/profiles/'.$profile->id.'/documents';
        $json = ['Accept' => 'application/json'];

        // An app that does not know about several files gets documents of their own.
        $this->post($address, ['kind' => 'lab', 'title' => 'Alt', 'files' => [$this->pdf(), $this->pdf()]], $json)->assertCreated()->assertJsonCount(2, 'data.documents');
        $id = $this->post($address, ['kind' => 'lab', 'title' => 'Neu', 'together' => '1', 'document_on' => '2026-06-01', 'files' => [$this->pdf('a.pdf'), $this->pdf('b.pdf')]], $json)->assertCreated()->assertJsonCount(3, 'data.documents')->json('data.documents.0.id');
        $files = $this->post("{$address}/{$id}/files", ['files' => [$this->pdf('c.pdf')]], $json)->assertCreated()->json('data.documents.0.files');
        $this->assertSame(['a.pdf', 'b.pdf', 'c.pdf'], array_column($files, 'name'));
        $this->assertSame(self::PDF, $this->get("/api/v1/health/documents/{$id}/{$files[2]['id']}")->assertOk()->streamedContent());
        $this->deleteJson("{$address}/{$id}/files/{$files[1]['id']}")->assertOk()->assertJsonCount(2, 'data.documents.0.files');
        $this->deleteJson("{$address}/{$id}/files/999")->assertNotFound();
    }
}
