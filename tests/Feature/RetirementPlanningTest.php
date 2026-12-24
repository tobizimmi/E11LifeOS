<?php

namespace Tests\Feature;

use App\Support\Retirement\PensionDepot;
use App\Support\Retirement\Projection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class RetirementPlanningTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_subsidy_follows_the_law_of_2027(): void
    {
        // 50 % of the first 360 €, 25 % up to 1,800 €.
        $this->assertEquals(540, PensionDepot::subsidy(1800, 0, 0)['basic']);
        $this->assertEquals(180, PensionDepot::subsidy(360, 0, 0)['basic']);
        $this->assertEquals(540, PensionDepot::subsidy(6840, 0, 0)['basic']);
        // One euro per euro, at most 300 € per child.
        $this->assertEquals(600, PensionDepot::subsidy(1800, 2, 0)['children']);
        $this->assertEquals(120, PensionDepot::subsidy(120, 1, 0)['children']);
        // Below the minimum of 120 € there is nothing.
        $this->assertEquals(0, PensionDepot::subsidy(119, 2, 0.42)['total']);
        $this->assertEquals(200, PensionDepot::subsidy(1800, 0, 0, true)['bonus']);
        // (1,800 + 540) × 42 % − 540
        $this->assertEqualsWithDelta(442.8, PensionDepot::subsidy(1800, 0, 0.42)['tax_refund'], 0.01);
        $this->assertEquals(0, PensionDepot::subsidy(1800, 2, 0.2)['tax_refund']);
    }

    public function test_growth_and_early_withdrawal(): void
    {
        $this->assertEqualsWithDelta(12000, Projection::grow(0, 100, 0, 10), 0.01);
        $this->assertGreaterThan(12000, Projection::grow(0, 100, 5, 10));

        $early = PensionDepot::earlyWithdrawal(150, 10, 0, 0.35, 0, 0);
        // Without any return only the own money is left.
        $this->assertEquals(23400, $early['value']);
        $this->assertEquals(0, $early['tax']);
        $this->assertLessThanOrEqual($early['own'], $early['net']);
    }

    public function test_the_pages_open_and_keep_the_inputs_per_member(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        foreach (['compare' => 'Was du nach Steuern monatlich bekommst', 'depot' => 'Wann und wie du an das Geld kommst', 'property' => 'Wohnung zum Vermieten', 'tips' => 'Immobilien'] as $tab => $text) {
            $this->get(route('retirement.index', ['tab' => $tab]))->assertOk()->assertSee($text);
        }

        Volt::test('retirement.index')->set('plan.monthly', '222')->assertHasNoErrors();
        $this->assertEquals(222, $user->fresh()->pension_plan['monthly']);
        $this->assertNull($this->addMemberTo($household)->pension_plan);
    }
}
