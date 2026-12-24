<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\FinanceDashboard;
use App\Models\Financing;
use App\Models\NetWorthItem;
use App\Models\NetWorthSnapshot;
use App\Models\Portfolio;
use App\Models\Security;
use App\Models\Transaction;
use App\Support\Finance\DashboardCards;
use App\Support\Finance\DashboardData;
use App\Support\Finance\FinanceOverview;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\WealthHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinanceOverviewTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        Http::preventStrayRequests();
    }

    public function test_every_card_shows_with_data_and_without_asking_for_quotes(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Oldtimer', 'value' => 10000]);
        NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => '2026-06-10', 'assets' => 8000, 'liabilities' => 0, 'breakdown' => ['other_assets' => 8000]]);
        Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Golf', 'monthly_rate' => 300, 'starts_on' => '2024-10-01', 'term_months' => 24]);
        $portfolio = Portfolio::factory()->create(['user_id' => $user->id]);
        $portfolio->positions()->create(['symbol' => 'VWCE.DE', 'name' => 'FTSE All-World', 'quantity' => 10, 'avg_buy_price' => 100, 'currency' => 'EUR', 'asset_type' => 'etf']);
        Security::factory()->create(['symbol' => 'VWCE.DE', 'last_price' => 120, 'previous_close' => 118, 'currency' => 'EUR', 'price_updated_at' => now()->subDays(3)]);
        Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'booked_on' => '2026-07-10', 'amount' => -90, 'counterparty' => 'Malerbetrieb Kurz', 'category' => 'other']);
        $dashboard = FinanceDashboard::factory()->create(['user_id' => $user->id, 'widgets' => array_map(fn (string $key) => ['key' => $key, 'size' => 'half'], array_keys(DashboardCards::all()))]);

        $data = app(DashboardData::class)->for($user, $household->id, $dashboard);

        $this->assertSame(array_keys(DashboardCards::all()), array_keys($data));
        $this->assertSame(2000.0, $data['net_worth']['change_month']);
        $this->assertSame([1200.0, 200.0], [$data['portfolio']['portfolio']['value'], $data['portfolio']['portfolio']['gain']]);
        $this->assertSame(300.0, $data['fixed_costs']['total']);
        $this->assertSame('2026-10-01', $data['deadlines']['dates'][0]['date']->toDateString());

        $this->actingAs($user)->get(route('finance-overview.index'))->assertOk()->assertSee('FTSE All-World')->assertSee('Golf')->assertSee('Oldtimer')->assertSee('Malerbetrieb Kurz');
    }

    public function test_every_range_comes_with_its_points_change_and_start(): void
    {
        [$user] = $this->memberWithHousehold();

        foreach (['2026-04-20' => 1000, '2026-05-20' => 2000, '2026-06-10' => 3000, '2026-07-01' => 4000] as $day => $value) {
            NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => $day, 'assets' => $value, 'liabilities' => 0, 'breakdown' => ['other_assets' => $value]]);
        }

        $development = app(FinanceOverview::class)->development($user, new FinanceScope, 5000.0, '1m');

        $this->assertSame(['1m', '3m', '1y', 'all'], array_keys($development['ranges']));
        $this->assertSame([4000.0, 5000.0], array_column($development['points'], 'value'));
        $this->assertSame([2000.0, null], [$development['ranges']['1m']['change'], $development['ranges']['1m']['since']]);
        // 92 days ago nothing was known yet: counted from the first day, which is named.
        $this->assertSame(4000.0, $development['ranges']['3m']['change']);
        $this->assertStringContainsString('2026', (string) $development['ranges']['3m']['since']);
        $this->assertCount(5, $development['ranges']['all']['points']);

        $empty = app(FinanceOverview::class)->development($this->memberWithHousehold()[0], new FinanceScope, 0.0);
        $this->assertSame(['points' => [], 'change' => null, 'since' => null], $empty['ranges']['1m']);
    }

    public function test_three_dashboards_are_set_up_and_the_pages_open_without_any_data(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->actingAs($user)->get(route('finance-overview.index'))->assertOk()->assertSee('Gesamtvermögen')->assertSee('Bar und Bank')->assertSee('Aktien und Fonds');
        $this->assertSame(3, FinanceDashboard::where('user_id', $user->id)->count());

        foreach (['finance-reports.index', 'financing.index', 'insurance.index'] as $page) {
            $this->get(route($page))->assertOk();
        }
    }

    public function test_a_dashboard_only_counts_what_was_chosen(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $giro = BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Giro', 'balance' => 1000, 'balance_on' => '2026-07-02']);
        BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Gemeinschaft', 'balance' => 500, 'balance_on' => '2026-07-01']);
        $cash = NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Bargeld', 'value' => 200]);
        NetWorthItem::factory()->create(['user_id' => $user->id, 'name' => 'Oldtimer', 'value' => 9000]);

        foreach (['groceries' => -60, 'travel' => -900] as $category => $amount) {
            Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'bank_account_id' => $giro->id, 'booked_on' => '2026-07-01', 'amount' => $amount, 'category' => $category]);
        }

        $data = fn (array $scope) => app(DashboardData::class)->for($user, $household->id, FinanceDashboard::factory()->make(['user_id' => $user->id, 'widgets' => ['net_worth', 'month', 'cashflow'], 'scope' => $scope]));

        $this->assertSame(10700.0, $data([])['net_worth']['net']);
        $this->assertSame(1500.0, $data(['groups' => ['accounts']])['net_worth']['net']);
        $chosen = $data(['groups' => ['accounts', 'other_assets'], 'account_ids' => [$giro->id], 'item_ids' => [$cash->id], 'excluded_categories' => ['travel']]);
        $this->assertSame(1200.0, $chosen['net_worth']['net']);
        $this->assertSame(60.0, $chosen['month']['month']['spent']);
        $this->assertSame(60.0, $chosen['cashflow']['expenses']);
        $this->assertSame(0.0, $data(['groups' => [FinanceScope::NOTHING]])['net_worth']['net']);
    }

    public function test_history_uses_the_real_portfolio_values_and_counts_single_accounts_back(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $giro = BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'balance' => 1000, 'balance_on' => '2026-07-14']);
        Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'bank_account_id' => $giro->id, 'booked_on' => '2026-07-10', 'amount' => 400]);
        $portfolio = Portfolio::factory()->create(['user_id' => $user->id]);
        $portfolio->snapshots()->create(['taken_at' => '2026-07-01 18:00', 'total_value' => 5000, 'total_cost' => 1]);
        $portfolio->snapshots()->create(['taken_at' => '2026-07-12 18:00', 'total_value' => 6000, 'total_cost' => 1]);
        // The stored sum holds an outdated portfolio value (1,000), as the snapshots did for a while.
        NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => '2026-07-05', 'assets' => 1600, 'liabilities' => 0, 'breakdown' => ['accounts' => 600, 'portfolio' => 1000]]);

        $values = fn (FinanceScope $scope) => array_column(WealthHistory::for($user, $scope), 'value');

        $this->assertSame([5600.0], $values(new FinanceScope));
        $this->assertSame([600.0], $values(new FinanceScope(['accounts'], [$giro->id])));
        $this->assertSame([5000.0, 6000.0], $values(new FinanceScope(['portfolio'])));
    }

    public function test_dashboards_are_created_changed_and_deleted_on_the_page(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Giro']);
        $page = Volt::actingAs($user)->test('finance-overview.index')->call('create', 'spending')->assertSet('editing', true);
        $dashboard = FinanceDashboard::find($page->get('dashboardId'));

        $page->set('name', 'Nur Alltag')->set('icon', '🥖')
            ->call('toggleCard', 'payees')->call('moveCard', 'month', 0)->call('resizeCard', 'month')
            ->set('scope.categories', array_values(array_diff($page->get('scope.categories'), ['travel'])))
            ->call('setRange', '3m')->assertHasNoErrors();

        $dashboard->refresh();
        $this->assertSame(['Nur Alltag', '🥖', '3m'], [$dashboard->name, $dashboard->icon, $dashboard->range]);
        $this->assertSame(['key' => 'month', 'size' => 'full'], $dashboard->widgets[0]);
        $this->assertNotContains('payees', array_column($dashboard->widgets, 'key'));
        $this->assertSame(['travel'], $dashboard->financeScope()->excludedCategories);
        $this->assertSame([], $dashboard->financeScope()->accountIds);

        $page->call('duplicate')->call('delete');
        $this->assertModelExists($dashboard);
        $page->call('show', $dashboard->id)->call('delete');
        $this->assertModelMissing($dashboard);
    }

    public function test_dashboards_and_ids_of_others_are_out_of_reach(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $foreign = FinanceDashboard::factory()->create(['user_id' => $other->id, 'name' => 'Geheimplan']);
        $account = BankAccount::factory()->create(['user_id' => $other->id, 'household_id' => $household->id]);

        Volt::actingAs($user)->test('finance-overview.index', ['d' => $foreign->id])->assertDontSee('Geheimplan')->call('show', $foreign->id)->assertStatus(404);
        $this->assertSame([], (new FinanceScope(accountIds: [$account->id]))->ownedBy($user)->accountIds);
    }
}
