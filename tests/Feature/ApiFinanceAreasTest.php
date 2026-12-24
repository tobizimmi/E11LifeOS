<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ExternalLink;
use App\Models\FinanceDashboard;
use App\Models\FinancialReport;
use App\Models\FinancialReportRun;
use App\Models\Financing;
use App\Models\NetWorthItem;
use App\Models\PaperlessInstance;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Finance\Insurances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The newer finance areas for the mobile app: dashboards, loans, insurances, reports, assets and
 * goals, payments without a contract, tax suggestions and documents at entries.
 */
class ApiFinanceAreasTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        Storage::fake('secure');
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

    private function book(User $user, int $householdId, string $date, float $amount, string $payee, string $category = 'other'): Transaction
    {
        $account = BankAccount::firstOrCreate(['user_id' => $user->id, 'household_id' => $householdId, 'name' => 'Giro']);

        return Transaction::create([
            'household_id' => $householdId, 'user_id' => $user->id, 'bank_account_id' => $account->id, 'booked_on' => $date, 'amount' => $amount,
            'counterparty' => $payee, 'purpose' => '', 'category' => $category, 'import_hash' => sha1($date.$amount.$payee.$user->id),
        ]);
    }

    public function test_dashboards_show_all_cards_and_are_built_by_the_member(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $item = NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Gold', 'kind' => NetWorthItem::ASSET, 'value' => 5000]);
        Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Auto']);
        $this->book($user, $household->id, '2026-07-03', -30, 'Apotheke', 'health');

        $first = $this->getJson('/api/v1/finance-overview', $headers)->assertOk();
        $id = $first->json('data.dashboard.id');
        $keys = collect($first->json('data.catalogue'))->pluck('key');
        $this->assertContains('net_worth', $keys);

        // Every card can be shown at once and comes as plain values.
        $all = $this->putJson('/api/v1/finance-overview/dashboards/'.$id, ['name' => 'Alles', 'range' => '3m', 'cards' => $keys->map(fn (string $key): array => ['key' => $key, 'size' => 'half'])->push(['key' => 'nope'])->all()], $headers)
            ->assertOk()->assertJsonPath('data.dashboard.name', 'Alles')->assertJsonPath('data.dashboard.range', '3m')->assertJsonCount($keys->count(), 'data.dashboard.cards');
        $this->assertSame($keys->sort()->values()->all(), collect($all->json('data.data'))->keys()->sort()->values()->all());
        $this->assertSame('Auto', $all->json('data.data.loans.financing.contracts.0.name'));

        // Only the gold counts.
        $scope = $this->getJson('/api/v1/finance-overview/dashboards/'.$id.'/scope', $headers)->assertOk();
        $this->assertContains((string) $item->id, $scope->json('data.ticked.item_ids'));
        $this->putJson('/api/v1/finance-overview/dashboards/'.$id, ['scope' => ['groups' => ['other_assets']] + $scope->json('data.ticked')], $headers)->assertOk()->assertJsonPath('data.data.net_worth.net', 5000);

        $copy = $this->postJson('/api/v1/finance-overview/dashboards', ['copy' => $id], $headers)->assertCreated()->json('data.dashboard.id');
        $this->putJson('/api/v1/finance-overview/dashboards/'.$copy, ['move' => -1], $headers)->assertOk();
        $this->deleteJson('/api/v1/finance-overview/dashboards/'.$copy, [], $headers)->assertOk();
        $this->assertNull(FinanceDashboard::find($copy));

        $other = $this->headersFor($this->addMemberTo($household));
        $this->putJson('/api/v1/finance-overview/dashboards/'.$id, ['name' => 'Fremd'], $other)->assertNotFound();
        $this->getJson('/api/v1/finance-overview/dashboards/'.$id.'/scope', $other)->assertNotFound();
    }

    public function test_loans_are_managed_with_extra_repayments_and_found_payments(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $loan = ['kind' => 'car', 'name' => 'Autokredit', 'amount' => 12000, 'interest_rate' => 6, 'monthly_rate' => 1000, 'starts_on' => '2026-06-01', 'remind_days' => 60];

        $this->postJson('/api/v1/financing', ['amount' => null] + $loan, $headers)->assertStatus(422);
        $id = $this->postJson('/api/v1/financing', $loan, $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/financing', $headers)->assertOk()->assertJsonPath('data.loans.0.left', 10115.3)->assertJsonPath('data.loans.0.ends_on', '2027-06-01')->assertJsonPath('data.debt', 10115.3);
        $this->getJson('/api/v1/financing/'.$id.'/what-if?monthly=500', $headers)->assertOk()->assertJsonPath('data.months', 4);
        $this->postJson('/api/v1/financing/'.$id.'/extra', ['date' => '2026-07-10', 'amount' => 500], $headers)->assertOk()->assertJsonCount(1, 'data.loans.0.extra_payments');
        $this->deleteJson('/api/v1/financing/'.$id.'/extra/0', [], $headers)->assertOk()->assertJsonCount(0, 'data.loans.0.extra_payments');

        foreach (['2026-04-02', '2026-05-02', '2026-06-02', '2026-07-02'] as $date) {
            $this->book($user, $household->id, $date, -1000, 'Santander Kredit');
        }

        $key = $this->getJson('/api/v1/financing', $headers)->assertJsonPath('data.candidates.0.match.id', $id)->json('data.candidates.0.key');
        $this->postJson('/api/v1/financing/payment', ['key' => $key, 'financing' => $id], $headers)->assertOk()->assertJsonCount(0, 'data.candidates');
        $this->postJson('/api/v1/financing/'.$id.'/close', [], $headers)->assertOk()->assertJsonCount(1, 'data.closed')->assertJsonCount(0, 'data.loans');
        $this->getJson('/api/v1/financing/options', $headers)->assertOk()->assertJsonPath('data.payees.0.key', $key);

        $this->putJson('/api/v1/financing/'.$id, $loan, $this->headersFor($this->addMemberTo($household)))->assertNotFound();
        $this->deleteJson('/api/v1/financing/'.$id, [], $this->headersFor($user))->assertOk()->assertJsonCount(0, 'data.closed');
    }

    public function test_leasing_keeps_kilometres_but_no_loan_fields(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $this->postJson('/api/v1/financing', ['kind' => 'leasing', 'name' => 'Kombi', 'monthly_rate' => 299, 'starts_on' => '2026-01-01', 'term_months' => 48, 'interest_rate' => 5, 'km_per_year' => 15000, 'remind_days' => 60], $headers)->assertCreated();
        $this->getJson('/api/v1/financing', $headers)->assertJsonPath('data.leasing.0.interest_rate', null)->assertJsonPath('data.leasing.0.mileage.allowed_total', 60000);
    }

    public function test_insurances_are_entered_changed_and_cancelled(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $policy = ['type' => 'liability', 'provider' => 'HUK', 'policy_number' => 'P-1', 'premium' => 60, 'interval' => 12, 'renewal_on' => '2026-12-01', 'notice_months' => 3];

        $id = $this->postJson('/api/v1/insurances', $policy, $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/insurances', $headers)->assertOk()->assertJsonPath('data.rows.0.cancel_by', '2026-09-01')->assertJsonPath('data.rows.0.premium', 60)->assertJsonPath('data.monthly', 5);
        $this->putJson('/api/v1/insurances/'.$id, ['premium' => 72, 'title' => 'Haftpflicht'] + $policy, $headers)->assertOk();
        $this->assertSame(['Haftpflicht', 72.0], [Insurances::for($user)['rows'][0]['title'], Insurances::for($user)['rows'][0]['premium']]);
        $this->postJson('/api/v1/insurances/'.$id.'/cancel', ['date' => '2026-12-01'], $headers)->assertOk()->assertJsonPath('data.rows.0.cancelled_to', '2026-12-01');
        $this->postJson('/api/v1/insurances/'.$id.'/cancel', ['date' => null], $headers)->assertOk()->assertJsonPath('data.rows.0.cancelled_to', null);
        $this->putJson('/api/v1/insurances/999999', $policy, $headers)->assertNotFound();
        $this->getJson('/api/v1/insurances/payees', $headers)->assertOk();
    }

    public function test_reports_are_saved_previewed_created_and_private(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $index = $this->getJson('/api/v1/finance-reports', $headers)->assertOk();
        $form = [
            'name' => 'Monat', 'period' => 'last_month', 'sections' => ['net_worth', 'deadlines'], 'scope' => $index->json('data.everything'), 'compare' => true,
            'frequency' => 'monthly', 'first_run_on' => '2026-08-01', 'run_time' => '07:00', 'notify' => true, 'to_paperless' => false,
        ];

        $this->postJson('/api/v1/finance-reports', ['sections' => []] + $form, $headers)->assertStatus(422);
        $this->post('/api/v1/finance-reports/preview', $form, $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(0, FinancialReport::count());

        $id = $this->postJson('/api/v1/finance-reports', $form, $headers)->assertCreated()->assertJsonPath('data.frequency', 'monthly')->json('data.id');
        $this->assertNotNull(FinancialReport::findOrFail($id)->next_run_at);
        $this->postJson('/api/v1/finance-reports/'.$id.'/pause', [], $headers)->assertOk()->assertJsonPath('data.next_run_at', null);
        $run = $this->postJson('/api/v1/finance-reports/'.$id.'/run', [], $headers)->assertCreated()->assertJsonPath('data.available', true)->json('data.id');
        $this->get('/api/v1/finance-reports/runs/'.$run.'/file', $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $other = $this->headersFor($this->addMemberTo($household));
        $this->get('/api/v1/finance-reports/runs/'.$run.'/file', $other)->assertNotFound();
        $this->postJson('/api/v1/finance-reports/'.$id.'/run', [], $other)->assertNotFound();

        $headers = $this->headersFor($user);
        $this->deleteJson('/api/v1/finance-reports/runs/'.$run, [], $headers)->assertOk();
        $this->assertNull(FinancialReportRun::find($run));
        $this->deleteJson('/api/v1/finance-reports/'.$id, [], $headers)->assertOk();
    }

    public function test_assets_debts_and_goals_are_kept_up_to_date(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $id = $this->postJson('/api/v1/net-worth/items', ['name' => 'Uhr', 'kind' => 'asset', 'value' => 900], $headers)->assertCreated()->json('data.id');
        $this->putJson('/api/v1/net-worth/items/'.$id, ['name' => 'Uhr', 'kind' => 'asset', 'value' => 1000], $headers)->assertOk();
        $goal = $this->postJson('/api/v1/net-worth/goals', ['name' => 'Urlaub', 'target_amount' => 2000, 'saved_amount' => 500], $headers)->assertCreated()->json('data.id');
        $data = $this->getJson('/api/v1/net-worth', $headers)->assertOk()->assertJsonPath('data.net', 1000)->assertJsonPath('data.goals.0.progress', 25);
        $this->assertSame($id, collect($data->json('data.groups'))->firstWhere('key', 'other_assets')['rows'][0]['id']);

        $other = $this->headersFor($this->addMemberTo($household));
        $this->deleteJson('/api/v1/net-worth/items/'.$id, [], $other)->assertNotFound();
        $this->deleteJson('/api/v1/net-worth/goals/'.$goal, [], $other)->assertNotFound();
    }

    public function test_payments_without_a_contract_are_adopted_linked_or_hidden(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        foreach (['2026-04-05', '2026-05-05', '2026-06-05', '2026-07-05'] as $date) {
            $this->book($user, $household->id, $date, -12.99, 'Streamix');
            $this->book($user, $household->id, $date, -40, 'Fitnesswerk');
            $this->book($user, $household->id, $date, -9, 'Zeitung');
        }

        $payments = collect($this->getJson('/api/v1/contracts', $headers)->assertOk()->json('data.payments'))->keyBy('name');
        $this->assertCount(3, $payments);
        $id = $this->postJson('/api/v1/contracts', ['title' => 'Streamix', 'payment' => $payments['Streamix']['key']], $headers)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/contracts/payment', ['key' => $payments['Zeitung']['key']], $headers)->assertOk();
        $this->postJson('/api/v1/contracts/payment', ['key' => $payments['Fitnesswerk']['key'], 'contract' => $id], $headers)->assertOk()->assertJsonCount(0, 'data.payments')->assertJsonPath('data.contracts.0.monthly', 12.99);
        $this->postJson('/api/v1/contracts/'.$id.'/cost', [], $headers)->assertOk();
        $this->getJson('/api/v1/contracts/payees', $headers)->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_bookings_are_private_and_tax_suggestions_are_declined_one_by_one(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $member = $this->addMemberTo($household);
        $mine = $this->book($user, $household->id, '2026-07-01', -120, 'Handwerker Müller Rechnung');
        $theirs = $this->book($member, $household->id, '2026-07-01', -80, 'Geheimes Geschenk');
        $mine->update(['tax_category' => null]);
        $headers = $this->headersFor($user);

        $this->getJson('/api/v1/finance/bookings?month=2026-07', $headers)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $mine->id)->assertJsonCount(1, 'data.accounts')->assertJsonPath('data.items.0.documents', 0);
        $this->getJson('/api/v1/finance/bookings?month=2026-07&documents=with', $headers)->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/finances', $headers)->assertOk()->assertJsonPath('data.expenses', 120)->assertJsonCount(1, 'data.transactions');
        $this->putJson('/api/v1/transactions/'.$theirs->id, ['category' => 'groceries'], $headers)->assertNotFound();
        $this->postJson('/api/v1/finance/bookings/'.$theirs->id.'/remember', [], $headers)->assertNotFound();

        $this->putJson('/api/v1/finance/bookings/'.$mine->id.'/tax', ['category' => null, 'ignore' => true], $headers)->assertOk();
        $this->assertTrue((bool) $mine->refresh()->tax_ignored);
        $this->assertNotContains($mine->id, collect($this->getJson('/api/v1/finance/tax?year=2026', $headers)->assertOk()->assertJsonPath('data.auto_mark', false)->json('data.suggestions'))->pluck('id'));
        $this->putJson('/api/v1/finance/tax/settings', ['rate' => 30, 'children' => 0, 'auto_mark' => true], $headers)->assertOk();
        $this->assertTrue((bool) $user->refresh()->tax_auto_mark);
    }

    public function test_documents_are_uploaded_to_entries_and_stay_private(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $loan = Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('vertrag.pdf', "%PDF-1.4\n%%EOF");

        $id = $this->post('/api/v1/document-links/upload', ['type' => 'financing', 'id' => $loan->id, 'file' => $file()], $headers + ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.kind', 'file')->json('data.id');
        $this->get('/api/v1/document-links/'.$id.'/file', $headers)->assertOk();
        $this->getJson('/api/v1/document-links/local', $headers)->assertOk()->assertJsonPath('data', ['connected' => false, 'count' => 1]);

        $other = $this->headersFor($this->addMemberTo($household));
        $this->get('/api/v1/document-links/'.$id.'/file', $other)->assertNotFound();
        $this->post('/api/v1/document-links/upload', ['type' => 'financing', 'id' => $loan->id, 'file' => $file()], $other + ['Accept' => 'application/json'])->assertNotFound();

        // With paperless the file goes there; once it is processed only the link stays.
        Http::fake(['paperless.test/api/documents/post_document/' => Http::response('"task-1"'), 'paperless.test/api/tasks/*' => Http::response([['status' => 'SUCCESS', 'related_document' => '77']])]);
        PaperlessInstance::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
        $headers = $this->headersFor($user);
        $second = $this->post('/api/v1/document-links/upload', ['type' => 'financing', 'id' => $loan->id, 'file' => $file(), 'title' => 'Vertrag'], $headers + ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.kind', 'paperless')->assertJsonPath('data.pending', true)->json('data.id');
        $this->getJson('/api/v1/document-links?type=financing&id='.$loan->id, $headers)->assertOk()->assertJsonPath('data.1.document', 77)->assertJsonPath('data.1.pending', false);
        $this->assertNull(ExternalLink::findOrFail($second)->path);
        $this->postJson('/api/v1/document-links/local/move', [], $headers)->assertOk()->assertJsonPath('data.moved', 1);
    }
}
