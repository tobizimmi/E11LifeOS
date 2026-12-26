<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\Finance\NetWorth;
use App\Support\RealEstate\AnnexVDetails;
use App\Support\RealEstate\EstateFigures;
use App\Support\RealEstate\EstateTasks;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\FifteenPercentLimit;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\SaleGain;
use App\Support\RealEstate\TaxEntries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateTaxCasesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 12:00'));
        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    /**
     * 200,000 € plus 5 % costs, 75 % of it building: 157,500 €, 2 % = 3,150 € a year.
     *
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2022-01-10', 'equity' => 0,
            'transfer_tax_rate' => 5, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1980, 'monthly_rent' => 1000, 'monthly_costs' => 100, 'tax_rate' => 40, 'living_area' => 100,
        ])->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function rental(RealEstate $house, int $year): array
    {
        return RealEstateTax::forYear($house->fresh(), $year)['rental'];
    }

    public function test_an_inherited_house_goes_on_where_the_one_before_stopped(): void
    {
        $house = $this->house(['purchase_date' => '2025-07-01', 'tax_case' => ['kind' => 'inherited', 'predecessor_building' => 100000, 'predecessor_written' => 97500, 'predecessor_bought_on' => '2024-03-01', 'predecessor_cost' => 130000]]);

        // Half a year of 2,000 €, then the 1,500 € that are left.
        $this->assertSame([1000.0, 1500.0, 0.0], array_map(fn (int $year): float => $this->rental($house, $year)['depreciation'], [2025, 2026, 2027]));
        // The three years run from the purchase of the one before.
        $limit = FifteenPercentLimit::of($house);
        $this->assertSame([15000.0, '2027-03-01'], [$limit['limit'], $limit['ends_on']->toDateString()]);
    }

    public function test_a_sale_ends_costs_and_is_taxed_within_ten_years(): void
    {
        $house = $this->house(['tax_case' => ['kind' => 'bought', 'contract_on' => '2021-12-01', 'sale_contract_on' => '2026-03-20', 'sold_on' => '2026-05-01', 'sale_price' => 260000, 'sale_costs' => 5000]]);
        $rental = $this->rental($house, 2026);
        // Handed over on 1 May: four months.
        $this->assertSame([1050.0, 400.0, 4000.0], [$rental['depreciation'], $rental['costs'], $rental['rent']]);
        $this->assertSame([0.0, 0.0], [$this->rental($house, 2027)['result'], $this->rental($house, 2027)['depreciation']]);
        $this->assertCount(1, RealEstateTax::forecast($house));

        $sale = SaleGain::of($house);
        // 260,000 − 5,000 − 210,000 + 4 × 3,150 + 1,050.
        $this->assertSame([13650.0, 58650.0, 23460.0, '2031-12-02'], [$sale['written'], $sale['gain'], $sale['tax'], $sale['free_from']]);
        $this->assertNull(EstateFigures::of($house->fresh()));

        $house->update(['tax_case' => ['contract_on' => '2016-03-19'] + $house->tax_case]);
        $this->assertSame([0.0, 0.0], [SaleGain::of($house->fresh())['tax'], SaleGain::of($house->fresh())['share']]);
        $house->update(['tax_case' => ['contract_on' => null, 'sale_price' => 201500] + $house->tax_case]);
        // 150 € are below the limit.
        $small = SaleGain::of($house->fresh());
        $this->assertSame([150.0, 0.0], [$small['gain'], $small['tax']]);
    }

    public function test_only_owned_properties_count_as_wealth_and_a_sold_one_asks_for_nothing_new(): void
    {
        $house = $this->house();
        $this->house(['name' => 'Geplant', 'status' => 'planning', 'purchase_date' => null, 'purchase_price' => 500000]);
        // Bought long ago, only the status was never changed.
        $this->house(['name' => 'Alt', 'status' => 'planning', 'purchase_price' => 100000]);
        $house->maintenances()->create(['title' => 'Heizung', 'interval_months' => 12, 'due_on' => '2026-06-01']);
        $invoice = $house->invoices()->create(['vendor' => 'Notar', 'invoice_date' => '2026-06-01', 'due_on' => '2026-06-10', 'amount' => 500, 'labor_amount' => 0]);
        $this->assertSame(300000.0, NetWorth::for($this->user)['assets']);
        $this->assertCount(2, array_filter(array_column(EstateTasks::of($house->fresh()), 'key'), fn (string $key): bool => str_starts_with($key, 'maintenance-') || $key === 'invoice-'.$invoice->id));

        $house->update(['tax_case' => ['kind' => 'bought', 'sold_on' => '2026-06-01', 'sale_price' => 250000]]);
        $this->assertSame(100000.0, NetWorth::for($this->user)['assets']);
        $keys = array_column(EstateTasks::of($house->fresh()), 'key');
        $this->assertContains('invoice-'.$invoice->id, $keys);
        $this->assertSame([], array_filter($keys, fn (string $key): bool => str_starts_with($key, 'maintenance-')));
    }

    public function test_a_holiday_flat_used_by_the_owner_counts_by_days(): void
    {
        $house = $this->house();
        TaxEntries::set($house, 2025, 'let_days', '150');
        TaxEntries::set($house, 2025, 'own_days', '50');
        $this->assertFalse(TaxEntries::set($house, 2025, 'own_days', '400'));

        $rental = $this->rental($house, 2025);
        $this->assertSame([12000.0, 2362.5, 900.0, 75.0], [$rental['rent'], $rental['depreciation'], $rental['costs'], $rental['cost_share']]);
    }

    public function test_a_disagio_counts_at_once_or_is_spread(): void
    {
        $house = $this->house();
        $loan = $house->loans()->create(['lender' => 'Volksbank', 'amount' => 100000, 'interest_rate' => 3, 'repayment_rate' => 3, 'fixed_years' => 10, 'start_on' => '2025-07-01', 'disagio' => 5000]);
        $this->assertSame([5000.0, 0.0, 0.0], [$loan->disagioIn(2025), $loan->disagioIn(2026), $loan->disagioIn(2024)]);
        $loan->update(['disagio' => 6000]);
        // More than 5 %: over ten years by months.
        $this->assertSame([300.0, 600.0, 300.0, 0.0], [$loan->disagioIn(2025), $loan->disagioIn(2026), $loan->disagioIn(2035), $loan->disagioIn(2036)]);
    }

    public function test_the_remaining_life_of_the_report_counts_exactly(): void
    {
        $house = $this->house(['depreciation_method' => 'own', 'depreciation_rate' => 4, 'tax_case' => ['kind' => 'bought', 'report_years' => 30]]);
        $this->assertSame(5250.0, $this->rental($house, 2025)['depreciation']);
    }

    public function test_each_line_shows_its_amounts_and_is_compared(): void
    {
        $house = $this->house();
        $house->invoices()->create(['vendor' => 'Klempner', 'invoice_date' => '2025-04-01', 'paid_on' => '2025-04-05', 'amount' => 500, 'labor_amount' => 0, 'tax_treatment' => 'running']);
        $this->actingAs($this->user);

        $rows = collect(AnnexVDetails::of($house->fresh(), 2025, $this->rental($house, 2025)))->keyBy('key');
        $this->assertSame([['label' => 'Klempner', 'date' => '2025-04-05', 'amount' => 500.0]], $rows['maintenance']['items']);
        $this->assertSame(['200.000,00 € Kaufpreis + 10.000,00 € Nebenkosten, davon 75 % Gebäude = 157.500,00 €', '× 2 %'], $rows['afa']['steps']);

        Volt::test('real-estate.tax', ['realEstateId' => $house->id])->set('year', 2025)
            ->call('compareLine', 'afa', 'viel')->assertHasErrors('compare.afa')
            ->call('compareLine', 'afa', '3.151,00')->assertHasNoErrors()->assertDontSee('Unterschied')
            ->call('compareLine', 'maintenance', '400')->assertSee('+100,00 €');
        $this->assertEquals(['afa' => 3151, 'maintenance' => 400], $house->taxYears()->first()->compared);
    }

    public function test_special_cases_are_entered_on_the_page(): void
    {
        $house = $this->house();
        $this->actingAs($this->user);

        Volt::test('real-estate.tax', ['realEstateId' => $house->id])
            ->set('special.kind', 'gifted')->call('saveSpecial')->assertHasErrors('special.predecessor_building')
            ->set('special.predecessor_building', '100.000')->set('special.predecessor_written', '120.000')->call('saveSpecial')->assertHasErrors('special.predecessor_written')
            ->set('special.predecessor_written', '20.000')->set('special.predecessor_cost', '130.000')->set('special.predecessor_bought_on', '2010-01-01')
            ->set('special.sold_on', '2026-06-01')->call('saveSpecial')->assertHasErrors('special.sale_price')
            ->set('special.sale_price', '300.000')->call('saveSpecial')->assertHasNoErrors()->assertSee('mehr als zehn Jahre')->assertSet('special.predecessor_building', '100000');
        // Back to a purchase: what belonged to the gift is gone.
        Volt::test('real-estate.tax', ['realEstateId' => $house->id])->set('special.kind', 'bought')->set('special.sold_on', '')->set('special.sale_price', '')->call('saveSpecial')->assertHasNoErrors();
        $this->assertSame([null, null], [$house->fresh()->tax_case['predecessor_building'], SaleGain::of($house->fresh())]);
    }

    public function test_the_year_is_forecast_and_the_prepayments_are_checked(): void
    {
        $house = $this->house(['monthly_rent' => 0]);
        $tenant = RealEstateTenant::factory()->create(['real_estate_id' => $house->id, 'name' => 'Anna Alt', 'move_in_on' => '2024-01-01', 'move_out_on' => null, 'cold_rent' => 1000, 'utilities_advance' => 0, 'deposit' => 0]);

        foreach (range(1, 5) as $month) {
            RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => "2026-0$month-01", 'amount' => 1000, 'paid_on' => "2026-0$month-03"]);
        }

        // 5,000 € are here, seven months are still to come; 3,150 € depreciation and 1,200 € costs.
        $forecast = EstateTaxYear::forecast($house->fresh());
        $this->assertSame([5000.0, 7000.0, 650.0, 7650.0, -3060.0, 400.0], [$forecast['received'], $forecast['expected'], $forecast['result_now'], $forecast['result'], $forecast['effect'], $forecast['per_thousand']]);

        $this->user->update(['tax_rate' => 40]);
        $this->actingAs($this->user);
        $page = Volt::test('real-estate.tax-year')->assertSee('7.650 €')->set('assumed', '1.000')->call('savePrepayment')->assertSee('Leg etwa 2.660 €');
        $page->set('assumed', '15.000')->call('savePrepayment')->assertSee('Du zahlst etwa 2.940 €')->assertSee('1.470 €')->set('assumed', '7.700')->call('savePrepayment')->assertSee('Sie passen')
            ->set('assumed', 'viel')->call('savePrepayment')->assertHasErrors('assumed');

        // A loss of the year of the purchase does not count.
        $this->house(['name' => 'Neu', 'purchase_date' => '2026-01-10', 'monthly_rent' => 100]);
        $all = EstateTaxYear::all($this->user->fresh(), $this->household->id, 2026);
        $this->assertSame([7650.0, 4500.0], [$all['prepayment']['expected'], $all['total']]);
    }

    public function test_the_app_uses_the_same_figures(): void
    {
        $house = $this->house();
        $headers = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $base = '/api/v1/real-estate/'.$house->id.'/tax';

        $this->getJson("$base?year=2026", $headers)->assertOk()->assertJsonPath('data.special.kind', 'bought')->assertJsonPath('data.sale', null)->assertJsonPath('data.outlook.year', 2026);
        $this->putJson("$base/compare?year=2025", ['key' => 'afa', 'value' => '3000'], $headers)->assertOk()->assertJsonFragment(['key' => 'afa', 'differs' => true]);
        $this->putJson("$base/special?year=2026", ['kind' => 'bought', 'sold_on' => '2026-05-01', 'sale_price' => 250000], $headers)->assertOk()->assertJsonPath('data.sale.price', 250000);
        $this->putJson('/api/v1/real-estate/tax-year/prepayment', ['income' => 5000], $headers)->assertOk()->assertJsonPath('data.assumed', 5000);
        $this->getJson('/api/v1/real-estate/tax-year?year=2025', $headers)->assertOk()->assertJsonCount(1, 'data.rows')->assertJsonPath('data.prepayment', null);
    }
}
