<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\BookkeepingEntry;
use App\Models\ExternalLink;
use App\Models\Financing;
use App\Models\Item;
use App\Models\PaperlessInstance;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ExternalLinks;
use App\Support\Finance\InsuranceCheck;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessDocuments;
use App\Support\Paperless\PaperlessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class PaperlessDocumentsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private int $householdId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('secure');
        [$this->user, $household] = $this->memberWithHousehold();
        $this->householdId = $household->id;
        PaperlessInstance::create(['user_id' => $this->user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function fakePaperless(array $task = ['status' => 'SUCCESS', 'related_document' => '77']): void
    {
        Http::fake([
            'paperless.test/api/documents/post_document/' => Http::response('"task-1"'),
            'paperless.test/api/tasks/*' => Http::response([$task]),
        ]);
    }

    public function test_an_upload_ends_up_in_paperless_and_only_the_link_stays(): void
    {
        $this->fakePaperless();
        $loan = Financing::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->householdId]);

        Volt::actingAs($this->user)->test('documents-panel', ['type' => 'financing', 'id' => $loan->id])
            ->call('open', 'upload')->set('upload', UploadedFile::fake()->create('vertrag.pdf', 20, 'application/pdf'))->call('uploadDocument')->assertHasNoErrors()->assertSee('vertrag');

        $link = ExternalLink::sole();
        $this->assertSame(['financing', $loan->id, ExternalLink::PAPERLESS, 77, null], [$link->linkable_type, $link->linkable_id, $link->kind, $link->paperless_document_id, $link->path]);
        $this->assertSame([], Storage::disk('secure')->allFiles('external'));

        $loan->delete();
        $this->assertModelMissing($link);
    }

    public function test_without_a_connection_the_file_waits_and_is_sent_later(): void
    {
        Http::fake(['paperless.test/*' => Http::sequence()->push('', 503)->push('"task-1"')->push([['status' => 'SUCCESS', 'related_document' => '77']])]);
        $vehicle = Vehicle::factory()->create(['household_id' => $this->householdId, 'created_by' => $this->user->id]);

        Volt::actingAs($this->user)->test('documents-panel', ['type' => 'vehicle', 'id' => $vehicle->id])
            ->call('open', 'upload')->set('upload', UploadedFile::fake()->create('brief.pdf', 20, 'application/pdf'))->call('uploadDocument')->assertHasNoErrors()->assertSee('wartet auf Paperless');
        $path = ExternalLink::sole()->path;
        Storage::disk('secure')->assertExists($path);

        $this->artisan('paperless:flush-uploads')->assertSuccessful();

        $this->assertSame(77, ExternalLink::sole()->paperless_document_id);
        Storage::disk('secure')->assertMissing($path);
    }

    public function test_a_file_paperless_refuses_stays_in_the_app(): void
    {
        $this->fakePaperless(['status' => 'FAILURE']);
        $item = InsuranceCheck::create($this->user, $this->householdId, 'liability', 'HUK', 5.0);

        Volt::actingAs($this->user)->test('documents-panel', ['type' => 'item', 'id' => $item->id])
            ->call('open', 'upload')->set('upload', UploadedFile::fake()->create('police.pdf', 20, 'application/pdf'))->call('uploadDocument');

        $link = ExternalLink::sole();
        $this->assertSame([ExternalLink::FILE, null], [$link->kind, $link->paperless_instance_id]);
        Storage::disk('secure')->assertExists($link->path);
    }

    public function test_documents_of_the_app_move_over_but_pictures_and_files_used_in_a_text_stay(): void
    {
        $this->fakePaperless();
        $item = InsuranceCheck::create($this->user, $this->householdId, 'liability', 'HUK', 5.0);
        $attach = fn (string $name, string $mime) => Attachment::storeUpload(UploadedFile::fake()->create($name, 5, $mime), $this->householdId, $item->id, $this->user->id);
        $document = $attach('police.pdf', 'application/pdf');
        $picture = $attach('foto.jpg', 'image/jpeg');
        $inText = $attach('plan.pdf', 'application/pdf');
        $item->update(['content' => ['body' => 'Siehe [Plan]('.$inText->url().')'] + $item->content]);
        Storage::disk('secure')->put('business-receipts/1/a.pdf', '%PDF-beleg');
        $entry = BookkeepingEntry::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->householdId, 'kind' => 'expense', 'receipt_path' => 'business-receipts/1/a.pdf', 'receipt_name' => 'a.pdf', 'receipt_mime' => 'application/pdf']);

        foreach ([$document, $inText] as $attachment) {
            Storage::disk('secure')->put($attachment->path, '%PDF-inhalt');
        }

        $this->assertSame(2, app(PaperlessDocuments::class)->localCount($this->user));
        $this->assertSame(2, app(PaperlessDocuments::class)->moveAll($this->user));
        $this->artisan('paperless:flush-uploads')->assertSuccessful();

        $this->assertModelMissing($document);
        $this->assertModelExists($picture);
        $this->assertModelExists($inText);
        $this->assertSame([77, 77], ExternalLink::orderBy('id')->pluck('paperless_document_id')->all());
        $this->assertNull($entry->fresh()->receipt_path);
        $this->assertTrue($entry->fresh()->hasReceipt());
        $this->assertSame(0, BookkeepingEntry::query()->withoutReceipt()->count());
        $this->assertSame(0, app(PaperlessDocuments::class)->localCount($this->user));
    }

    public function test_documents_can_only_be_linked_to_own_records(): void
    {
        $stranger = $this->addMemberTo(Item::factory()->create(['household_id' => $this->householdId])->household);
        $loan = Financing::factory()->create(['user_id' => $stranger->id, 'household_id' => $this->householdId]);

        $this->assertNull(ExternalLinks::resolve($this->user, $this->householdId, 'financing', $loan->id));
        $this->assertNotNull(ExternalLinks::resolve($stranger, $this->householdId, 'financing', $loan->id));
    }

    public function test_after_waiting_in_vain_paperless_is_left_alone_for_a_minute(): void
    {
        $asked = 0;
        $seconds = 10;
        Http::fake(function () use (&$asked, &$seconds) {
            $asked++;
            $this->travel($seconds)->seconds();

            throw new ConnectionException('timed out');
        });
        $client = new PaperlessClient('https://paperless.test', 'token');
        $search = function () use ($client): ?bool {
            try {
                $client->search('Rechnung');
            } catch (PaperlessException $exception) {
                return $exception->paused;
            }

            return null;
        };

        $this->assertFalse($search());
        $this->assertTrue($search());
        $this->assertSame(1, $asked);

        $this->travel(61)->seconds();
        $this->assertFalse($search());
        $this->assertSame(2, $asked);

        // Testing the connection asks at once, and a quick failure holds nobody up.
        $seconds = 0;
        $this->assertThrows(fn () => $client->count(), PaperlessException::class);
        $this->assertFalse($search());
        $this->assertSame(4, $asked);
    }
}
