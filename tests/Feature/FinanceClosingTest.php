<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankLink;
use App\Models\FinanceRule;
use App\Models\Household;
use App\Models\TaxReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Banking\BankLinkSync;
use App\Support\Banking\BankStatus;
use App\Support\Finance\MonthClosing;
use App\Support\Finance\UntilSalary;
use App\Support\Tax\WageCertificateAi;
use App\Support\Today\Decisions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinanceClosingTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->account = BankAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'name' => 'Giro', 'balance' => 1000, 'balance_on' => '2026-12-08']);
        $this->actingAs($this->user);
    }

    private function book(string $date, float $amount, string $who, string $category = 'other', ?BankAccount $account = null): Transaction
    {
        return Transaction::factory()->create(['bank_account_id' => ($account ?? $this->account)->id, 'booked_on' => $date, 'amount' => $amount, 'counterparty' => $who, 'purpose' => 'Zahlung', 'category' => $category]);
    }

    public function test_an_answer_counts_for_the_payee_and_can_be_taken_back(): void
    {
        $first = $this->book('2026-11-03', -20, 'Blumen Meyer');
        $second = $this->book('2026-11-20', -30, 'Blumen Meyer');
        $old = $this->book('2026-08-01', -25, 'Blumen Meyer');
        $refund = $this->book('2026-11-21', 10, 'Blumen Meyer', 'other_income');

        $page = Volt::test('finance.closing')->assertSee('Blumen Meyer')->assertViewHas('open', 3)
            ->call('assign', $first->id, 'shopping')->assertViewHas('open', 1);
        $this->assertSame(['shopping', 'shopping', 'shopping', 'other_income'], [$first->refresh()->category, $second->refresh()->category, $old->refresh()->category, $refund->refresh()->category]);
        $this->assertSame('shopping', FinanceRule::where('pattern', 'blumen meyer')->sole()->category);

        $page->call('takeBack')->assertViewHas('open', 3);
        $this->assertSame('other', $second->refresh()->category);
        $this->assertFalse((bool) $second->category_locked);
        $this->assertSame(0, FinanceRule::count());

        $page->set('remember', false)->call('assign', $first->id, 'leisure')->assertViewHas('open', 2)->call('skip', $second->id)->assertViewHas('open', 1);
        $this->assertSame('other', $second->refresh()->category);
        $page->call('assign', $refund->id, 'nonsense')->assertStatus(422);
    }

    public function test_suggestions_start_with_what_the_payee_had_before(): void
    {
        foreach (range(1, 4) as $day) {
            $this->book('2026-10-0'.$day, -50, 'Markt '.$day, 'groceries');
        }
        $this->book('2026-09-01', -9, 'Kino Palast', 'leisure');
        $booking = $this->book('2026-11-05', -12, 'Kino Palast');

        $this->assertSame(['leisure', 'groceries'], array_slice((new MonthClosing($this->user, $this->household->id))->suggestions($booking), 0, 2));
    }

    public function test_transfers_are_asked_after_the_sorting_then_the_result_follows(): void
    {
        $savings = BankAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'name' => 'Tagesgeld']);
        $out = $this->book('2026-11-10', -300, 'Ich selbst', 'savings');
        $in = $this->book('2026-11-11', 300, 'Ich selbst', 'refunds', $savings);
        $this->book('2026-11-01', 2000, 'Firma', 'salary');
        $this->book('2026-11-02', -800, 'Vermieter', 'housing');
        $this->book('2026-10-02', -700, 'Vermieter', 'housing');

        $page = Volt::test('finance.closing')->assertViewHas('done', false)->assertSee('Tagesgeld')->call('confirmTransfer', $out->id, $in->id)->assertViewHas('done', true)
            ->assertViewHas('summary', fn (array $summary): bool => [$summary['income'], $summary['expenses'], $summary['saved'], $summary['usual']] === [2000.0, 800.0, 1200.0, 700.0] && $summary['changes'][0]['key'] === 'housing');
        $this->assertContains('closing', array_column(Decisions::for($this->user, $this->household->id)['entries'], 'key'));
        $page->call('close')->assertViewHas('closed', true);
        $this->assertNotContains('closing', array_column(Decisions::for($this->user->refresh(), $this->household->id)['entries'], 'key'));
    }

    public function test_bookings_of_others_stay_out_of_reach(): void
    {
        [$stranger, $other] = $this->memberWithHousehold();
        $account = BankAccount::factory()->create(['user_id' => $stranger->id, 'household_id' => $other->id]);
        $booking = $this->book('2026-11-05', -12, 'Geheim', 'other', $account);

        Volt::test('finance.closing')->assertDontSee('Geheim')->call('assign', $booking->id, 'shopping')->assertNotFound();
        (new MonthClosing($this->user, $this->household->id))->undo(['bookings' => [['id' => $booking->id, 'category' => 'cash', 'locked' => true]], 'rule' => null]);
        $this->assertSame('other', $booking->refresh()->category);
    }

    public function test_free_until_salary_leaves_out_later_debits_and_savings_accounts(): void
    {
        BankAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'name' => 'Sparbuch', 'balance' => 9000, 'balance_on' => '2026-12-08']);

        foreach (['09', '10', '11'] as $month) {
            $this->book("2026-$month-25", 2500, 'Firma', 'salary');
            $this->book("2026-$month-10", 250, 'Familienkasse', 'salary');
            $this->book("2026-$month-15", -400, 'Stadtwerke', 'energy');
            $this->book("2026-$month-28", -900, 'Vermieter', 'housing');
        }

        $until = UntilSalary::for($this->user, $this->household->id);
        $this->assertSame(['2026-12-25', 17, 1000.0, 250.0, 400.0, 850.0, 50.0], [$until['date'], $until['days'], $until['balance'], $until['income'], $until['fixed'], $until['free'], $until['per_day']]);
        $this->assertSame(['Giro'], $until['accounts']);
        Volt::test('finance.index', ['tab' => 'forecast'])->set('tab', 'forecast')->assertSee('Stadtwerke')->assertSee('850 €');
    }

    public function test_the_bank_status_warns_a_week_ahead_and_only_once(): void
    {
        $link = BankLink::create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'provider' => 'gocardless', 'institution_id' => 'X', 'institution_name' => 'Hausbank', 'reference' => 'r', 'status' => BankLink::STATUS_LINKED, 'consent_expires_at' => '2026-12-14 09:00:00', 'auto_sync' => true, 'last_synced_at' => now()]);
        BankConnection::create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'bank' => 'custom', 'bank_name' => 'Tanbank', 'login_name' => 'x', 'fints_url' => 'https://bank.example/fints', 'blz' => '10000000', 'sync_status' => 'tan_required']);

        $this->assertSame([['Tanbank', 'action'], ['Hausbank', 'soon']], array_map(fn (array $row): array => [$row['name'], $row['state']], BankStatus::for($this->user)));
        $this->assertSame(6, BankStatus::for($this->user)[1]['days_left']);

        $this->mock(BankLinkSync::class, fn (MockInterface $sync) => $sync->shouldReceive('sync')->twice());
        $this->artisan('banking:sync-links');
        $this->artisan('banking:sync-links');
        $this->assertSame(1, $this->user->notifications()->count());

        $link->update(['consent_expires_at' => '2027-03-01']);
        $this->assertSame('ok', BankStatus::for($this->user)[1]['state']);
        Volt::test('finance.index')->set('tab', 'accounts')->assertSee('Tanbank')->assertSee('Hausbank');
    }

    public function test_the_wage_certificate_is_shown_before_it_is_saved(): void
    {
        config(['services.anthropic.key' => 'test']);
        $this->mock(WageCertificateAi::class, fn (MockInterface $ai) => $ai->shouldReceive('read')->once()->andReturn(['year' => 2025, 'values' => ['n.gross' => 52345.67, 'n.wage_tax' => 8123.4]]));

        $page = Volt::test('tax-return.index')->set('certificate', UploadedFile::fake()->image('lohn.jpg'))->call('readCertificate')->assertSee('52.345,67');
        $this->assertArrayNotHasKey('n.gross', TaxReturn::first()->entries ?? []);
        $page->call('takeCertificate')->assertSet('certificateValues', []);
        $this->assertSame(52345.67, (float) TaxReturn::first()->entries['n.gross']);
    }

    public function test_the_app_can_close_a_month(): void
    {
        $booking = $this->book('2026-11-03', -20, 'Blumen Meyer');
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];

        $this->getJson('/api/v1/finance/closing', $headers)->assertOk()->assertJsonPath('data.month', '2026-11')->assertJsonPath('data.unclear.0.id', $booking->id);
        $undo = $this->postJson('/api/v1/finance/closing/assign', ['id' => $booking->id, 'category' => 'shopping'], $headers)->assertOk()->json('data.undo');
        $this->postJson('/api/v1/finance/closing/undo', ['undo' => $undo], $headers)->assertOk();
        $this->assertSame('other', $booking->refresh()->category);
        $this->postJson('/api/v1/finance/closing/close', ['month' => '2026-11'], $headers)->assertOk();
        $this->getJson('/api/v1/finance/until-salary', $headers)->assertOk()->assertJsonPath('data', null);
        $this->getJson('/api/v1/finance/banks', $headers)->assertOk();
    }
}
