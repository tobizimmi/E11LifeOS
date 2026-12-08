<?php

namespace Tests\Feature;

use App\Models\OdysseyPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class OdysseyPlanTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_page_shows_the_three_plan_variants(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->actingAs($user)
            ->get(route('odyssey.index'))
            ->assertOk()
            ->assertSee(__('Plan A – The obvious path'))
            ->assertSee(__('Plan B – If that were gone'))
            ->assertSee(__('Plan C – The wildcard'));
    }

    public function test_a_plan_can_be_filled_in_and_saved(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->set('tab', 'wildcard')
            ->set('form.title', 'Studio am See')
            ->set('form.summary', 'Ein Leben als selbstständige Tischlerin.')
            ->set('form.years.0', 'Werkstatt mieten')
            ->set('form.questions.0', 'Wovon lebe ich im ersten Jahr?')
            ->set('form.gauges.liking', 5)
            ->set('form.gauges.confidence', 3)
            ->call('save')
            ->assertHasNoErrors();

        $plan = OdysseyPlan::where('user_id', $user->id)->where('variant', 'wildcard')->sole();
        $this->assertSame($household->id, $plan->household_id);
        $this->assertSame('Studio am See', $plan->title);
        $this->assertSame('Werkstatt mieten', $plan->year(1));
        $this->assertSame('Wovon lebe ich im ersten Jahr?', $plan->questions[0]);
        $this->assertSame(5, $plan->gauge('liking'));
        $this->assertSame(3, $plan->gauge('confidence'));
    }

    public function test_a_gauge_above_the_maximum_is_rejected(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->set('tab', 'current')
            ->set('form.gauges.resources', 99)
            ->call('save')
            ->assertHasErrors('form.gauges.resources');
    }

    public function test_plans_are_private_to_each_member(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);

        OdysseyPlan::create(['user_id' => $owner->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Geheimplan']);

        $this->actingAs($partner)
            ->get(route('odyssey.index'))
            ->assertOk()
            ->assertDontSee('Geheimplan');
    }

    public function test_the_model_clamps_out_of_range_gauge_values(): void
    {
        $plan = OdysseyPlan::factory()->create(['gauges' => ['resources' => 42, 'liking' => -3]]);

        $this->assertSame(OdysseyPlan::GAUGE_MAX, $plan->gauge('resources'));
        $this->assertSame(0, $plan->gauge('liking'));
    }
}
