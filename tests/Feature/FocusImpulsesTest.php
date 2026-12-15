<?php

namespace Tests\Feature;

use App\Models\ReflectionEntry;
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

    public function test_reflection_tools_save_and_delete_entries(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('reflect.index')
            ->set('aufreger.trigger', 'Zug verpasst')
            ->set('aufreger.learn', 'Früher losgehen')
            ->call('saveAufreger')->assertHasNoErrors();

        $entry = ReflectionEntry::where('kind', ReflectionEntry::KIND_AUFREGER)->sole();
        $this->assertSame('Zug verpasst', $entry->data['trigger']);
        $this->assertSame('Früher losgehen', $entry->data['learn']);
        $this->assertSame($user->id, $entry->user_id);

        Volt::test('reflect.index')->set('tab', 'abc')
            ->set('abcTopic', 'Morgenroutine')
            ->set('abc.A', 'Aufstehen')->set('abc.W', 'Wasser')->set('abc.B', '  ')
            ->call('saveAbc')->assertHasNoErrors();

        $abc = ReflectionEntry::where('kind', ReflectionEntry::KIND_ABC)->sole();
        $this->assertSame('Morgenroutine', $abc->title);
        $this->assertSame(['A' => 'Aufstehen', 'W' => 'Wasser'], $abc->data['items']);

        Volt::test('reflect.index')->call('deleteEntry', $entry->id);
        $this->assertModelMissing($entry);
    }

    public function test_reflections_are_private_to_the_member(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $other = $this->addMemberTo($household);
        $mine = ReflectionEntry::create(['user_id' => $user->id, 'household_id' => $household->id, 'kind' => ReflectionEntry::KIND_AUFREGER, 'title' => 'Geheim', 'data' => ['trigger' => 'Geheim']]);

        $this->actingAs($other);
        Volt::test('reflect.index')->assertDontSee('Geheim')->call('deleteEntry', $mine->id);

        $this->assertModelExists($mine);
    }
}
