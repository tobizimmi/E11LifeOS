<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTaxNotice;
use App\Models\RealEstateTaxYear;
use App\Models\RealEstateTenant;
use App\Models\TaxReturn;
use App\Models\User;
use App\Support\Finance\NetWorth;
use App\Support\RealEstate\AnlageV;
use App\Support\RealEstate\BuildingDepreciation;
use App\Support\RealEstate\EstateSale;
use App\Support\RealEstate\EstateTaxPage;
use App\Support\RealEstate\EstateTaxYear;
use App\Support\RealEstate\InvoiceKinds;
use App\Support\RealEstate\RealEstateLink;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\RentIncome;
use App\Support\RealEstate\TaxProfile;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnPdf;
use App\Support\Tax\TaxReturnResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateTaxTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00'));
    }

    /**
     * Building costs of 250,000 € (price 300,000 with 50,000 for the land), 2 % = 5,000 € a year.
     *
     * @param  array<string, mixed>  $property
     * @return array{0: User, 1: RealEstate, 2: Household}
     */
    private function property(array $property = []): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $realEstate = RealEstate::factory()->rental()->for($household)->create($property + [
            'created_by' => $user->id, 'name' => 'Lindenhaus', 'status' => 'done', 'living_area' => 100, 'purchase_date' => '2024-07-01', 'purchase_price' => 312500,
            'transfer_tax_rate' => 0, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 20, 'construction_year' => 1980, 'monthly_costs' => 0, 'monthly_rent' => 1000, 'tax_rate' => 40,
        ]);
        $this->actingAs($user);

        return [$user, $realEstate, $household];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function invoice(RealEstate $realEstate, float $amount, string $day, string $treatment = 'maintenance', array $data = []): RealEstateInvoice
    {
        return $realEstate->invoices()->create($data + ['vendor' => 'Firma', 'invoice_date' => $day, 'paid_on' => $day, 'amount' => $amount, 'tax_treatment' => $treatment]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function tenant(RealEstate $realEstate, array $data = []): RealEstateTenant
    {
        return RealEstateTenant::factory()->create($data + ['real_estate_id' => $realEstate->id, 'move_in_on' => '2024-07-01', 'cold_rent' => 800, 'utilities_advance' => 200, 'due_day' => 3]);
    }

    private function pay(RealEstateTenant $tenant, string $month, string $day, float $amount = 1000): void
    {
        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => $month.'-01', 'paid_on' => $day, 'amount' => $amount]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rental(RealEstate $realEstate, int $year): array
    {
        return RealEstateTax::forYear($realEstate->fresh(), $year)['rental'];
    }

    /**
     * @return array<string, float>
     */
    private function lines(RealEstate $realEstate, int $year): array
    {
        $realEstate = $realEstate->fresh();

        return array_column(AnlageV::lines($realEstate, RealEstateTax::forYear($realEstate, $year)), 'value', 'key');
    }

    // ── Depreciation ─────────────────────────────────────────────────────

    public function test_linear_depreciation_with_own_rate_furniture_and_the_month_of_the_sale(): void
    {
        [, $realEstate] = $this->property();
        $this->assertSame([2500.0, 5000.0], [$this->rental($realEstate, 2024)['depreciation'], $this->rental($realEstate, 2025)['depreciation']]);

        // 10,000 € of the price is a kitchen: 8,000 € less for the building, 1,000 € a year over ten years.
        TaxProfile::save($realEstate, ['inventory_amount' => 10000, 'inventory_life' => 10, 'depreciation_rate' => 2.5]);
        $rental = $this->rental($realEstate, 2025);
        $this->assertSame([242000 * 0.025, 1000.0], [$rental['depreciation'], $rental['assets']]);
        $this->assertSame(500.0, $this->rental($realEstate, 2024)['assets']);

        TaxProfile::save($realEstate->fresh(), ['sold_on' => '2026-03-15', 'sale_contract_on' => '2026-02-01', 'sale_price' => 350000]);
        $this->assertSame([round(242000 * 0.025 / 4, 2), 250.0], [$this->rental($realEstate, 2026)['depreciation'], $this->rental($realEstate, 2026)['assets']]);
        $this->assertSame(0.0, $this->rental($realEstate, 2027)['depreciation']);
        $this->assertSame(3000.0, $this->rental($realEstate, 2026)['rent']);
    }

    public function test_later_costs_count_from_their_year_on(): void
    {
        [, $realEstate] = $this->property();
        $this->invoice($realEstate, 50000, '2026-05-01', 'extension');

        $this->assertSame(5000.0, $this->rental($realEstate, 2025)['depreciation']);
        $this->assertSame(6000.0, $this->rental($realEstate, 2026)['depreciation']);
        // An extension does not count towards the 15 % limit.
        $this->assertSame(0.0, RealEstateTax::forYear($realEstate->fresh(), 2026)['fifteen']['used']);
    }

    public function test_new_buildings_declining_and_with_special_depreciation(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => '2024-01-01', 'construction_year' => 2024, 'living_area' => 50]);
        TaxProfile::save($realEstate, ['degressive' => true]);
        $rows = BuildingDepreciation::schedule($realEstate->fresh(), 250000, [], 2060);
        $this->assertSame([12500.0, 11875.0], [round($rows[2024]['building'], 2), round($rows[2025]['building'], 2)]);
        $this->assertSame('declining', $rows[2030]['method']);
        // It changes to linear once the rest divided by the remaining years is more, and ends at zero.
        $this->assertSame('rest', $rows[2045]['method']);
        $this->assertEqualsWithDelta(250000, array_sum(array_column($rows, 'building')), 0.01);

        // § 7b: 5 % of at most 4,000 € per m² for four years, next to the declining depreciation.
        TaxProfile::save($realEstate->fresh(), ['special_7b' => true, 'special_area' => 50]);
        $rows = BuildingDepreciation::schedule($realEstate->fresh(), 250000, [], 2060);
        $this->assertSame([10000.0, 10000.0, 0.0], [$rows[2024]['special'], $rows[2027]['special'], $rows[2028]['special']]);
        $this->assertSame(11875.0, round($rows[2025]['building'], 2));
        // From the fifth year on 5 % of what is really left.
        $this->assertEqualsWithDelta($rows[2027]['left'] * 0.05, $rows[2028]['building'], 0.01);
        $this->assertEqualsWithDelta(250000, array_sum(array_column($rows, 'building')) + 40000, 0.01);

        // More than 5,200 € per m² excludes it.
        TaxProfile::save($realEstate->fresh(), ['special_area' => 45]);
        $this->assertSame(0.0, $this->rental($realEstate, 2025)['special']);
        $this->assertStringContainsString('5.200', implode(' ', RealEstateTax::forYear($realEstate->fresh(), 2025)['warnings']));
    }

    public function test_inherited_property_goes_on_with_the_previous_figures(): void
    {
        [, $realEstate] = $this->property(['construction_year' => 1900]);
        TaxProfile::save($realEstate, ['acquired_by' => 'inheritance', 'previous_bought_on' => '1985-07-01', 'previous_base' => 100000]);

        // 2.5 % of the previous base; 40 years are over in June 2025.
        $this->assertSame([1250.0, 1250.0, 0.0], [$this->rental($realEstate, 2024)['depreciation'], $this->rental($realEstate, 2025)['depreciation'], $this->rental($realEstate, 2026)['depreciation']]);
        // The previous purchase is long ago: no 15 % limit.
        $this->invoice($realEstate, 90000, '2025-03-01');
        $this->assertSame(90000.0, $this->rental($realEstate, 2025)['maintenance']);

        TaxProfile::save($realEstate->fresh(), ['acquired_by' => 'purchase']);
        $this->assertNull(TaxProfile::toArray($realEstate->fresh())['previous_base']);
        $this->assertSame(0.0, $this->rental($realEstate, 2025)['maintenance']);
    }

    public function test_monument_has_its_own_depreciation(): void
    {
        [, $realEstate] = $this->property();
        $this->invoice($realEstate, 100000, '2025-06-01', 'acquisition');
        TaxProfile::save($realEstate, ['monument' => 'monument', 'monument_year' => 2025, 'monument_amount' => 80000]);

        $this->assertSame([7200.0, 5400.0], [$this->rental($realEstate, 2025)['monument'], $this->rental($realEstate, 2025)['depreciation']]);
        $this->assertSame([7200.0, 5600.0, 0.0], [$this->rental($realEstate, 2032)['monument'], $this->rental($realEstate, 2036)['monument'], $this->rental($realEstate, 2037)['monument']]);
    }

    // ── Invoices ─────────────────────────────────────────────────────────

    public function test_the_day_of_the_work_decides_about_the_15_percent_limit(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => '2023-06-01']);
        $late = $this->invoice($realEstate, 59500, '2026-07-10');
        $this->assertSame(59500.0, $this->rental($realEstate, 2026)['maintenance']);

        // Done within the three years, although the invoice came later: 50,000 € net are over 37,500 €.
        $late->update(['work_done_on' => '2026-05-20']);
        $tax = RealEstateTax::forYear($realEstate->fresh(), 2026);
        $this->assertSame([true, 37500.0, 50000.0, 0.0, false], [$tax['fifteen']['exceeded'], $tax['fifteen']['limit'], $tax['fifteen']['used'], $tax['rental']['maintenance'], $tax['fifteen']['open']]);
        $this->assertSame(round(309500 * 0.02, 2), $tax['rental']['depreciation']);

        // Yearly servicing, assets and low-value items are outside of it.
        $late->update(['tax_treatment' => 'immediate']);
        $this->assertSame([59500.0, 0.0], [$this->rental($realEstate, 2026)['maintenance'], RealEstateTax::forYear($realEstate->fresh(), 2026)['fifteen']['used']]);
    }

    public function test_assets_low_value_items_and_other_costs(): void
    {
        [, $realEstate] = $this->property();
        $this->invoice($realEstate, 12000, '2025-04-01', 'asset', ['useful_life' => 10, 'notes' => 'Einbauküche']);
        $this->invoice($realEstate, 900, '2025-05-01', 'low_value');
        $this->invoice($realEstate, 300, '2025-05-01', 'financing');
        $this->invoice($realEstate, 200, '2025-05-01', 'other');
        EstateTaxYear::saveEntries($realEstate, 2025, ['travel_km' => 1000, 'other_costs' => 50, 'settlement' => -120, 'grants' => 0]);

        // April to December: 9 of 120 months of the kitchen plus the item bought for 900 €.
        $lines = $this->lines($realEstate, 2025);
        $this->assertSame([1800.0, 300.0, 550.0, -120.0], [$lines['assets'], $lines['financing'], $lines['other'], $lines['settlement']]);
        $this->assertSame(1200.0, $this->lines($realEstate, 2026)['assets']);
        $this->assertSame(['settlement' => -120, 'travel_km' => 1000, 'other_costs' => 50], collect(RealEstateTaxYear::sole()->entries)->map(fn ($value) => (int) $value)->sortKeys()->sortKeysUsing(fn ($a, $b) => array_search($a, ['settlement', 'travel_km', 'other_costs']) <=> array_search($b, ['settlement', 'travel_km', 'other_costs']))->all());

        $this->assertSame(['treatment' => 'asset', 'life' => 10], InvoiceKinds::suggest('kitchen', 900));
        $this->assertSame(['treatment' => 'low_value', 'life' => null], InvoiceKinds::suggest('appliance', 952));
        $this->assertSame(['treatment' => 'asset', 'life' => 10], InvoiceKinds::suggest('appliance', 953));
    }

    public function test_maintenance_spread_over_years(): void
    {
        [, $realEstate] = $this->property(['purchase_date' => '2015-01-01']);
        $this->invoice($realEstate, 20000, '2024-05-01', 'maintenance', ['spread_years' => 4]);
        $this->invoice($realEstate, 1000, '2025-05-01');

        $this->assertSame(['maintenance' => 1000.0, 'spread_1' => 5000.0], array_intersect_key($this->lines($realEstate, 2025), ['maintenance' => 0, 'spread' => 0, 'spread_1' => 0]));
        $this->assertSame(5000.0, $this->lines($realEstate, 2024)['spread']);
        $this->assertSame(6000.0, $this->rental($realEstate, 2025)['maintenance']);
        $this->assertArrayNotHasKey('spread_4', $this->lines($realEstate, 2028));

        // What is left counts in the year of the sale.
        TaxProfile::save($realEstate, ['sold_on' => '2026-06-30', 'sale_contract_on' => '2026-05-01', 'sale_price' => 1]);
        $this->assertSame(10000.0, $this->lines($realEstate, 2026)['spread_2']);
    }

    public function test_saving_an_invoice_drops_fields_that_do_not_fit(): void
    {
        [, $realEstate] = $this->property();
        $invoice = $this->invoice($realEstate, 5000, '2025-05-01');
        EstateTaxPage::saveInvoice($invoice, ['tax_treatment' => 'asset', 'useful_life' => '10', 'spread_years' => '3', 'work_done_on' => '', 'unit_id' => '']);
        $this->assertSame([10, null], [$invoice->fresh()->useful_life, $invoice->fresh()->spread_years]);
        EstateTaxPage::saveInvoice($invoice, ['tax_treatment' => 'auto', 'useful_life' => '10', 'spread_years' => '3']);
        $this->assertSame([null, 3], [$invoice->fresh()->useful_life, $invoice->fresh()->spread_years]);
    }

    // ── Interest and rent ────────────────────────────────────────────────

    public function test_discount_of_a_loan(): void
    {
        [, $realEstate] = $this->property();
        $loan = $realEstate->loans()->create(['lender' => 'Bank', 'amount' => 100000, 'interest_rate' => 0, 'repayment_rate' => 5, 'fixed_years' => 10, 'start_on' => '2025-07-01', 'discount' => 8000]);

        // 5,000 € at once, the other 3,000 € over 120 months from July 2025 on.
        $this->assertSame([5150.0, 300.0, 150.0, 0.0], [RealEstateTax::discount($loan, 2025), RealEstateTax::discount($loan, 2026), RealEstateTax::discount($loan, 2035), RealEstateTax::discount($loan, 2036)]);
        $this->assertSame(5150.0, $this->lines($realEstate, 2025)['interest']);
        $loan->update(['fixed_years' => 4]);
        $this->assertSame(1000.0, RealEstateTax::discount($loan, 2025));
    }

    public function test_rent_paid_around_new_year_and_split_for_the_form(): void
    {
        [, $realEstate] = $this->property();
        $flat = $this->tenant($realEstate);
        $shop = $this->tenant($realEstate, ['unit' => 'Laden']);
        $shop->fresh();
        $realEstate->units()->where('name', 'Laden')->update(['kind' => 'commercial']);
        $sister = $this->tenant($realEstate, ['unit' => 'Dach', 'is_relative' => true, 'cold_rent' => 300, 'utilities_advance' => 100]);

        $this->pay($flat, '2026-01', '2025-12-28');
        $this->pay($flat, '2025-12', '2026-01-05');
        $this->pay($flat, '2026-02', '2025-12-29');
        $this->pay($shop, '2026-01', '2026-01-03');
        $this->pay($sister, '2026-01', '2026-01-03', 400);

        // January paid from 22 December on belongs to 2026, February paid then does not.
        $this->assertSame(1000.0, RentIncome::in($realEstate->fresh(), 2025)['total']);
        $income = RentIncome::in($realEstate->fresh(), 2026);
        $this->assertSame([3400.0, 1600.0, 800.0, 300.0, 600.0, 100.0], [$income['total'], $income['flats'], $income['rooms'], $income['relatives'], $income['utilities'], $income['relatives_utilities']]);
        $this->assertSame(['rent' => 1600.0, 'rent_other' => 800.0, 'rent_relatives' => 300.0, 'utilities' => 600.0, 'utilities_relatives' => 100.0], array_intersect_key($this->lines($realEstate, 2026), array_flip(AnlageV::INCOME_KEYS)));
    }

    public function test_cheap_letting_cuts_the_costs(): void
    {
        [, $realEstate] = $this->property();
        $tenant = $this->tenant($realEstate, ['cold_rent' => 300, 'utilities_advance' => 100, 'usual_rent' => 1000]);
        $this->pay($tenant, '2025-05', '2025-05-03', 400);

        // 40 % of the usual rent: 60 % of 5,000 € depreciation does not count.
        $rental = $this->rental($realEstate, 2025);
        $this->assertSame([5000.0, 3000.0, 400.0 - 2000], [$rental['expenses'], $rental['reduction'], $rental['result']]);
        $tenant->update(['usual_rent' => 700]);
        $this->assertSame(0.0, $this->rental($realEstate, 2025)['reduction']);
        $this->assertStringContainsString('Prognose', implode(' ', RealEstateTax::forYear($realEstate->fresh(), 2025)['warnings']));
    }

    // ── Use of the flats ─────────────────────────────────────────────────

    public function test_own_use_and_holiday_flats_leave_their_costs_out(): void
    {
        [, $realEstate] = $this->property();
        $big = $realEstate->units()->create(['name' => 'EG', 'area' => 75]);
        $small = $realEstate->units()->create(['name' => 'OG', 'area' => 25]);
        $this->invoice($realEstate, 1000, '2025-05-01', 'immediate', ['unit_id' => $small->id]);
        $this->invoice($realEstate, 2000, '2025-05-01', 'immediate');
        $this->assertSame([5000.0, 3000.0], [$this->rental($realEstate, 2025)['depreciation'], $this->rental($realEstate, 2025)['maintenance']]);

        EstateTaxPage::saveUse($small, 2025, ['kind' => 'own', 'months' => null]);
        // Three quarters let; the repair in the own flat does not count at all.
        $this->assertSame([3750.0, 1500.0], [$this->rental($realEstate, 2025)['depreciation'], $this->rental($realEstate, 2025)['maintenance']]);
        $this->assertSame(5000.0, $this->rental($realEstate, 2026)['depreciation']);
        $this->assertSame('25,00 m²', collect(AnlageV::details($realEstate->fresh(), 2025))->firstWhere('line', '12')['value']);

        EstateTaxPage::saveUse($small, 2025, ['kind' => 'holiday', 'let_days' => 150, 'own_days' => 50, 'income' => 6000]);
        $this->assertSame([4687.5, 2625.0, 6000.0], [$this->rental($realEstate, 2025)['depreciation'], $this->rental($realEstate, 2025)['maintenance'], $this->rental($realEstate, 2025)['rent']]);
        $this->assertNull(RealEstateTax::forYear($realEstate->fresh(), 2025)['owner']);

        EstateTaxPage::saveUse($small, 2025, ['kind' => null]);
        $this->assertSame(5000.0, $this->rental($realEstate, 2025)['depreciation']);
        $this->assertSame(75.0, $big->area);
    }

    // ── Sale ─────────────────────────────────────────────────────────────

    public function test_sale_within_and_after_ten_years(): void
    {
        [$user, $realEstate, $household] = $this->property(['purchase_date' => '2017-01-01']);
        TaxProfile::save($realEstate, ['contract_on' => '2016-11-30', 'sold_on' => '2026-11-30', 'sale_contract_on' => '2026-11-30', 'sale_price' => 400000, 'sale_costs' => 2500]);
        $sale = EstateSale::for($realEstate->fresh());

        // Exactly ten years are not enough. 2017 to November 2026 are 119 months of 5,000 € a year.
        $depreciation = round(5000 * 119 / 12, 2);
        $this->assertSame([false, '2026-12-01', $depreciation, round(400000 - 2500 - 312500 + 5000 * 119 / 12, 2)], [$sale['tax_free'], $sale['tax_free_from'], $sale['depreciation'], $sale['gain']]);
        $this->assertSame(round(-$sale['gain'] * 0.4, 2), $sale['effect']);
        $this->assertEmpty(collect(NetWorth::for($user, $household)['groups'] ?? [])->firstWhere('key', 'real_estate')['rows'] ?? []);

        TaxProfile::save($realEstate->fresh(), ['sale_contract_on' => '2026-12-01']);
        $this->assertTrue(EstateSale::for($realEstate->fresh())['tax_free']);
        TaxProfile::save($realEstate->fresh(), ['sold_on' => null]);
        $this->assertNull(EstateSale::for($realEstate->fresh()));
    }

    // ── Year ─────────────────────────────────────────────────────────────

    public function test_forecast_counts_open_rent_and_invoices(): void
    {
        [, $realEstate] = $this->property();
        $tenant = $this->tenant($realEstate);

        foreach (range(1, 10) as $month) {
            $this->pay($tenant, sprintf('2026-%02d', $month), sprintf('2026-%02d-03', $month));
        }

        $this->invoice($realEstate, 500, '2026-12-01', 'maintenance', ['paid_on' => null]);
        $realEstate = $realEstate->fresh();
        $forecast = EstateTaxYear::forecast($realEstate, RealEstateTax::forYear($realEstate, 2026));
        $this->assertSame([2000.0, 500.0, 10000.0 - 5000 + 2000 - 500], [$forecast['rent_open'], $forecast['invoices_open'], $forecast['result']]);
        $this->assertNull(EstateTaxYear::forecast($realEstate, RealEstateTax::forYear($realEstate, 2025)));
    }

    public function test_a_closed_year_shows_later_changes(): void
    {
        [, $realEstate] = $this->property();
        EstateTaxYear::close($realEstate, 2025);
        $page = EstateTaxPage::for($realEstate->fresh(), 2025);
        $this->assertSame(['2026-12-10', []], [$page['closed_on'], $page['changes']]);

        $this->invoice($realEstate, 700, '2025-05-01', 'other');
        $changes = collect(EstateTaxPage::for($realEstate->fresh(), 2025)['changes'])->keyBy('key');
        $this->assertSame([[0.0, 700.0], [7000.0, 6300.0]], [[$changes['other']['before'], $changes['other']['now']], [$changes['result']['before'], $changes['result']['now']]]);
        EstateTaxYear::reopen($realEstate, 2025);
        $this->assertNull(EstateTaxPage::for($realEstate->fresh(), 2025)['closed_on']);
    }

    public function test_prepayments_assessment_and_their_dates(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $realEstate->owners()->create(['name' => 'Kim', 'share' => 50, 'position' => 0]);
        $realEstate->owners()->create(['name' => 'Alex', 'share' => 50, 'position' => 1]);
        // Bought this year with a loss: does not count for the prepayments yet.
        RealEstate::factory()->rental(0)->for($household)->create(['created_by' => $user->id, 'status' => 'purchased', 'purchase_date' => '2026-01-01', 'purchase_price' => 100000, 'tax_rate' => 40, 'transfer_tax_rate' => 0, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 0, 'monthly_costs' => 0]);
        $overview = EstateTaxYear::overview($user, $household->id, 2026);
        $this->assertSame([5000.0, ['Kim' => 3500.0, 'Alex' => 3500.0]], [$overview['total'], $overview['owners']]);

        $notice = RealEstateTaxNotice::create(['user_id' => $user->id, 'household_id' => $household->id, 'year' => 2026, 'prepayment' => 900, 'prepayment_income' => 9000, 'notice_on' => '2026-11-24', 'notice_income' => 5000.4]);
        $prepayments = EstateTaxYear::prepayments($notice, $overview);
        $this->assertSame([3600.0, 7000.0, -2000.0, -800.0, -2000.0, 'lower', '2026-12-10'], [$prepayments['yearly'], $prepayments['expected'], $prepayments['difference'], $prepayments['tax'], $prepayments['ignored'], $prepayments['advice'], $prepayments['next']]);

        // 24 + 4 = Saturday 28 November, so Monday the 30th; a month later is 30 December.
        $assessment = EstateTaxYear::assessment($notice, $overview['filed']);
        $this->assertSame(['2026-11-30', '2026-12-30', 20, true], [$assessment['announced_on'], $assessment['objection_until'], $assessment['days_left'], $assessment['matches']]);
        $notice->update(['notice_income' => 5002, 'notice_on' => '2026-11-20']);
        // 24 November, a month later is Christmas Eve, a Thursday.
        $this->assertSame([false, '2026-12-24'], [EstateTaxYear::assessment($notice, 5000)['matches'], EstateTaxYear::assessment($notice, 5000)['objection_until']]);

        $titles = array_column(RealEstateLink::events($user, $household->id, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')), 'title');
        $this->assertCount(2, array_filter($titles, fn (string $title) => str_contains($title, 'Vorauszahlung') || str_contains($title, 'Einspruch')));

        // Only the member who entered them sees these dates.
        $other = $this->addMemberTo($household);
        $this->assertSame([], array_filter(array_column(RealEstateLink::events($other, $household->id, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')), 'kind'), fn (string $kind) => $kind === 'tax'));
    }

    // ── Tax return and pages ─────────────────────────────────────────────

    public function test_the_tax_return_takes_over_every_line(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $this->invoice($realEstate, 12000, '2025-01-01', 'asset', ['useful_life' => 10]);
        $this->invoice($realEstate, 300, '2025-05-01', 'financing');
        $return = TaxReturn::for($user, $household->id, 2025);
        $data = TaxReturnData::for($return);
        $fields = $data->fields();
        $prefix = 'v.'.$realEstate->id.'.';

        $this->assertArrayHasKey($prefix.'assets', $fields);
        $this->assertArrayNotHasKey($prefix.'monument', $fields);
        $this->assertSame(['60', '45'], [$fields[$prefix.'assets']['code'], $fields[$prefix.'assets']['line']]);
        $this->assertSame($this->rental($realEstate, 2025)['result'], 12000.0 - 5000 - 1200 - 300);
        $this->assertStringStartsWith('%PDF', TaxReturnPdf::forms($return, $data, $fields, TaxReturnResult::calculate($return, $fields)));
    }

    public function test_the_tax_page_and_the_year_of_all_properties(): void
    {
        [$user, $realEstate, $household] = $this->property();
        $invoice = $this->invoice($realEstate, 1200, '2026-05-01');
        $unit = $realEstate->units()->create(['name' => 'EG', 'area' => 100]);
        $this->get(route('real-estate.show', ['realEstate' => $realEstate, 'tab' => 'tax', 'year' => 2025]))->assertOk()->assertSee('Anlage V')->assertSee('Abschreibung des Gebäudes');

        Volt::test('real-estate.tax', ['realEstateId' => $realEstate->id, 'year' => 2026])
            ->set('entries.travel_km', '1.000')->call('saveEntries')->assertHasNoErrors()->assertSee('1.000 km')
            ->call('closeYear')->assertSee('Abgeschlossen am')
            ->set('section', 'invoices')->call('editInvoice', $invoice->id)->set('kind', 'kitchen')->assertSet('invoice.tax_treatment', 'asset')->call('saveInvoice')->assertHasNoErrors()
            ->assertSee('Noch abzuschreibender Wert')
            ->set('section', 'cases')->set('uses.'.$unit->id.'.kind', 'own')->set('uses.'.$unit->id.'.months', '6')->call('saveUse', $unit->id)->assertHasNoErrors()
            ->set('profile.sold_on', '2026-12-01')->call('saveProfile')->assertHasErrors(['profile.sale_price'])
            ->set('profile.sale_price', '400.000')->set('profile.sale_contract_on', '2026-11-01')->call('saveProfile')->assertHasNoErrors()
            ->set('section', 'form')->assertSee('Seit der Abgabe geändert')->assertSee('Verkauf am 01.12.2026');
        $this->assertSame(['asset', 10], [$invoice->fresh()->tax_treatment, $invoice->fresh()->useful_life]);
        $this->assertSame(400000.0, TaxProfile::for($realEstate->fresh())->amount('sale_price'));

        $this->get(route('real-estate.taxes'))->assertOk()->assertSee('Lindenhaus');
        Volt::test('real-estate.taxes')->set('notice.prepayment', '1.500,50')->set('notice.prepayment_income', '-2.000')->call('save')->assertHasNoErrors()->assertSee('Vorauszahlungen');
        $this->assertSame([1500.5, -2000.0], [RealEstateTaxNotice::sole()->prepayment, RealEstateTaxNotice::sole()->prepayment_income]);
        $this->assertStringStartsWith('%PDF', (string) $this->get(route('real-estate.tax-pdf', [$realEstate, 2026]))->assertOk()->getContent());

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger)->get(route('real-estate.tax-pdf', [$realEstate, 2026]))->assertNotFound();
        $this->assertSame($household->id, $realEstate->household_id);
        $this->assertNotSame($user->id, $stranger->id);
    }

    public function test_an_invoice_with_tax_details_from_the_property_page(): void
    {
        [, $realEstate] = $this->property();
        Volt::test('real-estate.show', ['realEstate' => $realEstate->id])->set('tab', 'invoices')
            ->set('invoice.vendor', 'Küchenstudio')->set('invoice.amount', '9000')->set('invoice.paid_on', '2026-05-01')
            ->set('invoiceKind', 'kitchen')->assertSet('invoice.tax_treatment', 'asset')->assertSee('Nutzungsdauer')
            ->call('saveInvoice')->assertHasNoErrors();
        $this->assertSame(['asset', 10], [RealEstateInvoice::sole()->tax_treatment, RealEstateInvoice::sole()->useful_life]);
    }

    // ── API ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_the_app_reads_and_changes_everything(): void
    {
        [$user, $realEstate] = $this->property();
        $invoice = $this->invoice($realEstate, 1200, '2026-05-01');
        $unit = $realEstate->units()->create(['name' => 'EG', 'area' => 100]);
        $headers = $this->headersFor($user);
        $base = '/api/v1/real-estate/'.$realEstate->id.'/tax/2026';

        $this->getJson($base, $headers)->assertOk()->assertJsonPath('data.rental.maintenance', 1200)->assertJsonPath('data.lines.0.key', 'rent')->assertJsonPath('data.invoices.0.treatment', 'maintenance')->assertJsonPath('data.options.kinds.0.key', 'renovation');
        $this->putJson($base.'/entries', ['travel_km' => 100], $headers)->assertOk()->assertJsonPath('data.rental.other', 30);
        $this->putJson($base.'/entries', ['other_costs' => 5], $headers)->assertOk()->assertJsonPath('data.rental.other', 35);
        $this->getJson('/api/v1/real-estate/tax-kinds?kind=furniture&amount=100', $headers)->assertOk()->assertJsonPath('data.treatment', 'low_value');
        $this->putJson($base.'/invoices/'.$invoice->id, ['tax_treatment' => 'maintenance', 'spread_years' => 3, 'unit_id' => $unit->id], $headers)->assertOk()->assertJsonPath('data.rental.maintenance', 400);
        $this->putJson($base.'/invoices/'.$invoice->id, ['tax_treatment' => 'maintenance', 'unit_id' => 999999], $headers)->assertUnprocessable();
        $this->postJson($base.'/close', [], $headers)->assertOk()->assertJsonPath('data.closed_on', '2026-12-10');
        $this->putJson($base.'/units/'.$unit->id, ['kind' => 'free', 'months' => 6], $headers)->assertOk()->assertJsonPath('data.let_percent', 50)->assertJsonPath('data.units.0.use.kind', 'free');
        $this->assertNotEmpty($this->getJson($base, $headers)->json('data.changes'));
        $this->deleteJson($base.'/close', [], $headers)->assertOk()->assertJsonPath('data.closed_on', null);
        $this->putJson($base.'/profile', ['monument' => 'monument'], $headers)->assertUnprocessable();
        $this->putJson($base.'/profile', ['contract_on' => '2024-05-02', 'depreciation_rate' => 3], $headers)->assertOk()->assertJsonPath('data.profile.contract_on', '2024-05-02')->assertJsonPath('data.rental.depreciation_rate', 3);
        $this->assertStringStartsWith('%PDF', (string) $this->get($base.'/pdf', $headers)->assertOk()->getContent());
        $this->postJson('/api/v1/real-estate/'.$realEstate->id.'/tax/2027/close', [], $headers)->assertUnprocessable();

        $this->putJson('/api/v1/real-estate/taxes/2026', ['prepayment' => 500, 'notice_on' => '2026-12-01'], $headers)->assertOk()->assertJsonPath('data.prepayments.yearly', 2000)->assertJsonPath('data.assessment.matches', null);
        $this->getJson('/api/v1/real-estate/taxes/2026', $headers)->assertOk()->assertJsonPath('data.properties.0.name', 'Lindenhaus')->assertJsonPath('data.notice.prepayment', 500);
    }

    public function test_strangers_have_no_access(): void
    {
        [, $realEstate] = $this->property();
        [$stranger] = $this->memberWithHousehold();
        $headers = $this->headersFor($stranger);
        $base = '/api/v1/real-estate/'.$realEstate->id.'/tax/2026';

        $this->getJson($base, $headers)->assertNotFound();
        $this->putJson($base.'/profile', ['contract_on' => '2024-05-02'], $headers)->assertNotFound();
        $this->postJson($base.'/close', [], $headers)->assertNotFound();
        $this->getJson($base.'/pdf', $headers)->assertNotFound();
        $this->getJson('/api/v1/real-estate/taxes/2026', $headers)->assertOk()->assertJsonPath('data.properties', []);
    }
}
