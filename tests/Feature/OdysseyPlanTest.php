<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\OdysseyPlan;
use App\Models\OdysseySnapshot;
use App\Support\CalendarEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    public function test_edits_are_auto_saved_without_pressing_save(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->call('switchTo', 'current')
            ->set('form.summary', 'Automatisch gespeichert');

        $plan = OdysseyPlan::where('user_id', $user->id)->where('variant', 'current')->sole();
        $this->assertSame('Automatisch gespeichert', $plan->summary);
    }

    public function test_switching_tabs_does_not_lose_edits(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->call('switchTo', 'wildcard')
            ->set('form.title', 'Nicht verlieren')
            ->call('switchTo', 'overview')
            ->assertSet('tab', 'overview');

        $this->assertSame('Nicht verlieren', OdysseyPlan::where('user_id', $user->id)->where('variant', 'wildcard')->sole()->title);
    }

    public function test_a_gauge_above_the_maximum_is_clamped(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->set('tab', 'current')
            ->set('form.gauges.resources', 99)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(OdysseyPlan::GAUGE_MAX, OdysseyPlan::where('user_id', $user->id)->where('variant', 'current')->sole()->gauge('resources'));
    }

    public function test_a_plan_can_be_cleared(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        $plan = OdysseyPlan::create([
            'user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current',
            'title' => 'Weg damit', 'gauges' => ['resources' => 4],
        ]);

        Volt::test('odyssey.index')->call('switchTo', 'current')->call('clear');

        $plan->refresh();
        $this->assertNull($plan->title);
        $this->assertSame(0, $plan->gauge('resources'));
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

    public function test_plans_are_shown_regardless_of_the_current_household(): void
    {
        [$user] = $this->memberWithHousehold();
        $otherHousehold = Household::factory()->create();

        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $otherHousehold->id, 'variant' => 'current', 'title' => 'Mein Lebensplan']);

        $this->actingAs($user)
            ->get(route('odyssey.index'))
            ->assertOk()
            ->assertSee('Mein Lebensplan');
    }

    public function test_the_model_clamps_out_of_range_gauge_values(): void
    {
        $plan = OdysseyPlan::factory()->create(['gauges' => ['resources' => 42, 'liking' => -3]]);

        $this->assertSame(OdysseyPlan::GAUGE_MAX, $plan->gauge('resources'));
        $this->assertSame(0, $plan->gauge('liking'));
    }

    public function test_the_next_small_step_becomes_a_task_due_in_a_week(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 09:00:00'));
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('odyssey.index')
            ->call('switchTo', 'current')
            ->set('form.next_step', 'Mit einer Tischlerin sprechen')
            ->call('createTask');

        $task = Item::where('type', Item::TYPE_TODO)->where('title', 'Mit einer Tischlerin sprechen')->sole();
        $due = Collection::tasksFor($household->id)->systemProperty('due');
        $this->assertSame(now()->addDays(7)->toDateString(), $task->propertyValue($due));
    }

    public function test_a_manual_snapshot_is_saved(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Mein Plan']);

        Volt::test('odyssey.index')->call('saveSnapshot');

        $snapshot = OdysseySnapshot::where('user_id', $user->id)->sole();
        $this->assertSame(OdysseySnapshot::REASON_MANUAL, $snapshot->reason);
        $this->assertNotEmpty($snapshot->payload);
    }

    public function test_plans_can_be_shared_read_only_with_a_member(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        OdysseyPlan::create(['user_id' => $owner->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Teilplan']);

        $this->actingAs($owner);
        Volt::test('odyssey.index')->call('shareWith', $partner->id);
        $this->assertDatabaseHas('odyssey_shares', ['owner_user_id' => $owner->id, 'viewer_user_id' => $partner->id]);

        $this->actingAs($partner);
        Volt::test('odyssey.index')
            ->call('viewOf', $owner->id)
            ->assertSet('viewing', $owner->id)
            ->assertSee('Teilplan')
            ->call('switchTo', 'current')
            ->assertSet('form.title', 'Teilplan');

        $this->actingAs($owner);
        Volt::test('odyssey.index')->call('unshareFrom', $partner->id);
        $this->assertDatabaseMissing('odyssey_shares', ['owner_user_id' => $owner->id, 'viewer_user_id' => $partner->id]);
    }

    public function test_a_dated_timeline_year_shows_up_in_the_calendar(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 09:00:00'));
        [$user, $household] = $this->memberWithHousehold();
        OdysseyPlan::create([
            'user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current',
            'years' => ['Umzug ans Meer'], 'year_dates' => ['2026-06-15'],
        ]);

        $events = CalendarEvents::between($user, $household->id, now()->subWeek(), now()->addMonth(), [CalendarEvents::LIFE]);

        $this->assertNotNull(collect($events)->firstWhere('title', '🧭 Umzug ans Meer'));
    }

    public function test_the_yearly_command_snapshots_started_plans_once(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current', 'title' => 'Jahresplan']);

        $this->artisan('odyssey:snapshot')->assertSuccessful();
        $this->artisan('odyssey:snapshot')->assertSuccessful();

        $this->assertSame(1, OdysseySnapshot::where('user_id', $user->id)->count());
    }
}
