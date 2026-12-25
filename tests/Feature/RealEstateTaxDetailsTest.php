<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Models\RealEstateInvoice;
use App\Models\TaxReturn;
use App\Models\User;
use App\Support\RealEstate\AnnexV;
use App\Support\RealEstate\FifteenPercentLimit;
use App\Support\RealEstate\RealEstateTax;
use App\Support\RealEstate\TaxEntries;
use App\Support\Tax\TaxAssessment;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnPdf;
use App\Support\Tax\TaxReturnResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateTaxDetailsTest extends TestCase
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
     * A let house: 200,000 € without closing costs, a quarter of it land, so 150,000 € of building.
     *
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'usage' => 'rental', 'status' => 'purchased', 'purchase_price' => 200000, 'purchase_date' => '2024-01-10',
            'transfer_tax_rate' => 0, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1980, 'monthly_rent' => 1000, 'monthly_costs' => 0, 'tax_rate' => 40,
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function invoice(RealEstate $house, float $amount, string $date, array $with = []): RealEstateInvoice
    {
        return $house->invoices()->create($with + ['vendor' => 'Maler Müller', 'invoice_date' => $date, 'paid_on' => $date, 'amount' => $amount, 'labor_amount' => 0, 'tax_treatment' => 'maintenance']);
    }

    /**
     * @return array<string, mixed>
     */
    private function rental(RealEstate $house, int $year): array
    {
        return RealEstateTax::forYear($house->fresh(), $year)['rental'];
    }

    public function test_things_are_depreciated_on_their_own(): void
    {
        $house = $this->house();
        $invoice = $this->invoice($house, 6000, '2025-07-03');
        $kitchen = $house->assets()->create(['label' => 'Einbauküche', 'acquired_on' => '2025-07-03', 'cost' => 6000, 'useful_years' => 10, 'invoice_id' => $invoice->id]);
        $this->assertSame([300.0, 600.0, 300.0, 0.0], array_map($kitchen->depreciationIn(...), [2025, 2026, 2035, 2036]));
        $this->assertSame([300.0, 0.0], [$this->rental($house, 2025)['items'], $this->rental($house, 2025)['maintenance']]); // Not deducted twice.

        $kitchen->update(['ends_on' => '2027-03-01']);
        $this->assertSame([5100.0, 0.0], [$kitchen->depreciationIn(2027), $kitchen->depreciationIn(2028)]);

        $limit = new RealEstateAsset(['label' => 'Herd', 'acquired_on' => '2025-12-01', 'cost' => 952]);
        $this->assertSame([952.0, 0.0], [$limit->depreciationIn(2025), $limit->depreciationIn(2026)]);
        $this->assertFalse((new RealEstateAsset(['cost' => 953]))->isLowValue());

        $monument = new RealEstateAsset(['kind' => 'monument', 'label' => 'Dach', 'acquired_on' => '2025-05-01', 'cost' => 10000]);
        $this->assertSame([900.0, 900.0, 700.0, 700.0, 0.0], array_map($monument->depreciationIn(...), [2025, 2032, 2033, 2036, 2037]));
        $this->assertSame(10000.0, array_sum(array_map($monument->depreciationIn(...), range(2025, 2040))));
    }

    public function test_the_building_is_depreciated_by_the_chosen_method(): void
    {
        $this->assertSame([3000.0, 3000.0], [$this->rental($house = $this->house(), 2024)['depreciation'], $this->rental($house, 2026)['depreciation']]);

        $new = $this->house(['construction_year' => 2024, 'depreciation_method' => 'degressive', 'purchase_date' => '2024-07-01']);
        $this->assertSame([3750.0, 7312.5], [$this->rental($new, 2024)['depreciation'], $this->rental($new, 2025)['depreciation']]); // 5 % of 150,000 for half a year, then of the rest.

        $this->assertSame(6000.0, $this->rental($this->house(['depreciation_method' => 'own', 'depreciation_rate' => 4]), 2025)['depreciation']);

        $special = $this->house(['special_depreciation_base' => 100000]);
        $this->assertSame([5000.0, 5000.0, 0.0], [$this->rental($special, 2024)['special'], $this->rental($special, 2027)['special'], $this->rental($special, 2028)['special']]);
    }

    public function test_maintenance_can_be_spread_over_years(): void
    {
        $house = $this->house();
        $this->invoice($house, 10000, '2025-03-01', ['spread_years' => 4]);
        $this->invoice($house, 500, '2026-03-01');

        $first = $this->rental($house, 2025);
        $this->assertSame([0.0, 2500.0, 10000.0], [$first['maintenance'], $first['spread'][0], $first['spread_total']]);
        $next = $this->rental($house, 2026);
        $this->assertSame([500.0, 0.0, 2500.0], [$next['maintenance'], $next['spread'][0], $next['spread'][1]]);
        $this->assertSame([2500.0, 0.0], [array_sum($this->rental($house, 2028)['spread']), array_sum($this->rental($house, 2029)['spread'])]);
    }

    public function test_the_fifteen_percent_limit_counts_net_amounts_within_three_years(): void
    {
        $house = $this->house();
        $this->invoice($house, 11900, '2025-02-01');
        $this->invoice($house, 10700, '2026-02-01', ['net_amount' => 10000]);
        $this->invoice($house, 50000, '2027-01-11'); // The day after the three years.
        $house->budgetItems()->create(['title' => 'Bad', 'phase' => 'renovation', 'planned_amount' => 5950, 'status' => 'planned', 'position' => 1]);

        $limit = FifteenPercentLimit::of($house->fresh());
        $this->assertSame([22500.0, 20000.0, 2500.0, '2027-01-10', false, 5000.0, true], [$limit['limit'], $limit['used'], $limit['left'], $limit['ends_on']->toDateString(), $limit['over'], $limit['planned'], $limit['over_with_plan']]);
        $this->assertSame([true, false], array_column($limit['invoices'], 'assumed'));

        // Over the limit: added to the building, but only from the year of each invoice.
        $this->invoice($house, 5950, '2026-05-01');
        $this->assertTrue(FifteenPercentLimit::of($house->fresh())['over']);
        $this->assertSame([150000.0, 161900.0, 178550.0], array_map(fn (int $year): float => $this->rental($house, $year)['depreciation_base'], [2024, 2025, 2026]));
        $this->assertNull(FifteenPercentLimit::of($this->house(['usage' => 'owner'])));
    }

    public function test_own_figures_and_a_low_rent_change_the_result(): void
    {
        $house = $this->house(['purchase_date' => '2020-01-01']);
        $before = $this->rental($house, 2025)['result']; // 12,000 rent, 3,000 depreciation
        $this->assertSame(9000.0, $before);

        foreach (['garages' => '600', 'utilities_settled' => '-100', 'trips_km' => '1.000', 'financing' => '200,50'] as $key => $value) {
            $this->assertTrue(TaxEntries::set($house, 2025, $key, $value));
        }
        $this->assertFalse(TaxEntries::set($house, 2025, 'garages', '-5'));
        $this->assertSame(9000.0 + 600 - 100 - 300 - 200.5, $this->rental($house, 2025)['result']);
        $this->assertSame(9000.0, $this->rental($house, 2026)['result']);

        TaxEntries::set($house, 2026, 'rent_ratio', '40');
        $this->assertSame([60.0, 12000 - 3000 * 0.4], [$this->rental($house, 2026)['cut'], $this->rental($house, 2026)['result']]);
        TaxEntries::set($house, 2026, 'rent_ratio', '60');
        $this->assertStringContainsString('66 %', RealEstateTax::forYear($house->fresh(), 2026)['warnings'][0]);
        TaxEntries::set($house, 2026, 'rent_ratio', '');
        $this->assertSame([], TaxEntries::of($house->fresh(), 2026));
    }

    public function test_annex_v_property_page_and_tax_return_agree(): void
    {
        $house = $this->house(['purchase_date' => '2020-01-01']);
        $house->assets()->create(['label' => 'Küche', 'acquired_on' => '2025-01-01', 'cost' => 5000, 'useful_years' => 10]);
        $this->invoice($house, 3000, '2025-04-01', ['spread_years' => 3]);
        $house->costs()->create(['type' => 'management', 'label' => 'Verwaltung', 'amount' => 20, 'frequency' => 'monthly', 'starts_on' => '2025-01-01']);
        foreach (['grants' => '400', 'other' => '80', 'annuities' => '30'] as $key => $value) {
            TaxEntries::set($house, 2025, $key, $value);
        }

        $return = TaxReturn::for($this->user, $this->household->id, 2025);
        $data = TaxReturnData::for($return);
        $fields = $data->fields();
        $result = TaxReturnResult::calculate($return, $fields);
        $rental = $this->rental($house, 2025);
        $this->assertSame($rental['result'], $result['rental'][$house->id]['result']);
        $this->assertSame(['60', '1000.0', '45', '500.0'], [$fields['v.'.$house->id.'.spread_0']['line'], (string) $fields['v.'.$house->id.'.spread_0']['value'].'.0', $fields['v.'.$house->id.'.afa_items']['line'], (string) $fields['v.'.$house->id.'.afa_items']['value'].'.0']);
        $this->assertSame(['rent', 'grants', 'afa', 'afa_items', 'annuities', 'spread_total', 'spread_0', 'unshared', 'other'], array_column(AnnexV::filled($house->fresh(), 2025, $rental), 'key'));

        // Every line has its place on the official form.
        $places = collect(json_decode((string) file_get_contents(resource_path('tax-forms/2025/fields.json')), true)['v'])->collapse()->keys()->all();
        $this->assertSame([], array_diff(array_keys(AnnexV::lines(2025)), $places));
        $this->assertTrue(TaxReturnPdf::hasForms(2025));
        $this->actingAs($this->user)->get(route('tax-return.pdf', ['year' => 2025, 'kind' => 'forms']))->assertOk();
    }

    public function test_the_page_shows_and_changes_the_tax_details(): void
    {
        $house = $this->house();
        $this->actingAs($this->user)->get(route('real-estate.show', ['realEstate' => $house->id, 'tab' => 'tax', 'year' => 2025]))->assertOk()->assertSee('Anlage V Zeile für Zeile')->assertSee('15-%-Grenze')->assertSee('Die nächsten zehn Jahre');

        $page = Volt::test('real-estate.tax', ['realEstateId' => $house->id])->set('year', 2025)
            ->call('setEntry', 'garages', 'abc')->assertHasErrors('entry.garages')
            ->call('newAsset')->set('asset.label', 'Einbauküche')->set('asset.acquired_on', '2025-01-05')->set('asset.cost', '6.000,00')->call('saveAsset')->assertHasNoErrors()->assertSee('600,00');
        $page->set('depreciation.depreciation_method', 'own')->call('saveDepreciation')->assertHasErrors('depreciation.depreciation_rate')
            ->set('depreciation.depreciation_rate', '3,5')->call('saveDepreciation')->assertHasNoErrors();
        $this->assertSame(3.5, $house->fresh()->depreciation_rate);

        $forecast = RealEstateTax::forecast($house->fresh());
        $this->assertSame([2026, 2035, 10], [$forecast[0]['year'], $forecast[9]['year'], count($forecast)]);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('real-estate.tax', ['realEstateId' => $house->id])->assertStatus(404);
    }

    public function test_the_notice_is_compared_and_the_deadline_worked_out(): void
    {
        // Friday 8 May 2026 + 4 days = Tuesday 12 May, one month later Friday 12 June.
        $this->assertSame('2026-06-12', TaxAssessment::deadline(Carbon::parse('2026-05-08'))->toDateString());
        // The fourth day is a Saturday: Monday counts, 15 June + 1 month.
        $this->assertSame('2026-07-15', TaxAssessment::deadline(Carbon::parse('2026-06-09'))->toDateString());
        $this->assertSame('2025-01-06', TaxAssessment::deadline(Carbon::parse('2024-12-01'))->toDateString()); // Third day for older notices, then a Saturday.

        $this->house(['purchase_date' => '2020-01-01']);
        $this->actingAs($this->user);
        $id = RealEstate::sole()->id;
        $page = Volt::test('tax-return.index')->set('year', 2025)->set('tab', 'notice')->assertSee('Vermietung:')
            ->call('setNotice', 'rental.'.$id, '10.500')->call('setNotice', 'notice_on', '2026-06-09')->assertSee('15.07.2026')->assertSee('zu deinem Nachteil')
            ->call('setNotice', 'taxable', 'viel')->assertHasErrors('notice.taxable')->call('setNotice', 'notice_on', '2027-01-01')->assertHasErrors('notice.notice_on');
        $page->call('remindOfObjection')->call('remindOfObjection');
        $task = Item::where('type', Item::TYPE_TODO)->sole();
        $this->assertSame(['2026-07-10', true], [$task->dueDate(), $task->isPrivate()]);
    }

    public function test_the_day_of_the_work_and_the_kind_of_cost_decide_about_the_limit(): void
    {
        $house = $this->house();
        $this->invoice($house, 11900, '2027-03-01', ['work_done_on' => '2026-12-20']); // Billed late.
        $this->invoice($house, 11900, '2026-03-01', ['tax_treatment' => 'running']);
        $this->invoice($house, 11900, '2026-03-01', ['tax_treatment' => 'acquisition']);
        $this->invoice($house, 5950, '2026-03-01', ['tax_treatment' => 'improvement']);

        $this->assertSame([15000.0, false], [FifteenPercentLimit::of($house->fresh())['used'], FifteenPercentLimit::of($house->fresh())['over']]);
        $rental = $this->rental($house, 2026);
        $this->assertSame([167850.0, 11900.0], [$rental['depreciation_base'], $rental['maintenance']]);
    }

    public function test_only_the_kitchen_is_taken_out_of_an_invoice_or_the_purchase_price(): void
    {
        $house = $this->house();
        $invoice = $this->invoice($house, 10000, '2025-07-03');
        $house->assets()->create(['label' => 'Einbauküche', 'acquired_on' => '2025-07-03', 'cost' => 6000, 'useful_years' => 10, 'invoice_id' => $invoice->id]);
        $this->assertSame([4000.0, 300.0], [$this->rental($house, 2025)['maintenance'], $this->rental($house, 2025)['items']]);
        $this->assertSame(10000.0, $invoice->fresh()->amount);

        $house->assets()->create(['label' => 'Küche laut Kaufvertrag', 'acquired_on' => '2024-01-10', 'cost' => 8000, 'useful_years' => 10, 'in_purchase_price' => true]);
        $this->assertSame([144000.0, 1100.0], [$this->rental($house, 2025)['depreciation_base'], $this->rental($house, 2025)['items']]);
    }

    public function test_a_filed_year_shows_later_changes(): void
    {
        $house = $this->house(['purchase_date' => '2020-01-01']);
        $this->actingAs($this->user);
        $page = Volt::test('real-estate.tax', ['realEstateId' => $house->id])->set('year', 2025)->assertSee('Abgegeben?')->call('keepYear')->assertSee('Wie abgegeben am 15.06.2026');
        $this->invoice($house, 500, '2025-03-01');
        $page->call('$refresh')->assertSee('Seit der Abgabe am 15.06.2026 geändert')->assertSee('0 € → 500 €', false);
        $page->call('keepYear')->assertSee('Wie abgegeben')->call('releaseYear')->assertSee('Abgegeben?');
        $page->set('year', 2027)->call('keepYear')->assertStatus(422);
    }

    public function test_the_app_gets_the_same_figures(): void
    {
        $house = $this->house();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
        $url = '/api/v1/real-estate/'.$house->id.'/tax';

        $this->getJson($url.'?year=2025')->assertOk()->assertJsonPath('data.rental.result', 9000)->assertJsonPath('data.lines.0.line', '15')->assertJsonCount(10, 'data.forecast');
        $asset = $this->postJson($url.'/assets?year=2025', ['kind' => 'item', 'label' => 'Küche', 'acquired_on' => '2025-01-01', 'cost' => 6000, 'useful_years' => 10])->assertCreated()->assertJsonPath('data.assets.0.amount', 600)->json('data.assets.0.id');
        $this->putJson($url.'/entries?year=2025', ['key' => 'garages', 'value' => '600'])->assertOk()->assertJsonPath('data.rental.result', 9000);
        $this->putJson($url.'/depreciation?year=2025', ['depreciation_method' => 'own'])->assertStatus(422);
        $this->putJson($url.'/depreciation?year=2025', ['depreciation_method' => 'own', 'depreciation_rate' => 4])->assertOk()->assertJsonPath('data.depreciation.rate', 4);
        $this->postJson($url.'/filed?year=2025')->assertOk()->assertJsonPath('data.filed.changes', []);
        $this->deleteJson($url.'/filed?year=2025')->assertOk()->assertJsonPath('data.filed', null);
        $this->deleteJson($url.'/assets/'.$asset)->assertOk();
        $this->getJson('/api/v1/tax-return?year=2025')->assertOk()->assertJsonPath('data.notice.checked', 0);
        $this->putJson('/api/v1/tax-return/2025/notice', ['key' => 'income_tax', 'value' => '1200'])->assertOk()->assertJsonPath('data.notice.checked', 1);

        $foreign = RealEstate::factory()->create();
        $this->getJson('/api/v1/real-estate/'.$foreign->id.'/tax')->assertNotFound();
    }
}
