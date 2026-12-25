<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\RealEstate;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateSnooze;
use App\Models\RealEstateTenant;
use App\Models\User;
use App\Support\RealEstate\EstateFigures;
use App\Support\RealEstate\EstateTasks;
use App\Support\RealEstate\RentalAccounting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RealEstateOverviewTest extends TestCase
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
     * @param  array<string, mixed>  $with
     */
    private function house(array $with = []): RealEstate
    {
        return RealEstate::factory()->create($with + [
            'household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Lindenhof', 'usage' => 'rental', 'status' => 'done', 'purchase_price' => 200000, 'purchase_date' => '2020-01-10', 'equity' => 50000,
            'transfer_tax_rate' => 0, 'notary_rate' => 0, 'land_registry_rate' => 0, 'broker_rate' => 0, 'land_share' => 25, 'construction_year' => 1980, 'monthly_rent' => 900, 'monthly_costs' => 100, 'tax_rate' => 40, 'living_area' => 100,
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function tenant(RealEstate $house, array $with = []): RealEstateTenant
    {
        return RealEstateTenant::factory()->create($with + ['real_estate_id' => $house->id, 'name' => 'Anna Alt', 'move_in_on' => '2026-01-01', 'move_out_on' => null, 'cold_rent' => 1000, 'utilities_advance' => 200, 'deposit' => 0, 'due_day' => 3, 'rent_adjustment' => 'none']);
    }

    /**
     * @return list<string>
     */
    private function keys(string $level): array
    {
        return array_column(EstateTasks::for($this->user, $this->household->id)[$level], 'key');
    }

    public function test_the_rent_is_owed_by_the_day_when_moving(): void
    {
        $tenant = $this->tenant($house = $this->house(), ['move_in_on' => '2026-01-16', 'move_out_on' => '2026-04-15']);

        // 16 of 31 days, whole months, 15 of 30 days.
        $this->assertSame([619.35, 1200.0, 600.0, 0.0], array_map(fn (string $day): float => $tenant->owedIn(Carbon::parse($day)), ['2026-01-01', '2026-02-01', '2026-04-01', '2026-05-01']));
        $this->assertSame(500.0, $tenant->coldRentIn(Carbon::parse('2026-04-01')));
        $this->assertSame(3619.35, RentalAccounting::rentOverview($house, 2026)['arrears']);
    }

    public function test_a_part_of_the_rent_can_be_entered(): void
    {
        $tenant = $this->tenant($house = $this->house());
        $this->actingAs($this->user);

        $page = Volt::test('real-estate.rental', ['realEstateId' => $house->id])->set('section', 'rent')
            ->call('openMonth', $tenant->id, 5)->assertSet('payment.amount', '1200,00')
            ->set('payment.amount', '700,50')->set('payment.paid_on', '2026-05-04')->call('addPayment')->assertHasNoErrors()
            // The rest stays open and is filled in.
            ->assertSet('payment.amount', '499,50')->assertSee('700,50 €');
        $this->assertSame('partial', RentalAccounting::rentOverview($house, 2026)['tenants'][0]['months'][5]['status']);

        $page->set('payment.amount', 'viel')->call('addPayment')->assertHasErrors('payment.amount')
            ->set('payment.amount', '499,50')->set('payment.paid_on', '2026-07-01')->call('addPayment')->assertHasErrors('payment.paid_on')
            ->set('payment.paid_on', '2026-05-20')->call('addPayment')->assertHasNoErrors()->assertSet('rentMonth', null);
        $this->assertSame(['2026-05-04', '2026-05-20'], RealEstateRentPayment::orderBy('paid_on')->get()->map(fn ($payment) => $payment->paid_on->toDateString())->all());

        $page->call('openMonth', $tenant->id, 5)->call('deletePayment', RealEstateRentPayment::first()->id)->assertDispatched('toast');
        $this->assertSame(1, RealEstateRentPayment::count());
    }

    public function test_the_task_list_collects_what_is_due(): void
    {
        $house = $this->house();
        $tenant = $this->tenant($house, ['move_in_on' => '2022-01-01', 'deposit' => 2000, 'deposit_paid_on' => null]);
        $invoice = $house->invoices()->create(['vendor' => 'Dach AG', 'invoice_date' => '2026-05-20', 'due_on' => '2026-06-10', 'amount' => 500, 'labor_amount' => 0]);
        $house->invoices()->create(['vendor' => 'Später GmbH', 'invoice_date' => '2024-05-20', 'due_on' => '2026-08-10', 'amount' => 500, 'labor_amount' => 0]);
        $maintenance = $house->maintenances()->create(['title' => 'Heizung', 'interval_months' => 12, 'due_on' => '2026-07-01']);
        $repair = $house->repairs()->create(['title' => 'Wasserhahn', 'status' => 'reported', 'reported_on' => '2026-06-14']);

        $this->assertEqualsCanonicalizing(['invoice-'.$invoice->id, 'repair-'.$repair->id], $this->keys('now'));
        // Nothing entered yet: a question instead of a claim.
        $this->assertEqualsCanonicalizing(['receipts', 'maintenance-'.$maintenance->id, 'payments-'.$tenant->id, 'deposit-in-'.$tenant->id, 'rent-'.$tenant->id, 'utilities-2025'], $this->keys('soon'));

        RealEstateRentPayment::create(['tenant_id' => $tenant->id, 'month' => '2026-06-01', 'amount' => 1200, 'paid_on' => '2026-06-02']);
        $this->assertContains('arrears-'.$tenant->id, $this->keys('now'));
        $this->travelTo(Carbon::parse('2026-11-01'));
        $this->assertContains('utilities-2025', $this->keys('now'));
    }

    public function test_a_task_can_be_put_off_until_it_is_urgent(): void
    {
        $house = $this->house();
        $key = 'maintenance-'.$house->maintenances()->create(['title' => 'Heizung', 'interval_months' => 12, 'due_on' => '2026-06-20'])->id;
        $this->actingAs($this->user);

        Volt::test('real-estate.tasks')->assertSee('Heizung')->call('snooze', $house->id, $key, 30)->assertSee('1 aufgeschoben');
        $this->assertSame([[], [$key]], [$this->keys('soon'), $this->keys('snoozed')]);
        $this->travelTo(Carbon::parse('2026-06-21'));
        $this->assertSame([$key], $this->keys('now'));

        Volt::test('real-estate.tasks')->call('snooze', $house->id, $key, 7);
        $this->assertSame([$key], $this->keys('snoozed'));
        Volt::test('real-estate.tasks')->call('snooze', $house->id, $key, 0);
        $this->assertSame([[$key], 0], [$this->keys('now'), RealEstateSnooze::count()]);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('real-estate.tasks')->call('snooze', $house->id, $key, 7)->assertStatus(404);
    }

    public function test_key_figures_of_a_let_property(): void
    {
        $house = $this->house();
        $this->tenant($house);
        $figures = EstateFigures::of($house);

        // 1,000 rent - 100 costs; tax: (12,000 - 1,200 - 3,000 depreciation) * 40 % / 12.
        $this->assertSame([1000.0, 900.0, 260.0, 640.0], [$figures['rent'], $figures['cashflow'], $figures['tax'], $figures['after_tax']]);
        $this->assertSame([6.0, 5.4, 15.36, 1200.0, 0.0, 200000.0], [$figures['gross_yield'], $figures['net_yield'], $figures['equity_yield'], $figures['rent_expected'], $figures['rent_received'], $figures['own']]);
        $this->assertNull(EstateFigures::of($this->house(['status' => 'planning'])));
        $this->assertNull(EstateFigures::of($this->house(['usage' => 'owner'])));

        $this->actingAs($this->user)->get(route('real-estate.index'))->assertOk()->assertSee('Bleibt im Monat nach Steuern')->assertSee('+640 €');
        $this->get(route('real-estate.show', $house))->assertOk()->assertSee('Kennzahlen')->assertSee('Was ist zu tun?');
    }

    public function test_the_app_gets_tasks_figures_and_payments(): void
    {
        $house = $this->house();
        $tenant = $this->tenant($house);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
        $base = '/api/v1/real-estate/'.$house->id;

        $this->getJson('/api/v1/real-estate')->assertOk()->assertJsonPath('data.total.after_tax', 640)->assertJsonPath('data.properties.0.figures.rent', 1000)->assertJsonPath('data.tasks.soon.0.key', 'payments-'.$tenant->id);
        $this->postJson($base.'/tasks/snooze', ['key' => 'payments-'.$tenant->id, 'days' => 7])->assertOk()->assertJsonCount(1, 'data.tasks.snoozed');
        $this->postJson($base.'/tasks/snooze', ['key' => 'unknown', 'days' => 7])->assertNotFound();

        $payments = $base.'/tenants/'.$tenant->id.'/payments';
        $id = $this->postJson($payments, ['year' => 2026, 'month' => 5, 'amount' => 700, 'paid_on' => '2026-05-04'])->assertOk()
            ->assertJsonPath('data.tenants.0.months.4.received', 700)->assertJsonPath('data.tenants.0.months.4.paid', false)->assertJsonPath('data.tenants.0.months.4.overdue', true)->json('data.tenants.0.months.4.payments.0.id');
        $this->postJson($payments, ['year' => 2026, 'month' => 5, 'amount' => 0, 'paid_on' => '2026-05-04'])->assertStatus(422);
        $this->deleteJson($payments.'/'.$id)->assertOk();
        // Older app versions tick the whole month.
        $this->postJson($payments, ['year' => 2026, 'month' => 5])->assertOk()->assertJsonPath('data.tenants.0.months.4.paid', true);
    }
}
