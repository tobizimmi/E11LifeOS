<?php

namespace Tests\Feature;

use App\Models\RealEstate;
use App\Models\RealEstateDepositSettlement;
use App\Models\RealEstateRentChange;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Models\RealEstateUtilityStatement;
use App\Models\User;
use App\Support\RealEstate\LeaseTexts;
use App\Support\RealEstate\RealEstateLink;
use App\Support\RealEstate\RentalAccounting;
use App\Support\RealEstate\RentHistory;
use App\Support\RealEstate\RentIncrease;
use App\Support\RealEstate\Tenancy;
use App\Support\RealEstate\Units;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateTenancyTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00'));
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @param  array<string, mixed>  $property
     * @return array{0: User, 1: RealEstate, 2: RealEstateTenant}
     */
    private function tenancy(array $tenant = [], array $property = []): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $realEstate = RealEstate::factory()->rental()->for($household)->create($property + ['created_by' => $user->id, 'name' => 'Lindenhaus', 'state' => 'NW', 'living_area' => 200, 'landlord_name' => 'Alex Muster']);
        $model = RealEstateTenant::factory()->create($tenant + ['real_estate_id' => $realEstate->id, 'name' => 'Kim Beispiel', 'unit' => 'EG links', 'area' => 70, 'move_in_on' => '2021-01-01', 'cold_rent' => 500, 'utilities_advance' => 150, 'deposit' => 1500, 'rent_adjustment' => 'none', 'notice_months' => 3]);
        $this->actingAs($user);

        return [$user, $realEstate, $model];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function change(RealEstateTenant $tenant, array $change): RealEstateRentChange
    {
        return RentHistory::add($tenant, $change + ['kind' => 'agreement', 'status' => 'accepted']);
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

    public function test_a_flat_is_created_from_its_name_and_both_stay_together(): void
    {
        [, $realEstate, $tenant] = $this->tenancy();
        $unit = RealEstateUnit::sole();
        $this->assertSame([$unit->id, 'EG links', 70.0], [$tenant->unit_id, $unit->name, $unit->area]);

        // The same flat in another spelling is no second one.
        $next = RealEstateTenant::factory()->create(['real_estate_id' => $realEstate->id, 'unit' => 'eg LINKS', 'move_in_on' => '2027-02-01']);
        $this->assertSame($unit->id, $next->unit_id);

        $unit->update(['name' => 'Erdgeschoss']);
        $this->assertSame('Erdgeschoss', $tenant->refresh()->unit);
    }

    public function test_the_overview_shows_who_lives_where_and_what_is_empty(): void
    {
        [, $realEstate, $tenant] = $this->tenancy();
        $tenant->update(['move_out_on' => '2026-11-30']);
        RealEstateTenant::factory()->create(['real_estate_id' => $realEstate->id, 'unit' => 'EG links', 'name' => 'Neu', 'move_in_on' => '2027-02-01']);
        RealEstateTenant::factory()->create(['real_estate_id' => $realEstate->id, 'unit' => '1. OG', 'name' => 'Oben', 'area' => 80, 'move_in_on' => '2024-01-01', 'cold_rent' => 880]);
        $realEstate->units()->create(['name' => 'Dachgeschoss', 'kind' => 'own']);

        $overview = Units::overview($realEstate);
        $rows = collect($overview['units'])->keyBy(fn (array $row) => $row['unit']->name);
        $this->assertSame(['vacant', '2026-12-01', 'Neu'], [$rows['EG links']['status'], $rows['EG links']['vacant_since']->toDateString(), $rows['EG links']['next']->name]);
        $this->assertSame(['let', 880.0, 11.0], [$rows['1. OG']['status'], $rows['1. OG']['rent'], $rows['1. OG']['per_area']]);
        $this->assertSame('own', $rows['Dachgeschoss']['status']);
        $this->assertSame([1, 2, 880.0], [$overview['vacant'], $overview['lettable'], $overview['rent']]);
    }

    public function test_past_months_keep_their_rent_and_new_rents_start_on_their_day(): void
    {
        [, $realEstate, $tenant] = $this->tenancy(['move_in_on' => '2025-01-01']);
        $this->change($tenant, ['effective_on' => '2026-06-01', 'new_cold_rent' => 550]);
        $this->change($tenant, ['effective_on' => '2027-01-01', 'kind' => 'advance', 'new_advance' => 180]);

        $months = RentalAccounting::rentOverview($realEstate, 2026)['tenants'][0]['months'];
        $this->assertSame([650.0, 700.0], [$months[5]['expected'], $months[6]['expected']]);
        $this->assertSame([550.0, 150.0], [$tenant->refresh()->cold_rent, $tenant->utilities_advance]);

        // A new advance payment leaves a cold rent alone that was corrected later.
        $tenant->update(['cold_rent' => 560]);
        $tenant->refresh();
        $this->assertSame(['cold' => 500.0, 'advance' => 150.0], $tenant->rentOn(Carbon::parse('2026-05-01')));
        $this->assertSame(['cold' => 560.0, 'advance' => 180.0], $tenant->rentOn(Carbon::parse('2027-01-01')));

        $this->travelTo(Carbon::parse('2027-01-01 01:00'));
        $this->artisan('real-estate:apply-rents')->assertSuccessful();
        $this->assertSame([560.0, 180.0], [$tenant->refresh()->cold_rent, $tenant->utilities_advance]);
    }

    public function test_taking_back_the_only_change_restores_the_old_rent(): void
    {
        [, , $tenant] = $this->tenancy(['last_rent_change_on' => '2023-01-01']);
        $change = RentIncrease::save($tenant, ['kind' => 'agreement', 'declared_on' => '2026-10-01', 'effective_on' => '2026-11-01', 'cold_rent' => 600]);
        $this->assertSame(600.0, $tenant->refresh()->cold_rent);

        RentHistory::remove($change);
        $tenant->refresh();
        $this->assertSame([500.0, '2023-01-01'], [$tenant->cold_rent, $tenant->last_rent_change_on->toDateString()]);
    }

    public function test_an_increase_to_the_local_rent_respects_the_cap_and_waits_for_consent(): void
    {
        [, $realEstate, $tenant] = $this->tenancy();
        $input = ['kind' => 'comparison', 'declared_on' => '2026-12-15', 'local_rent' => 10];

        // 70 m² × 10 € = 700 €, but at most 20 % more than three years ago.
        $result = RentIncrease::calculate($tenant, $input);
        $this->assertSame([600.0, '2027-03-01', '2027-02-28', '2027-05-31', true], [$result['new'], $result['effective_on']->toDateString(), $result['consent_until']->toDateString(), $result['lawsuit_until']->toDateString(), $result['allowed']]);
        $this->assertSame(560.0, RentIncrease::calculate($tenant, ['local_rent' => 8] + $input)['new']);
        $realEstate->update(['tight_market' => true]);
        $this->assertSame(575.0, RentIncrease::calculate($tenant->refresh(), $input)['new']);

        $change = RentIncrease::save($tenant, $input);
        $this->assertSame('requested', $change->status);
        $this->assertSame(500.0, $tenant->refresh()->agreedRent()['cold']);
        RentIncrease::answer($change, true, 550.0);
        $this->assertSame(550.0, $tenant->refresh()->agreedRent()['cold']);
        $this->assertSame(500.0, $tenant->cold_rent);
    }

    public function test_the_waiting_times_between_two_increases_are_kept(): void
    {
        [, , $tenant] = $this->tenancy();
        $this->change($tenant, ['effective_on' => '2026-02-01', 'new_cold_rent' => 520]);
        $tenant->refresh();

        $early = RentIncrease::calculate($tenant, ['kind' => 'comparison', 'declared_on' => '2027-01-31', 'local_rent' => 10]);
        $this->assertFalse($early['allowed']);
        $this->assertStringContainsString('01.02.2027', $early['problems'][0]);

        // Fifteen months without a change: not before May.
        $later = RentIncrease::calculate($tenant, ['kind' => 'comparison', 'declared_on' => '2027-02-01', 'local_rent' => 10]);
        $this->assertTrue($later['allowed']);
        $this->assertSame(['2027-05-01', 600.0], [$later['effective_on']->toDateString(), $later['new']]);

        // Not with an index or graduated rent.
        foreach (['index', 'graduated'] as $adjustment) {
            $tenant->rent_adjustment = $adjustment;
            $this->assertFalse(RentIncrease::calculate($tenant, ['kind' => 'comparison', 'declared_on' => '2027-02-01', 'local_rent' => 10])['allowed']);
        }
    }

    public function test_an_increase_after_a_modernisation(): void
    {
        [, , $tenant] = $this->tenancy(['cold_rent' => 560]);
        $input = ['kind' => 'modernisation', 'declared_on' => '2026-12-15', 'costs' => 20000, 'maintenance' => 5000, 'announced' => true];

        // 15,000 € × 8 % / 12 = 100 € a month; the rent is 8 € per m², so the limit is 210 €.
        $result = RentIncrease::calculate($tenant, $input);
        $this->assertSame([660.0, '2027-03-01'], [$result['new'], $result['effective_on']->toDateString()]);
        $this->assertSame('2027-09-01', RentIncrease::calculate($tenant, ['announced' => false] + $input)['effective_on']->toDateString());
        $this->assertSame(770.0, RentIncrease::calculate($tenant, ['costs' => 90000] + $input)['new']);

        // Whole house: 70 of 200 m².
        $this->assertSame(595.0, RentIncrease::calculate($tenant, ['whole_house' => true] + $input)['new']);

        // Below 7 € per m² only 2 € per m² are possible.
        $tenant->cold_rent = 420;
        $this->assertSame(560.0, RentIncrease::calculate($tenant, ['costs' => 90000] + $input)['new']);
        $tenant->cold_rent = 560;

        // Simplified: 30 % off, at most 10,000 € per flat, then five years of rest.
        $simple = ['simplified' => true, 'costs' => 9000] + $input;
        $this->assertSame(602.0, RentIncrease::calculate($tenant, $simple)['new']);
        $this->assertFalse(RentIncrease::calculate($tenant, ['costs' => 10001] + $simple)['allowed']);
        RentIncrease::save($tenant, $simple);
        $this->assertFalse(RentIncrease::calculate($tenant->refresh(), ['declared_on' => '2028-01-10'] + $input)['allowed']);

        // It comes on top of the cap for the local rent.
        $comparison = RentIncrease::calculate($tenant, ['kind' => 'comparison', 'declared_on' => '2027-04-10', 'local_rent' => 20]);
        $this->assertSame(714.0, $comparison['new']);
    }

    public function test_graduated_rents_need_a_year_between_the_steps_and_appear_in_the_lease(): void
    {
        [, , $tenant] = $this->tenancy(['rent_adjustment' => 'graduated', 'move_in_on' => '2027-01-01']);
        $step = fn (string $date, int $rent) => ['kind' => 'graduated', 'declared_on' => '2026-12-10', 'effective_on' => $date, 'cold_rent' => $rent];
        $this->assertFalse(RentIncrease::calculate($tenant, $step('2027-12-01', 520))['allowed']);
        RentIncrease::save($tenant, $step('2028-01-01', 520));
        $tenant->refresh();
        $this->assertFalse(RentIncrease::calculate($tenant, $step('2028-06-01', 540))['allowed']);
        RentIncrease::save($tenant, $step('2029-01-01', 540));

        $html = LeaseTexts::html('{mietanpassung} {miete}', $tenant->refresh());
        $this->assertStringContainsString('ab 01.01.2028 auf 520,00 € · ab 01.01.2029 auf 540,00 €', $html);
        $this->assertStringContainsString('500,00 €', $html);
    }

    public function test_the_end_after_a_notice(): void
    {
        [, , $tenant] = $this->tenancy(['move_in_on' => '2018-01-01']);
        $end = fn (string $date, string $by = 'tenant') => Tenancy::noticeEnd($tenant, Carbon::parse($date), $by)->toDateString();

        // Third working day of January 2027: New Year's Day is a holiday, the 3rd a Sunday.
        $this->assertSame('2027-01-05', Tenancy::thirdWorkingDay(Carbon::parse('2027-01-15'), 'NW')->toDateString());
        $this->assertSame('2027-03-31', $end('2027-01-05'));
        $this->assertSame('2027-04-30', $end('2027-01-06'));
        $this->assertSame('2027-09-30', $end('2027-01-05', 'landlord'));
        $tenant->move_in_on = Carbon::parse('2021-01-01');
        $this->assertSame('2027-06-30', $end('2027-01-05', 'landlord'));

        // A shorter period can be agreed for the tenant, a longer one does not count.
        $tenant->notice_months = 1;
        $this->assertSame('2027-01-31', $end('2027-01-05'));
        $tenant->notice_months = 6;
        $this->assertSame('2027-03-31', $end('2027-01-05'));
        $tenant->lease_end_on = Carbon::parse('2028-12-31');
        $this->assertSame('2028-12-31', $end('2027-01-05'));
    }

    public function test_the_file_leads_from_the_notice_to_the_settled_deposit(): void
    {
        [$user, $realEstate, $tenant] = $this->tenancy();

        Volt::test('real-estate.tenant', ['tenant' => $tenant->id])
            ->call('newNotice')->set('notice.received_on', '2026-12-03')->assertSee('28.02.2027')->call('saveNotice')->assertHasNoErrors()
            ->assertSee(__('Until the flat is let again'))
            ->call('editDeposit')->assertSet('deposit.deposit', '1500')
            ->call('addDeduction', 'Türblatt', '120,50')->set('deposit.interest', '12,30')->set('deposit.retained', '200')->set('deposit.paid_out_on', '2027-03-10')
            ->call('saveDeposit')->assertHasNoErrors()
            ->assertSee('1.191,80 €');

        $tenant->refresh();
        $this->assertSame(['2027-02-28', 'tenant'], [$tenant->move_out_on->toDateString(), $tenant->notice_by]);
        $this->assertSame(1191.80, RealEstateDepositSettlement::sole()->payout());
        $steps = collect(Tenancy::checklist($tenant))->pluck('done', 'key');
        $this->assertTrue($steps['deposit']);
        $this->assertFalse($steps['handover']);
        $this->assertContains('2027-02-28', array_column(RealEstateLink::events($user, $realEstate->household_id, today(), today()->addYear()), 'date'));

        foreach (['real-estate.deposit-pdf', 'real-estate.notice-pdf', 'real-estate.housing-confirmation', 'real-estate.lease'] as $route) {
            $this->get(route($route, $tenant))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        Volt::test('real-estate.tenant', ['tenant' => $tenant->id])->call('withdrawNotice');
        $this->assertNull($tenant->refresh()->move_out_on);
    }

    public function test_the_rent_is_raised_on_the_page_and_the_letter_is_ready(): void
    {
        [, , $tenant] = $this->tenancy();

        $page = Volt::test('real-estate.tenant', ['tenant' => $tenant->id])
            ->call('newIncrease')->call('saveIncrease')->assertHasErrors('increase')
            ->set('increase.local_rent', '9,50')->set('increase.reason_text', 'Mietspiegel 2026')->assertSee('600,00 €')
            ->call('saveIncrease')->assertHasNoErrors();
        $change = RealEstateRentChange::sole();
        $this->get(route('real-estate.rent-change-pdf', $change))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $page->call('answer', $change->id, true)->assertSee(__('Rent so far'));
        $this->assertSame('accepted', $change->refresh()->status);
    }

    public function test_signed_leases_keep_their_text(): void
    {
        [, $realEstate, $tenant] = $this->tenancy();
        $this->assertStringContainsString('„EG links“', LeaseTexts::html(LeaseTexts::defaultClauses()[0]['body'], $tenant));

        Volt::test('real-estate.lease-texts', ['realEstateId' => $realEstate->id])
            ->set('texts.clauses.7.body', 'Haustiere: {mieter} <b>fragt</b> vorher.')->call('add', 'annexes', 'house_rules')->call('save')->assertHasNoErrors();
        $this->assertCount(11, LeaseTexts::for($realEstate)['clauses']);
        $this->assertSame('Hausordnung', LeaseTexts::for($realEstate)['annexes'][0]['title']);
        $this->assertSame([], LeaseTexts::forTenant($tenant->refresh())['annexes']);
        // MySQL gives the keys of stored JSON back in its own order.
        $this->assertEquals(LeaseTexts::defaultClauses(), LeaseTexts::forTenant($tenant)['clauses']);

        $new = RealEstateTenant::factory()->create(['real_estate_id' => $realEstate->id, 'name' => 'Neu & Co', 'move_in_on' => '2027-03-01']);
        $this->assertStringContainsString('Haustiere: Neu &amp; Co &lt;b&gt;fragt&lt;/b&gt; vorher.', LeaseTexts::html(LeaseTexts::forTenant($new)['clauses'][7]['body'], $new));
        $this->get(route('real-estate.lease', $new))->assertOk();

        // Only an annex: the built-in clauses stay built in.
        LeaseTexts::save($realEstate, ['clauses' => LeaseTexts::defaultClauses(), 'annexes' => [['title' => 'A', 'body' => 'B']]]);
        $this->assertSame(1, $realEstate->leaseTexts()->count());
    }

    public function test_co_owners_share_the_rent_and_are_the_landlords(): void
    {
        [, $realEstate, $tenant] = $this->tenancy();
        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => '2026-12-01', 'amount' => 900, 'paid_on' => '2026-12-02']);

        Volt::test('real-estate.units', ['realEstateId' => $realEstate->id])
            ->call('editOwners')->set('owners.0', ['name' => 'Alex Muster', 'address' => '', 'share' => '66,667'])->set('owners.1', ['name' => 'Sam Muster', 'address' => '', 'share' => '30'])
            ->call('saveOwners')->assertHasErrors('owners')
            ->set('owners.1.share', '33,333')->call('saveOwners')->assertHasNoErrors()
            ->assertSee('600,00 €')->assertSee('300,00 €');
        $this->assertSame('Alex Muster und Sam Muster', $realEstate->refresh()->landlordNames());
    }

    public function test_a_sent_statement_keeps_its_numbers_when_flats_are_added(): void
    {
        [, $realEstate, $tenant] = $this->tenancy(property: ['living_area' => null]);
        $statement = RealEstateUtilityStatement::create(['real_estate_id' => $realEstate->id, 'year' => 2025, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'costs' => [['type' => 'other', 'label' => 'Müll', 'amount' => 300, 'key' => 'units']], 'sent_on' => '2026-05-01']);
        $realEstate->units()->create(['name' => '1. OG', 'area' => 70]);
        $costs = fn () => RentalAccounting::utilityStatement($statement->fresh())['tenants'][0]['costs'];
        $this->assertSame(300.0, $costs());
        $statement->update(['sent_on' => null]);
        $this->assertSame(150.0, $costs());
    }

    public function test_the_app_can_do_everything_and_others_see_nothing(): void
    {
        [$user, $realEstate, $tenant] = $this->tenancy();
        $base = "/api/v1/real-estate/{$realEstate->id}";
        $file = "{$base}/tenants/{$tenant->id}";
        $headers = $this->headersFor($user);

        $unit = $this->postJson("{$base}/units", ['name' => '1. OG', 'kind' => 'flat', 'area' => 80], $headers)->assertCreated()->assertJsonCount(2, 'data.units')->json('data.units.1.id');
        $this->postJson("{$base}/units", ['name' => '1. OG', 'kind' => 'flat'], $headers)->assertStatus(422);
        $this->putJson("{$base}/units/{$unit}", ['name' => 'Oben', 'kind' => 'flat', 'area' => 80, 'target_rent' => 900], $headers)->assertOk()->assertJsonPath('data.units.1.target_rent', 900);
        $this->deleteJson("{$base}/units/{$tenant->unit_id}", [], $headers)->assertStatus(422);
        $this->assertNotNull($this->deleteJson("{$base}/units/{$unit}", [], $headers)->assertOk()->json('data.undo'));
        $this->putJson("{$base}/owners", ['owners' => [['name' => 'A', 'share' => 60], ['name' => 'B', 'share' => 30]]], $headers)->assertStatus(422);
        $this->putJson("{$base}/owners", ['owners' => [['name' => 'A', 'share' => 60], ['name' => 'B', 'share' => 40]]], $headers)->assertOk()->assertJsonCount(2, 'data.owners');
        $this->putJson("{$base}/tight-market", ['tight_market' => true], $headers)->assertOk()->assertJsonPath('data.tight_market', true);

        $this->getJson("{$file}/file", $headers)->assertOk()->assertJsonPath('data.monthly_total', 650)->assertJsonPath('data.checklist', []);
        $input = ['kind' => 'comparison', 'declared_on' => '2026-12-15', 'local_rent' => 10];
        $this->postJson("{$file}/rent-changes/preview", $input, $headers)->assertOk()->assertJsonPath('data.new', 575)->assertJsonPath('data.effective_on', '2027-03-01')->assertJsonPath('data.allowed', true);
        $change = $this->postJson("{$file}/rent-changes", $input, $headers)->assertCreated()->assertJsonPath('data.changes.0.status', 'requested')->json('data.changes.0.id');
        $this->get("{$file}/rent-changes/{$change}/pdf", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("{$file}/rent-changes/{$change}/answer", ['accepted' => true], $headers)->assertOk()->assertJsonPath('data.changes.0.status', 'accepted');
        $this->deleteJson("{$file}/rent-changes/{$change}", [], $headers)->assertOk()->assertJsonPath('data.changes', []);

        $this->postJson("{$file}/notice/preview", ['received_on' => '2026-12-03', 'by' => 'tenant'], $headers)->assertOk()->assertJsonPath('data.move_out_on', '2027-02-28');
        $this->putJson("{$file}/notice", ['received_on' => '2026-12-03', 'by' => 'tenant'], $headers)->assertOk()->assertJsonPath('data.move_out_on', '2027-02-28');
        $this->get("{$file}/notice/pdf", $headers)->assertOk();
        $this->putJson("{$file}/deposit", ['settled_on' => '2027-03-01', 'deposit' => 1500, 'deductions' => [['label' => 'Tür', 'amount' => 100]]], $headers)->assertOk()->assertJsonPath('data.settlement.payout', 1400);
        $this->get("{$file}/deposit/pdf", $headers)->assertOk();
        $this->get("{$file}/housing-confirmation", $headers)->assertOk();
        $this->deleteJson("{$file}/notice", [], $headers)->assertOk()->assertJsonPath('data.move_out_on', null);

        $texts = $this->getJson("{$base}/lease-texts", $headers)->assertOk()->assertJsonPath('data.customised', false)->json('data');
        $texts['annexes'][] = $texts['templates'][0];
        $this->putJson("{$base}/lease-texts", ['clauses' => $texts['clauses'], 'annexes' => $texts['annexes']], $headers)->assertOk()->assertJsonPath('data.customised', true);
        $this->deleteJson("{$base}/lease-texts", [], $headers)->assertOk()->assertJsonPath('data.customised', false);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        $this->get(route('real-estate.tenant', $tenant))->assertNotFound();
        $this->get(route('real-estate.housing-confirmation', $tenant))->assertNotFound();
        $other = $this->headersFor($stranger);
        $this->getJson("{$file}/file", $other)->assertNotFound();
        $this->getJson("{$base}/units", $other)->assertNotFound();
    }
}
