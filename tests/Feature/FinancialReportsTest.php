<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\FinanceDashboard;
use App\Models\FinancialReport;
use App\Models\FinancialReportRun;
use App\Models\Financing;
use App\Models\NetWorthItem;
use App\Models\NetWorthSnapshot;
use App\Models\PaperlessInstance;
use App\Models\PaperlessPendingUpload;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\Insurances;
use App\Support\Finance\Reports\ReportBuilder;
use App\Support\Finance\Reports\ReportPeriod;
use App\Support\Finance\Reports\ReportSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinancialReportsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        Storage::fake(FinancialReportRun::DISK);
        Storage::fake('local');
    }

    public function test_periods_follow_the_day_of_the_report(): void
    {
        $range = fn (string $period) => array_map(fn (Carbon $day) => $day->toDateString(), ReportPeriod::range($period));

        $this->assertSame(['2026-06-01', '2026-06-30'], $range('last_month'));
        $this->assertSame(['2026-04-01', '2026-06-30'], $range('last_quarter'));
        $this->assertSame(['2026-01-01', '2026-06-30'], $range('last_half_year'));
        $this->assertSame(['2025-01-01', '2025-12-31'], $range('last_year'));
        $this->assertSame('Juni 2026', ReportPeriod::label(...ReportPeriod::range('last_month')));
        $this->assertSame(['2026-05-01', '2026-05-31'], array_map(fn (Carbon $day) => $day->toDateString(), ReportPeriod::previous(...ReportPeriod::range('last_month'))));
    }

    public function test_the_next_run_is_counted_from_the_first_day(): void
    {
        $report = fn (string $frequency, string $first) => FinancialReport::factory()->make(['frequency' => $frequency, 'first_run_on' => $first, 'run_time' => '07:30']);
        $next = fn (FinancialReport $report) => $report->nextRunAfter(now())?->format('Y-m-d H:i');

        $this->assertSame('2026-08-01 07:30', $next($report('once', '2026-08-01')));
        $this->assertNull($next($report('once', '2026-07-15')));
        $this->assertSame('2026-07-20 07:30', $next($report('weekly', '2026-07-06')));
        $this->assertSame('2026-07-31 07:30', $next($report('monthly', '2026-01-31')));
        $this->assertSame('2026-10-02 07:30', $next($report('quarterly', '2026-01-02')));
        $this->assertSame('2027-01-02 07:30', $next($report('yearly', '2026-01-02')));
        $this->assertNull($next($report('none', '2026-08-01')));
    }

    public function test_every_section_is_built_from_real_data(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $giro = BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Giro', 'balance' => 3000, 'balance_on' => '2026-07-01']);
        $other = BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Zweitkonto', 'balance' => 0, 'balance_on' => '2026-07-01']);
        $book = fn (BankAccount $account, string $day, float $amount, string $category, string $payee) => Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'bank_account_id' => $account->id, 'booked_on' => $day, 'amount' => $amount, 'category' => $category, 'counterparty' => $payee]);
        $book($giro, '2026-06-01', 3000, 'salary', 'Arbeitgeber');
        $book($giro, '2026-06-05', -800, 'groceries', 'Rewe');
        $book($giro, '2026-05-05', -500, 'groceries', 'Rewe');
        $book($other, '2026-06-06', -50, 'leisure', 'Kino');
        NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Oldtimer', 'value' => 9000]);
        NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => '2026-06-01', 'assets' => 1000, 'liabilities' => 0, 'breakdown' => []]);
        NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => '2026-06-30', 'assets' => 1500, 'liabilities' => 0, 'breakdown' => []]);
        Financing::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Autokredit']);
        Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id]);
        Insurances::save($user, $household->id, null, ['type' => 'liability', 'title' => 'Haftpflicht', 'premium' => 60.0, 'interval' => 12, 'renewal_on' => '2026-12-01', 'notice_months' => 3, 'policy_number' => 'P-1']);
        $portfolio = Portfolio::factory()->create(['user_id' => $user->id]);
        $portfolio->positions()->create(['symbol' => 'VWCE.DE', 'name' => 'FTSE All-World', 'quantity' => 10, 'avg_buy_price' => 100, 'currency' => 'EUR', 'asset_type' => 'etf']);

        $keys = array_keys(ReportSections::all());
        $sections = collect(app(ReportBuilder::class)->build($user, $household->id, $keys, ...ReportPeriod::range('last_month'), compare: true))->keyBy('key');

        $this->assertSame($keys, $sections->keys()->all());
        $this->assertStringNotContainsString('konnte nicht erstellt werden', (string) $sections->toJson(JSON_UNESCAPED_UNICODE));
        $this->assertSame(['Ausgaben', '850 €', '+350 € zum Zeitraum davor'], $sections['summary']['blocks'][0]['items'][1]);
        $this->assertSame('+500 €', $sections['net_worth_history']['blocks'][0]['items'][2][1]);
        $this->assertSame('P-1', $sections['insurances']['blocks'][0]['rows'][0]['cells'][1]);
        $this->assertSame('FTSE All-World', $sections['positions']['blocks'][0]['rows'][0]['cells'][0]);
        $this->assertContains(['Oldtimer', '9.000 €'], array_column($sections['net_worth']['blocks'][1]['rows'], 'cells'));

        $one = app(ReportBuilder::class)->build($user, $household->id, ['summary'], ...ReportPeriod::range('last_month'), scope: new FinanceScope(accountIds: [$other->id]));
        $this->assertSame('50 €', $one[0]['blocks'][0]['items'][1][1]);
    }

    public function test_a_report_is_put_together_previewed_and_created(): void
    {
        [$user] = $this->memberWithHousehold();

        $page = Volt::actingAs($user)->test('finance-reports.index')
            ->call('start', 'month')->assertSet('form.period', 'last_month')
            ->call('toggleSection', 'budgets')->call('moveSection', 'categories', -1)
            ->set('form.name', 'Mein Bericht')->set('form.intro', 'Hallo Familie')
            ->call('preview')->assertHasNoErrors()->assertSee('Hallo Familie')->assertSee('Juni 2026')
            ->call('saveAndRun')->assertHasNoErrors()->assertSee('Mein Bericht Juni 2026');

        $report = FinancialReport::sole();
        $this->assertSame(['categories', 'summary'], array_slice($report->sections, 0, 2));
        $this->assertNotContains('budgets', $report->sections);
        $run = FinancialReportRun::sole();
        $this->assertStringStartsWith('%PDF', (string) Storage::disk(FinancialReportRun::DISK)->get($run->path));
        $this->get(route('finance-reports.download', $run))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $page->call('delete', $report->id);
        Storage::disk(FinancialReportRun::DISK)->assertMissing($run->path);
        $this->assertDatabaseEmpty('financial_report_runs');
    }

    public function test_a_report_can_leave_out_wealth_and_categories(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $account = BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Giro', 'balance' => 1000, 'balance_on' => '2026-07-01']);
        NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Oldtimer', 'value' => 9000]);

        foreach (['groceries' => -80, 'travel' => -500] as $category => $amount) {
            Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'bank_account_id' => $account->id, 'booked_on' => '2026-06-10', 'amount' => $amount, 'category' => $category]);
        }

        $cash = FinanceDashboard::factory()->create(['user_id' => $user->id, 'scope' => ['groups' => ['accounts'], 'excluded_categories' => ['travel']]]);

        Volt::actingAs($user)->test('finance-reports.index')->call('start', 'month')->call('toggleSection', 'net_worth')
            ->call('takeScope', $cash->id)
            ->call('preview')->assertHasNoErrors()->assertDontSee('Oldtimer')->assertDontSee('580 €')->assertSee('80 €')->assertSee('ohne Reisen')
            ->call('save')->assertHasNoErrors();

        $scope = FinancialReport::sole()->financeScope();
        $this->assertSame([['accounts'], ['travel']], [$scope->groups, $scope->excludedCategories]);
    }

    public function test_an_empty_selection_and_a_past_date_are_refused(): void
    {
        [$user] = $this->memberWithHousehold();

        Volt::actingAs($user)->test('finance-reports.index')->call('start')
            ->set('form.name', 'X')->set('form.frequency', 'once')->set('form.first_run_on', '2026-07-01')
            ->call('save')->assertHasErrors(['form.sections', 'form.first_run_on']);
        $this->assertDatabaseEmpty('financial_reports');
    }

    public function test_due_reports_are_created_once_filed_in_paperless_and_announced(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $instance = PaperlessInstance::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
        Http::fake([
            'paperless.test/api/tags/*' => Http::response(['results' => [['id' => 9, 'name' => 'Inbox', 'is_inbox_tag' => true]], 'next' => null]),
            'paperless.test/api/documents/post_document/' => Http::response('"task-1"'),
        ]);
        $report = FinancialReport::factory()->create([
            'user_id' => $user->id, 'household_id' => $household->id, 'frequency' => 'monthly', 'first_run_on' => '2026-07-15', 'next_run_at' => '2026-07-15 07:00',
            'to_paperless' => true, 'paperless_instance_id' => $instance->id, 'paperless_tag_ids' => [4],
        ]);
        FinancialReport::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'next_run_at' => '2026-07-16 07:00']);

        $this->artisan('finance:run-reports')->assertSuccessful();
        $this->artisan('finance:run-reports')->assertSuccessful();

        $run = FinancialReportRun::sole();
        $this->assertSame([$report->id, true, FinancialReportRun::UPLOADED, null], [$run->financial_report_id, $run->scheduled, $run->paperless_status, $run->error]);
        $this->assertSame('2026-08-15 07:00', $report->fresh()->next_run_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('Monatsbericht Juni 2026', (string) json_encode($user->notifications()->sole()->data, JSON_UNESCAPED_UNICODE));
        $this->assertNull(Auth::user());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'post_document'));
    }

    public function test_an_unreachable_paperless_queues_the_upload(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        PaperlessInstance::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Archiv', 'url' => 'https://paperless.test', 'token' => 'secret-token']);
        Http::fake(['paperless.test/*' => Http::response('', 503)]);
        FinancialReport::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'next_run_at' => '2026-07-15 07:00', 'frequency' => 'once', 'first_run_on' => '2026-07-15', 'to_paperless' => true]);

        $this->artisan('finance:run-reports')->assertSuccessful();

        $this->assertSame(FinancialReportRun::QUEUED, FinancialReportRun::sole()->paperless_status);
        $this->assertSame(1, PaperlessPendingUpload::count());
        $this->assertNull(FinancialReport::sole()->next_run_at);
    }

    public function test_reports_of_others_are_not_accessible(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $report = FinancialReport::factory()->create(['user_id' => $other->id, 'household_id' => $household->id, 'name' => 'Privat']);
        Storage::disk(FinancialReportRun::DISK)->put('x.pdf', '%PDF');
        $run = $report->runs()->create(['user_id' => $other->id, 'title' => 'Privat', 'period_from' => today(), 'period_to' => today(), 'path' => 'x.pdf']);

        $this->actingAs($user)->get(route('finance-reports.download', $run))->assertNotFound();
        Volt::test('finance-reports.index')->assertDontSee('Privat')->call('run', $report->id)->assertStatus(404);
    }
}
