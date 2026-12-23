<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Item;
use App\Support\ContractOverview;
use App\Support\Finance\InsuranceCheck;
use App\Support\Finance\Insurances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class InsuranceFolderTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
    }

    public function test_a_policy_is_entered_with_its_details_and_becomes_a_contract(): void
    {
        [$user, $household] = $this->memberWithHousehold();

        Volt::actingAs($user)->test('insurance.index')
            ->call('start', 'liability')
            ->set('form.provider', 'HUK')->set('form.policy_number', 'P-123')->set('form.premium', '60,00')->set('form.interval', '12')
            ->set('form.renewal_on', '2026-12-01')->set('form.notice_months', '3')->set('form.sum_insured', '10.000.000')
            ->call('save')->assertHasNoErrors()->assertSee('HUK')->assertSee('01.09.2026');

        $contract = ContractOverview::for($user, $household->id)['contracts'][0];
        $this->assertSame([5.0, 'P-123', '2026-09-01', '2026-12-01'], [$contract['monthly'], $contract['customer_number'], $contract['cancel_by'], $contract['ends_on']]);

        $row = Insurances::for($user)['rows'][0];
        $this->assertSame(['liability', 60.0, 12, 10000000.0], [$row['type'], $row['premium'], $row['interval'], $row['sum_insured']]);
        $this->assertSame('ok', collect(InsuranceCheck::for($user)['rows'])->firstWhere('key', 'liability')['status']);
    }

    public function test_an_existing_policy_is_changed_and_an_uncommon_kind_stays_an_insurance(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $item = InsuranceCheck::create($user, $household->id, 'legal', 'ARAG', 20.0);

        Volt::actingAs($user)->test('insurance.index')
            ->call('edit', $item->id)->assertSet('form.premium', '20')
            ->set('form.type', 'other')->set('form.title', 'Reiserücktritt')->set('form.premium', '24')
            ->call('save')->assertHasNoErrors();

        $folder = Insurances::for($user);
        $this->assertCount(1, $folder['rows']);
        $this->assertSame(['Reiserücktritt', 24.0, 'ARAG'], [$folder['rows'][0]['title'], $folder['rows'][0]['monthly'], $folder['rows'][0]['provider']]);
        $this->assertSame('missing', collect(InsuranceCheck::for($user)['rows'])->firstWhere('key', 'legal')['status']);
    }

    public function test_renewal_dates_roll_on_and_cancelled_policies_disappear_after_their_end(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $save = fn (string $title) => Insurances::save($user, $household->id, null, ['type' => 'contents', 'title' => $title, 'premium' => 10.0, 'interval' => 1, 'renewal_on' => '2026-10-01', 'notice_months' => 1]);
        $running = $save('Hausrat A');
        $cancelled = $save('Hausrat B');
        Insurances::cancelTo($cancelled, Carbon::parse('2026-10-01'));
        $this->assertFalse($cancelled->fresh()->done);

        $this->travelTo(Carbon::parse('2026-10-05 08:00'));
        $this->artisan('insurances:roll-dates')->assertSuccessful();

        $rows = Insurances::for($user)['rows'];
        $this->assertSame(['Hausrat A'], array_column($rows, 'title'));
        $this->assertSame(['2027-10-01', '2027-09-01'], [$rows[0]['renewal_on'], $rows[0]['cancel_by']]);
        $this->assertTrue($cancelled->fresh()->done);
        $this->assertFalse($running->fresh()->done);
    }

    public function test_documents_are_added_to_the_policy(): void
    {
        Storage::fake(Attachment::DISK);
        [$user, $household] = $this->memberWithHousehold();
        $item = InsuranceCheck::create($user, $household->id, 'liability', 'HUK', 5.0);

        Volt::actingAs($user)->test('insurance.index')->call('toggle', $item->id)
            ->set('uploads', [UploadedFile::fake()->create('police.pdf', 20, 'application/pdf')])
            ->assertHasNoErrors()->assertSee('police.pdf');

        $this->assertSame($item->id, Attachment::sole()->item_id);
    }

    public function test_policies_of_others_stay_out_of_reach(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $private = InsuranceCheck::create($other, $household->id, 'liability', 'Geheim', 5.0);

        Volt::actingAs($user)->test('insurance.index')->assertDontSee('Geheim')->call('edit', $private->id)->assertStatus(404);
        $this->assertInstanceOf(Item::class, $private->fresh());
    }
}
