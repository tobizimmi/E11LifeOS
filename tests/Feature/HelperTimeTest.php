<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateTimeEntry;
use App\Models\User;
use App\Support\RealEstate\HelperTime;
use App\Support\RealEstate\RealEstateTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class HelperTimeTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const TOKEN = 'abcdefghijklmnopqrstuvwxyz123456';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-28 08:00'));
    }

    /**
     * @return array{0: User, 1: Household, 2: RealEstate, 3: RealEstateHelper}
     */
    private function site(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $realEstate = RealEstate::factory()->for($household)->create(['created_by' => $user->id, 'name' => 'Lindenhaus', 'clock_token' => self::TOKEN]);
        $helper = RealEstateHelper::factory()->for($realEstate)->create(['name' => 'Alex', 'pin' => '4711', 'hourly_rate' => 18]);

        return [$user, $household, $realEstate, $helper];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(RealEstateHelper $helper, array $attributes = []): RealEstateTimeEntry
    {
        return RealEstateTimeEntry::factory()->create($attributes + ['helper_id' => $helper->id, 'hourly_rate' => $helper->hourly_rate]);
    }

    public function test_helpers_clock_in_and_out_with_their_pin(): void
    {
        [, , $realEstate, $helper] = $this->site();

        $clock = Volt::test('real-estate.clock', ['token' => self::TOKEN])->assertDontSee('Alex')
            ->set('pin', '4711')->call('enter')->assertHasNoErrors()->assertSee('Alex')->call('clockIn')->call('clockIn');
        $this->assertSame(1, $helper->entries()->count());

        $this->travelTo(Carbon::parse('2026-09-28 12:30'));
        $clock->set('break', 30)->set('note', 'Fliesen')->call('clockOut')->assertHasNoErrors()->assertSee('4:00 h');

        $entry = $helper->entries()->firstOrFail();
        $this->assertSame([240, 'pending', 'Fliesen', 18.0], [$entry->minutes, $entry->status, $entry->note, $entry->hourly_rate]);
        $this->assertSame(72.0, $entry->worth());
        $this->assertSame(0, $realEstate->invoices()->count(), 'Unchecked hours cost nothing yet.');
    }

    public function test_wrong_pins_are_limited_and_unknown_links_do_not_exist(): void
    {
        $this->site();
        $clock = Volt::test('real-estate.clock', ['token' => self::TOKEN]);

        for ($try = 0; $try < 10; $try++) {
            $clock->set('pin', '1111')->call('enter')->assertHasErrors('pin');
        }

        $clock->set('pin', '4711')->call('enter')->assertHasErrors('pin')->assertDontSee('Alex');

        $this->get('/clock/'.str_repeat('x', 32))->assertNotFound();
        $this->get('/clock/'.self::TOKEN)->assertOk();
    }

    public function test_the_clock_only_knows_its_own_active_helpers(): void
    {
        [, , , $helper] = $this->site();
        RealEstateHelper::factory()->create(['pin' => '2222']);
        $clock = Volt::test('real-estate.clock', ['token' => self::TOKEN]);

        $clock->set('pin', '2222')->call('enter')->assertHasErrors('pin');
        $clock->call('clockIn')->assertForbidden();
        $helper->update(['active' => false]);
        Volt::test('real-estate.clock', ['token' => self::TOKEN])->set('pin', '4711')->call('enter')->assertHasErrors('pin');
    }

    public function test_new_helpers_register_only_when_allowed(): void
    {
        [$user, , $realEstate] = $this->site();
        Volt::test('real-estate.clock', ['token' => self::TOKEN])->set('name', 'Kim')->call('register')->assertForbidden();

        $realEstate->update(['clock_registration' => true]);
        Volt::test('real-estate.clock', ['token' => self::TOKEN])->set('name', 'Kim')->call('register')->assertHasNoErrors()->assertSee('Kim');

        $kim = RealEstateHelper::where('name', 'Kim')->firstOrFail();
        $this->assertFalse($kim->confirmed);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $kim->pin);
        $this->assertNotSame($kim->pin, $kim->getRawOriginal('pin'), 'The PIN is encrypted.');
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_approved_hours_become_one_open_invoice_per_month_and_trade(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        $floor = $realEstate->budgetItems()->create(['title' => 'Böden', 'trade' => 'floors', 'phase' => 'renovation', 'planned_amount' => 500]);
        $helper->update(['budget_item_id' => $floor->id]);
        $first = $this->entry($helper);
        $second = $this->entry($helper, ['started_at' => '2026-09-15 08:00', 'ended_at' => '2026-09-15 10:00', 'minutes' => 120]);
        $donated = $this->entry($helper, ['started_at' => '2026-09-16 08:00', 'ended_at' => '2026-09-16 10:00', 'minutes' => 120, 'donated' => true]);

        $this->assertSame(3, HelperTime::decide([$first, $second, $donated], 'approved', $user));

        $invoice = RealEstateInvoice::sole();
        $this->assertSame([108.0, 'Alex', $floor->id, '2026-09'], [$invoice->amount, $invoice->vendor, $invoice->budget_item_id, $invoice->helper_month]);
        $this->assertNull($donated->refresh()->invoice_id);

        HelperTime::decide([$second->refresh()], 'rejected', $user);
        $this->assertSame(72.0, $invoice->refresh()->amount);
        HelperTime::decide([$first->refresh()], 'pending', $user);
        $this->assertSame(0, RealEstateInvoice::count());
    }

    public function test_paid_hours_are_locked_and_later_ones_get_a_new_invoice(): void
    {
        [$user, , , $helper] = $this->site();
        $first = $this->entry($helper);
        HelperTime::decide([$first], 'approved', $user);
        RealEstateInvoice::sole()->update(['paid_on' => '2026-09-20']);

        $second = $this->entry($helper, ['started_at' => '2026-09-21 08:00', 'ended_at' => '2026-09-21 09:00', 'minutes' => 60]);
        HelperTime::decide([$second], 'approved', $user);
        $this->assertEqualsCanonicalizing([72.0, 18.0], RealEstateInvoice::pluck('amount')->all());

        $this->expectException(ValidationException::class);
        HelperTime::decide([$first->refresh()], 'rejected', $user);
    }

    public function test_private_help_is_no_craftsman_service_for_the_tax(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        HelperTime::decide([$this->entry($helper)], 'approved', $user);
        RealEstateInvoice::sole()->update(['paid_on' => '2026-09-20']);

        $this->assertSame(0.0, RealEstateTax::forYear($realEstate->refresh(), 2026)['owner']['craftsman']);
    }

    public function test_the_owner_checks_adds_and_deletes_hours(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        $this->entry($helper);
        $long = $this->entry($helper, ['started_at' => '2026-09-17 06:00', 'ended_at' => '2026-09-17 20:00', 'minutes' => 840]);
        $this->actingAs($user);
        $page = Volt::test('real-estate.time', ['realEstateId' => $realEstate->id])->assertSee('Alex')->call('approveAll');
        $this->assertSame('pending', $long->refresh()->status, 'A forgotten clock-out is not approved unseen.');

        $page->call('newEntry')->set('entry.date', '2026-09-14')->set('entry.start', '10:00')->set('entry.end', '13:00')->call('saveEntry')->assertHasErrors('entry.start');
        $page->set('entry.date', '2026-09-18')->set('entry.start', '22:00')->set('entry.end', '01:00')->set('entry.break_minutes', '30')->call('saveEntry')->assertHasNoErrors();
        $added = $helper->entries()->latest('id')->firstOrFail();
        $this->assertSame([150, 'approved', 'manual', '2026-09-19 01:00'], [$added->minutes, $added->status, $added->source, $added->ended_at->format('Y-m-d H:i')]);
        $this->assertSame(117.0, RealEstateInvoice::sole()->amount);

        $page->call('deleteEntry', $added->id);
        $this->assertSame(72.0, RealEstateInvoice::sole()->amount);
    }

    public function test_a_new_rate_applies_to_unchecked_hours_only(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        $checked = $this->entry($helper);
        HelperTime::decide([$checked], 'approved', $user);
        $open = $this->entry($helper, ['started_at' => '2026-09-15 08:00', 'ended_at' => '2026-09-15 10:00', 'minutes' => 120]);

        $this->actingAs($user);
        Volt::test('real-estate.time', ['realEstateId' => $realEstate->id])->call('editHelper', $helper->id)->set('helper.hourly_rate', '20,50')->call('saveHelper')->assertHasNoErrors();

        $this->assertSame([18.0, 20.5], [$checked->refresh()->hourly_rate, $open->refresh()->hourly_rate]);
    }

    public function test_deleted_invoices_can_be_booked_again(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        HelperTime::decide([$this->entry($helper)], 'approved', $user);
        RealEstateInvoice::sole()->delete();

        $this->assertSame(1, HelperTime::overview($realEstate)['unbooked']);
        HelperTime::bookMissing($realEstate);
        $this->assertSame(72.0, RealEstateInvoice::sole()->amount);
    }

    public function test_the_section_poster_and_export_are_only_for_the_household(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        $this->entry($helper, ['note' => '=1+1']);
        [$stranger] = $this->memberWithHousehold();

        $this->actingAs($user)->get(route('real-estate.show', ['realEstate' => $realEstate, 'tab' => 'time']))->assertOk()->assertSee('Alex')
            ->assertDontSeeText('4711'); // Only the text: random keys in the markup may contain the digits.
        $this->get(route('real-estate.clock-poster', $realEstate))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $csv = $this->get(route('real-estate.times-csv', $realEstate))->assertOk()->getContent();
        $this->assertStringContainsString('14.09.2026;Alex;08:00;12:00;0;4,00;18,00;72,00', (string) $csv);
        $this->assertStringContainsString("'=1+1", (string) $csv);

        $this->actingAs($stranger)->get(route('real-estate.clock-poster', $realEstate))->assertNotFound();
        $this->get(route('real-estate.times-csv', $realEstate))->assertNotFound();
    }

    public function test_only_checked_hours_count_for_the_helper_of_the_month(): void
    {
        [, , $realEstate, $helper] = $this->site();
        $this->entry($helper);
        $this->assertNull(HelperTime::helperOfTheMonth($realEstate));

        $this->entry($helper, ['started_at' => '2026-09-16 08:00', 'ended_at' => '2026-09-16 10:00', 'minutes' => 120, 'status' => 'approved']);
        $this->assertSame(['name' => 'Alex', 'minutes' => 120, 'donated_minutes' => 0], HelperTime::helperOfTheMonth($realEstate));
    }

    public function test_reminders_for_forgotten_and_waiting_hours(): void
    {
        [$user, , , $helper] = $this->site();
        $this->entry($helper);
        $this->entry($helper, ['started_at' => '2026-09-27 08:00', 'ended_at' => null, 'minutes' => 0]);

        $this->artisan('real-estate:time-reminders')->assertSuccessful();
        $body = $user->notifications()->sole()->data['body'];
        $this->assertStringContainsString('Alex', $body);
        $this->assertStringContainsString("\n", $body, 'On Mondays the waiting entries are mentioned too.');
    }

    public function test_the_mobile_api(): void
    {
        [$user, , $realEstate, $helper] = $this->site();
        $entry = $this->entry($helper);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $base = "/api/v1/real-estate/{$realEstate->id}/time";

        $this->getJson($base, $headers)->assertOk()->assertJsonPath('data.pending.0.minutes', 240)->assertJsonPath('data.helpers.0.name', 'Alex')->assertJsonMissingPath('data.helpers.0.pin');
        $this->getJson("{$base}/helpers/{$helper->id}/pin", $headers)->assertOk()->assertJsonPath('data.pin', '4711');
        $this->postJson("{$base}/entries/{$entry->id}/decide", ['status' => 'approved'], $headers)->assertOk()->assertJsonPath('data.totals.minutes', 240);
        $this->postJson("{$base}/entries", ['helper_id' => $helper->id, 'date' => '2026-09-14', 'start' => '09:00', 'end' => '10:00'], $headers)->assertStatus(422);
        $this->postJson("{$base}/entries", ['helper_id' => $helper->id, 'date' => '2026-08-03', 'start' => '09:00', 'end' => '10:00'], $headers)->assertCreated();
        $this->getJson($base.'?month=2026-08', $headers)->assertOk()->assertJsonPath('data.totals.minutes', 60)->assertJsonCount(1, 'data.entries');
        $this->deleteJson("{$base}/helpers/{$helper->id}", [], $headers)->assertStatus(422);
        $this->deleteJson("{$base}/entries/{$entry->id}", [], $headers)->assertOk()->assertJsonStructure(['data' => ['undo']]);
        $this->putJson("{$base}/clock", ['open' => false, 'registration' => true], $headers)->assertOk()->assertJsonPath('data.clock.url', null)->assertJsonPath('data.clock.registration', true);
        $this->postJson("{$base}/helpers", ['name' => 'Kim', 'hourly_rate' => 15], $headers)->assertCreated()->assertJsonStructure(['data' => ['created' => ['pin']]]);

        $foreign = RealEstate::factory()->create();
        $this->getJson("/api/v1/real-estate/{$foreign->id}/time", $headers)->assertNotFound();
    }
}
