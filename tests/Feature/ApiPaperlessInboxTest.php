<?php

namespace Tests\Feature;

use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\PaperlessInstance;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\FinanceReceiptAi;
use App\Support\Paperless\PaperlessClassifierAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The paperless inbox in the app: file documents as expense, invoice or task, or dismiss them.
 */
class ApiPaperlessInboxTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private PaperlessInstance $instance;

    private RealEstate $house;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'paperless.test/api/documents/?*' => Http::response(['count' => 2, 'results' => [
                ['id' => 41, 'title' => 'Rechnung Dachdecker Lindenhaus', 'created' => '2026-09-20T00:00:00Z', 'tags' => [1, 3], 'content' => 'Dachdecker Kurz'],
                ['id' => 42, 'title' => 'Kassenbon Baumarkt', 'created' => '2026-09-22T00:00:00Z', 'tags' => [2, 3], 'content' => ''],
            ]]),
            'paperless.test/api/documents/42/preview/' => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf']),
            'paperless.test/api/documents/41/' => Http::response(['id' => 41, 'title' => 'Rechnung Dachdecker Lindenhaus', 'created' => '2026-09-20', 'tags' => [1, 3], 'notes' => []]),
            'paperless.test/api/documents/42/' => Http::response(['id' => 42, 'title' => 'Kassenbon Baumarkt', 'created' => '2026-09-22', 'tags' => [2, 3], 'notes' => []]),
            'paperless.test/api/tags/?*' => Http::response(['results' => [
                ['id' => 1, 'name' => 'Haus', 'is_inbox_tag' => false], ['id' => 2, 'name' => 'Beleg', 'is_inbox_tag' => false], ['id' => 3, 'name' => 'Posteingang', 'is_inbox_tag' => true],
            ]]),
        ]);
        [$this->user, $household] = $this->memberWithHousehold();
        $this->instance = PaperlessInstance::create(['user_id' => $this->user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token', 'shared' => false]);
        $this->house = RealEstate::factory()->for($household)->create(['created_by' => $this->user->id, 'name' => 'Lindenhaus']);
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_documents_are_suggested_filed_and_dismissed(): void
    {
        $headers = $this->headersFor($this->user);
        $query = '?instance='.$this->instance->id;

        $this->getJson('/api/v1/documents/inbox', $headers)->assertOk()
            ->assertJsonPath('data.instance', $this->instance->id)
            ->assertJsonPath('data.documents.0.suggestion', ['target' => 'real_estate', 'real_estate_id' => $this->house->id, 'ai' => false])
            ->assertJsonPath('data.documents.1.suggestion.target', 'finance')
            ->assertJsonPath('data.targets.3.key', 'task');

        $this->postJson('/api/v1/documents/inbox/41'.$query, ['target' => 'real_estate', 'description' => 'Dach'], $headers)->assertUnprocessable()->assertJsonValidationErrors(['date', 'counterparty', 'amount', 'real_estate_id']);
        $this->postJson('/api/v1/documents/inbox/41'.$query, ['target' => 'real_estate', 'description' => 'Dach', 'date' => '2026-09-20', 'counterparty' => 'Dachdecker Kurz', 'amount' => 1234.5, 'real_estate_id' => $this->house->id, 'remove_from_inbox' => true], $headers)
            ->assertCreated()->assertJsonPath('data.type', 'real_estate_invoice')->assertJsonPath('data.removed', true);
        $this->assertSame([1234.5, 'Dachdecker Kurz'], [(float) RealEstateInvoice::sole()->amount, RealEstateInvoice::sole()->vendor]);
        $this->assertSame([41, 'Rechnung Dachdecker Lindenhaus'], [ExternalLink::sole()->paperless_document_id, ExternalLink::sole()->title]);
        $this->getJson('/api/v1/documents/inbox', $headers)->assertJsonPath('data.documents.0.linked', true);

        $this->postJson('/api/v1/documents/inbox/42'.$query, ['target' => 'finance', 'description' => 'Schrauben', 'date' => '2026-09-22', 'counterparty' => 'Baumarkt', 'amount' => 37.9, 'category' => 'groceries', 'account' => 'cash'], $headers)->assertCreated();
        $this->assertSame(-37.9, (float) Transaction::sole()->amount);
        $this->postJson('/api/v1/documents/inbox/42'.$query, ['target' => 'task', 'description' => 'Bon prüfen'], $headers)->assertCreated();
        $this->assertSame(Item::VISIBILITY_PRIVATE, Item::where('type', Item::TYPE_TODO)->sole()->visibility);

        $this->postJson('/api/v1/documents/inbox/42/dismiss'.$query, [], $headers)->assertOk();
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && str_ends_with($request->url(), '/documents/42/') && $request['tags'] === [2]);
    }

    public function test_the_ai_sorts_and_reads(): void
    {
        config(['services.anthropic.key' => 'test']);
        $this->partialMock(PaperlessClassifierAi::class, fn (MockInterface $ai) => $ai->shouldAllowMockingProtectedMethods()->shouldReceive('ask')->once()->andReturn(['documents' => [['id' => 42, 'target' => 'task', 'real_estate_id' => 0]]]));
        $this->mock(FinanceReceiptAi::class, fn (MockInterface $ai) => $ai->shouldReceive('read')->once()->andReturn(['booked_on' => '2026-09-22', 'counterparty' => 'Baumarkt', 'purpose' => 'Farbe', 'amount' => 37.9, 'category' => 'groceries']));
        $headers = $this->headersFor($this->user);
        $query = '?instance='.$this->instance->id;

        $this->postJson('/api/v1/documents/inbox/classify'.$query, [], $headers)->assertOk()->assertJsonPath('data.sorted', 1);
        $this->getJson('/api/v1/documents/inbox', $headers)->assertJsonPath('data.documents.1.suggestion', ['target' => 'task', 'real_estate_id' => null, 'ai' => true]);
        $this->postJson('/api/v1/documents/inbox/42/read'.$query, ['target' => 'finance'], $headers)->assertOk()->assertJsonPath('data.amount', 37.9)->assertJsonPath('data.description', 'Farbe');
    }

    public function test_a_private_connection_stays_private(): void
    {
        $partner = $this->addMemberTo($this->house->household);
        $headers = $this->headersFor($partner);

        $this->getJson('/api/v1/documents/inbox', $headers)->assertOk()->assertJsonPath('data.instance', null)->assertJsonPath('data.documents', []);
        $this->getJson('/api/v1/documents/inbox?instance='.$this->instance->id, $headers)->assertNotFound();
        $this->postJson('/api/v1/documents/inbox/42/dismiss?instance='.$this->instance->id, [], $headers)->assertNotFound();
    }
}
