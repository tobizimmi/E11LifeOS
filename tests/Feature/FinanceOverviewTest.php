<?php

namespace Tests\Feature;

use App\Models\Financing;
use App\Models\NetWorthItem;
use App\Models\NetWorthSnapshot;
use App\Models\Portfolio;
use App\Models\Security;
use App\Support\Finance\FinanceOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FinanceOverviewTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_all_areas_come_together_without_asking_for_quotes(): void
    {
        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        Http::preventStrayRequests();
        [$user, $household] = $this->memberWithHousehold();
        NetWorthItem::factory()->create(['user_id' => $user->id, 'value' => 10000]);
        NetWorthSnapshot::create(['user_id' => $user->id, 'taken_on' => '2026-06-10', 'assets' => 8000, 'liabilities' => 0, 'breakdown' => []]);
        Financing::factory()->leasing()->create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Golf', 'monthly_rate' => 300, 'starts_on' => '2024-10-01', 'term_months' => 24]);
        $portfolio = Portfolio::factory()->create(['user_id' => $user->id]);
        $portfolio->positions()->create(['symbol' => 'VWCE.DE', 'name' => 'FTSE All-World', 'quantity' => 10, 'avg_buy_price' => 100, 'currency' => 'EUR', 'asset_type' => 'etf']);
        Security::factory()->create(['symbol' => 'VWCE.DE', 'last_price' => 120, 'previous_close' => 118, 'currency' => 'EUR', 'price_updated_at' => now()->subDays(3)]);

        $overview = app(FinanceOverview::class)->for($user);

        $this->assertSame(2000.0, $overview['net_worth']['change_month']);
        $this->assertSame([1200.0, 200.0], [$overview['portfolio']['value'], $overview['portfolio']['gain']]);
        $this->assertSame(300.0, $overview['fixed_costs']);
        $this->assertSame('2026-10-01', $overview['dates'][0]['date']->toDateString());

        $this->actingAs($user)->get(route('finance-overview.index'))->assertOk()->assertSee('FTSE All-World')->assertSee('Golf');
    }

    public function test_the_page_opens_without_any_data(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->actingAs($user)->get(route('finance-overview.index'))->assertOk();
        $this->get(route('finance-reports.index'))->assertOk();
        $this->get(route('financing.index'))->assertOk();
        $this->get(route('insurance.index'))->assertOk();
    }
}
