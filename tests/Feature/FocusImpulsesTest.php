<?php

namespace Tests\Feature;

use App\Support\Birkenbihl;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class FocusImpulsesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_the_impulse_of_the_day_is_deterministic(): void
    {
        $this->assertNotEmpty(Birkenbihl::methods());
        $this->assertSame(
            Birkenbihl::impulseFor(Carbon::parse('2026-03-01'))['key'],
            Birkenbihl::impulseFor(Carbon::parse('2026-03-01'))['key'],
        );
    }

    public function test_the_focus_future_group_holds_the_focus_modules(): void
    {
        [$user] = $this->memberWithHousehold();
        $modules = Navigation::modules($user);

        $this->assertArrayHasKey('focus_future', Navigation::groups());
        $this->assertArrayHasKey('impulses', $modules);

        foreach (['impulses', 'journal', 'focus', 'routine', 'odyssey'] as $key) {
            $this->assertSame('focus_future', $modules[$key]['group'], $key.' is in Focus & future');
        }
    }

    public function test_the_learning_area_keeps_and_marks_impulses(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $key = Birkenbihl::methods()[0]['key'];

        Volt::test('impulses.index')->assertSee(__('Today\'s impulse'))
            ->call('toggleKept', $key)
            ->call('toggleRead', $key);

        $data = $user->fresh()->focus_data;
        $this->assertContains($key, $data['kept']);
        $this->assertContains($key, $data['read']);

        // Unknown keys are ignored.
        Volt::test('impulses.index')->call('toggleKept', 'bogus');
        $this->assertNotContains('bogus', $user->fresh()->focus_data['kept']);
    }

    public function test_the_dashboard_shows_the_daily_impulse(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $this->get(route('dashboard'))->assertOk()->assertSee(Birkenbihl::impulseFor(now())['title']);
    }
}
