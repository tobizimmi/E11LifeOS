<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BookkeepingEntry;
use App\Models\BusinessProfile;
use App\Models\Household;
use App\Models\RealEstate;
use App\Models\TaxReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Admin\HouseholdAdmin;
use App\Support\Tax\BusinessTax;
use App\Support\Tax\IncomeTax;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnResult;
use App\Support\Tax\TaxTips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class TaxReturnTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 10:00'));
    }

    private function booking(User $user, Household $household, float $amount, string $tax, ?float $relevant = null): Transaction
    {
        $account = BankAccount::firstWhere('user_id', $user->id) ?? BankAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);

        return Transaction::factory()->create(['bank_account_id' => $account->id, 'amount' => $amount, 'booked_on' => '2025-03-15', 'category' => 'other', 'tax_category' => $tax, 'tax_amount' => $relevant]);
    }

    /**
     * @param  array<string, mixed>  $entries
     * @param  array<string, mixed>  $person
     */
    private function prepared(User $user, Household $household, array $entries = [], array $person = [], int $year = 2025): TaxReturn
    {
        $return = TaxReturn::for($user, $household->id, $year);
        $return->update(['entries' => $entries, 'person' => $person]);

        return $return;
    }

    /**
     * @return array<string, mixed>
     */
    private function calculated(TaxReturn $return): array
    {
        return TaxReturnResult::calculate($return, TaxReturnData::for($return)->fields());
    }

    public function test_the_tariff_matches_the_official_values_and_has_no_jumps(): void
    {
        $this->assertSame(0.0, (float) IncomeTax::tax(12096, 2025));
        $this->assertSame(0.0, (float) IncomeTax::tax(12348, 2026));
        // § 32a EStG 2025: 40,000 € → 7,284 € single; splitting doubles the tax of half the income.
        $middle = (40000 - 17443) / 10000;
        $this->assertSame(floor((176.64 * $middle + 2397) * $middle + 1015.13), (float) IncomeTax::tax(40000, 2025));
        $this->assertSame(2 * (float) IncomeTax::tax(40000, 2025), (float) IncomeTax::tax(80000, 2025, true));

        foreach ([2024, 2025, 2026] as $year) {
            $before = 0.0;

            for ($income = 10000; $income <= 320000; $income += 100) {
                $tax = (float) IncomeTax::tax($income, $year);
                $this->assertGreaterThanOrEqual($before, $tax, "$year: $income");
                $this->assertLessThanOrEqual(47, $tax - $before, "$year: $income");
                $before = $tax;
            }
        }

        $this->assertSame(0.0, IncomeTax::soli(19950, 2025));
        $this->assertGreaterThan(0, IncomeTax::soli(21000, 2025));
        $this->assertLessThan(21000 * 0.055, IncomeTax::soli(21000, 2025));
    }

    public function test_bookings_properties_and_business_fill_the_return(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->booking($user, $household, -200, 'donations');
        $this->booking($user, $household, -3000, 'craftsman', 1800);
        $property = RealEstate::factory()->rental(1000)->create(['household_id' => $household->id, 'created_by' => $user->id, 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2020-01-01']);
        BusinessProfile::factory()->for($user)->for($household)->create();
        BookkeepingEntry::factory()->for($user)->for($household)->create(['kind' => BookkeepingEntry::INCOME, 'category' => 'revenue', 'amount' => 5000, 'booked_on' => '2025-05-01']);
        BookkeepingEntry::factory()->for($user)->for($household)->create(['amount' => 800, 'booked_on' => '2025-05-02']);

        $fields = TaxReturnData::for($this->prepared($user, $household))->fields();

        $this->assertEquals(200, $fields['sa.donations']['value']);
        $this->assertEquals(1800, $fields['haa.craft_labour']['value']);
        $this->assertEquals(3000, $fields['haa.craft_invoice']['value']);
        $this->assertEquals(12000, $fields['v.'.$property->id.'.rent']['value']);
        $this->assertGreaterThan(3000, $fields['v.'.$property->id.'.afa']['value']);
        $this->assertEquals(4200, $fields['g.profit']['value']);
        $this->assertFalse($fields['g.profit']['own']);
        $this->assertNotSame('', $fields['g.profit']['source']);
    }

    public function test_data_of_other_members_stays_out(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $this->booking($other, $household, -500, 'donations');
        RealEstate::factory()->rental()->create(['household_id' => $household->id, 'created_by' => $other->id, 'status' => 'done']);
        BusinessProfile::factory()->for($other)->for($household)->create();

        $data = TaxReturnData::for($this->prepared($user, $household));

        $this->assertNull($data->fields()['sa.donations']['auto']);
        $this->assertSame([], $data->properties);
        $this->assertNull($data->business);
    }

    public function test_the_result_adds_up_for_an_employee(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $result = $this->calculated($this->prepared($user, $household, [
            'n.gross' => 62000, 'n.wage_tax' => 11500, 'n.commute_days' => 180, 'n.commute_km' => 24,
            'vor.pension_employee' => 5766, 'vor.pension_employer' => 5766, 'vor.health' => 4900, 'vor.care' => 1300,
            'haa.craft_labour' => 1000,
        ]));

        // 180 days × (20 km × 0.30 € + 4 km × 0.38 €)
        $this->assertEquals(1353.6, $result['work']['a']['commute']);
        $this->assertTrue($result['complete']);
        $this->assertEqualsWithDelta(48840, $result['taxable'], 1);
        $this->assertEqualsWithDelta((float) IncomeTax::tax($result['taxable'], 2025) - 200, $result['due']['income_tax'], 0.01);
        $this->assertEqualsWithDelta(11500 - $result['due']['income_tax'], $result['refund'], 0.01);
        $this->assertSame([], $result['must_file']);
        $this->assertFalse($result['must_be_electronic']);
    }

    public function test_own_figures_replace_collected_ones_and_can_be_taken_back(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->booking($user, $household, -200, 'donations');
        $this->actingAs($user);

        $page = Volt::test('tax-return.index')->assertSet('year', 2025)
            ->call('setEntry', 'sa.donations', '1.250,50');
        $return = TaxReturn::sole();
        $this->assertSame(1250.5, (float) TaxReturnData::for($return)->fields()['sa.donations']['value']);

        $page->call('setEntry', 'sa.donations', 'viel')->assertHasErrors('entry.sa.donations')
            ->call('setEntry', 'sa.donations', '-5')->assertHasErrors('entry.sa.donations');
        $this->assertSame(1250.5, (float) TaxReturnData::for($return->fresh())->fields()['sa.donations']['value']);

        $page->call('setEntry', 'sa.donations', '');
        $this->assertEquals(200, TaxReturnData::for($return->fresh())->fields()['sa.donations']['value']);
        $page->call('setEntry', 'v.999.rent', '100')->assertStatus(404);
    }

    public function test_personal_data_is_encrypted_kept_for_the_next_year_and_not_exported_with_the_household(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('tax-return.index')->set('person.tax_id', '12')->call('savePerson')->assertHasErrors('person.tax_id')
            ->set('person.tax_id', '12345678901')->set('person.city', 'Köln')->call('savePerson')->assertHasNoErrors();

        $this->assertStringNotContainsString('12345678901', (string) DB::table('tax_returns')->value('person'));
        $this->assertSame('Köln', TaxReturn::for($user, $household->id, 2026)->personal('city'));
        $this->assertArrayNotHasKey('tax_returns', HouseholdAdmin::exportData($household)['tables']);
    }

    public function test_removing_a_child_moves_the_figures_of_the_later_ones(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $children = array_map(fn (string $name) => ['first' => $name, 'name' => 'Muster', 'birth' => '2019-02-01', 'id' => ''], ['Mia', 'Tom']);
        $return = $this->prepared($user, $household, ['kind.1.care' => 1000, 'kind.2.care' => 2000], ['children' => $children]);
        $this->actingAs($user);

        Volt::test('tax-return.index')->call('removeChild', 0)->assertHasNoErrors();

        $this->assertEquals(['kind.1.care' => 2000], $return->fresh()->entries);
        $this->assertSame(['Tom'], array_column($return->fresh()->children(), 'first'));
    }

    public function test_every_tab_opens_and_the_return_can_be_marked_as_filed(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        BusinessProfile::factory()->for($user)->for($household)->create();
        $this->prepared($user, $household, ['n.gross' => 50000, 'n.wage_tax' => 8000, 'g.profit' => 3000]);

        foreach (['form' => 'Bruttoarbeitslohn', 'result' => 'Zu versteuerndes Einkommen', 'tips' => 'Was ist neu', 'export' => 'elektronisch abgegeben'] as $tab => $text) {
            $this->get(route('tax-return.index', ['year' => 2025, 'tab' => $tab]))->assertOk()->assertSee($text);
        }

        Volt::test('tax-return.index')->call('toggleFiled');
        $this->assertNotNull(TaxReturn::sole()->filed_on);
    }

    public function test_pdfs_are_built_for_the_owner_only(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        BusinessProfile::factory()->for($user)->for($household)->create();
        $this->prepared($user, $household, ['n.gross' => 50000, 'n.wage_tax' => 8000], ['name' => 'Muster', 'children' => [['first' => 'Mia', 'name' => 'Muster', 'birth' => '2019-02-01', 'id' => '']]]);
        $this->prepared($user, $household, [], [], 2026);

        $this->get(route('tax-return.pdf', ['year' => 2025, 'kind' => 'overview']))->assertRedirect();
        $this->actingAs($user);

        foreach (['forms', 'overview', 'business'] as $kind) {
            $response = $this->get(route('tax-return.pdf', ['year' => 2025, 'kind' => $kind]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        }

        // The forms are only on board for 2025.
        $this->get(route('tax-return.pdf', ['year' => 2026, 'kind' => 'forms']))->assertNotFound();
        $this->actingAs($this->addMemberTo($household))->get(route('tax-return.pdf', ['year' => 2025, 'kind' => 'overview']))->assertNotFound();
    }

    public function test_the_legal_form_decides_where_the_business_is_declared(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $profile = BusinessProfile::factory()->for($user)->for($household)->create();
        BookkeepingEntry::factory()->for($user)->for($household)->create(['kind' => BookkeepingEntry::INCOME, 'category' => 'revenue', 'amount' => 34500, 'booked_on' => '2025-05-01']);
        $return = $this->prepared($user, $household);
        $profit = fn () => TaxReturnData::for($return->fresh())->fields()['g.profit']['value'] ?? null;

        $trade = BusinessTax::for($user, $household->id, 2025);
        $this->assertFalse($trade['separate']);
        $this->assertEquals(34500, $profit());
        // (34,500 − 24,500) × 3.5 % × 400 %
        $this->assertEquals(1400, $trade['trade_tax']['tax']);

        $this->actingAs($user);
        Volt::test('business.settings')->set('form.legal_form', 'freelance')->set('form.tax_mode', 'separate')->call('save')->assertHasNoErrors();
        $freelance = BusinessTax::for($user->fresh(), $household->id, 2025);
        $this->assertTrue($freelance['separate']);
        $this->assertEquals(0, $freelance['trade_tax']['tax']);
        $this->assertEquals(34500, $profit());

        $profile->refresh()->update(['legal_form' => 'partnership', 'tax_mode' => 'income', 'partner_share' => 40]);
        $this->assertTrue(BusinessTax::for($user->fresh(), $household->id, 2025)['separate']);
        $this->assertEquals(13800, $profit());

        $profile->update(['legal_form' => 'company']);
        $company = BusinessTax::for($user->fresh(), $household->id, 2025);
        $this->assertEquals(34500 * 0.15, $company['corporation_tax']);
        $this->assertNull($profit());

        Volt::test('business.settings')->set('form.legal_form', 'club')->call('save')->assertHasErrors('form.legal_form');
    }

    public function test_tips_react_to_the_figures(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $tips = function (array $entries) use ($user, $household): array {
            $return = $this->prepared($user, $household, ['n.gross' => 55000, 'n.wage_tax' => 9500] + $entries);
            $data = TaxReturnData::for($return);
            $fields = $data->fields();

            return array_column(TaxTips::for($return, $data, $fields, TaxReturnResult::calculate($return, $fields)), 'title');
        };

        $this->assertContains('Arbeitsweg eintragen', $tips([]));
        $this->assertNotContains('Arbeitsweg eintragen', $tips(['n.commute_days' => 200, 'n.commute_km' => 20]));
    }
}
