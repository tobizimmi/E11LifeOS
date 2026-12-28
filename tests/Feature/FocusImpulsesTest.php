<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\ReflectionEntry;
use App\Support\Birkenbihl;
use App\Support\Life\Journal;
use App\Support\Navigation;
use App\Support\Symbols;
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

        foreach (['focus_hub', 'odyssey', 'mandala', 'impulses', 'reflect', 'journal', 'focus', 'routine'] as $key) {
            $this->assertSame('focus_future', $modules[$key]['group'], $key.' is in Focus & future');
        }
    }

    public function test_the_focus_hub_shows_values_and_overview(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('focus.hub')->assertOk()->set('way', 'goals')
            ->set('newValue', 'Ehrlichkeit')->call('addValue')
            ->assertSee('Ehrlichkeit');

        $this->assertContains('Ehrlichkeit', $user->fresh()->focus_data['values']);

        Volt::test('focus.hub')->call('removeValue', 0);
        $this->assertSame([], $user->fresh()->focus_data['values']);
    }

    public function test_the_mandala_chart_saves_edits_and_deletes(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('mandala.index')->call('startCreating')
            ->set('center', 'Halbmarathon')
            ->set('themes.0', 'Training')
            ->set('actions.0.0', '3x pro Woche laufen')
            ->call('save')->assertHasNoErrors();

        $entry = ReflectionEntry::where('kind', ReflectionEntry::KIND_MANDALA)->sole();
        $this->assertSame('Halbmarathon', $entry->title);
        $this->assertSame('Training', $entry->data['themes'][0]);
        $this->assertSame(['3x pro Woche laufen'], $entry->data['actions'][0]);

        Volt::test('mandala.index')->call('edit', $entry->id)->assertSet('center', 'Halbmarathon')
            ->call('delete', $entry->id);
        $this->assertModelMissing($entry);
    }

    public function test_the_journal_has_a_rotating_reflection_question(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('journal.index')->assertSee(Journal::reflectionQuestion(now()))
            ->set('entry.reflection', 'Mehr Pausen machen');

        $this->assertSame('Mehr Pausen machen', JournalEntry::where('user_id', $user->id)->sole()->reflection);
    }

    public function test_review_and_gratitude_reflections_save(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        // The three good things have moved to the success journal; old ones stay readable.
        Volt::test('reflect.index')->assertDontSee('Drei gute Dinge');
        ReflectionEntry::create(['user_id' => $user->id, 'household_id' => $user->currentHousehold()->id, 'kind' => ReflectionEntry::KIND_GRATITUDE, 'title' => '01.12.2026', 'data' => ['items' => ['Sonne']]]);
        Volt::test('reflect.index')->assertSee('Drei gute Dinge')->set('tab', 'gratitude')->assertSee('Sonne')->assertSee('Erfolgsjournal öffnen');

        Volt::test('reflect.index')->set('tab', 'retro')->set('retro.good', 'Viel geschafft')->call('saveRetro')->assertHasNoErrors();
        $this->assertSame('Viel geschafft', ReflectionEntry::where('kind', ReflectionEntry::KIND_RETRO)->sole()->data['good']);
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

    public function test_every_method_has_an_example_and_there_is_an_intro(): void
    {
        $this->assertNotEmpty(Birkenbihl::intro()['body']);

        foreach (Birkenbihl::methods() as $method) {
            $extras = Birkenbihl::extras($method['key']);
            $this->assertNotNull($extras, "missing extras for {$method['key']}");
            $this->assertArrayHasKey('example', $extras);
            $this->assertArrayHasKey('pitfall', $extras);
        }

        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        Volt::test('impulses.index')->assertSee(__('Learning the brain-friendly way'))->assertSee(__('Common mistake'));
    }

    public function test_the_impulse_streak_counts_marked_days(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        // A day marked yesterday plus today gives a streak of two; unmarking today drops it to one.
        $user->forceFill(['focus_data' => ['impulse_log' => [now()->subDay()->toDateString()]]])->save();
        Volt::test('impulses.index')->assertSet('newNote', '')->call('toggleSeenToday')->assertSeeHtml(Symbols::svg('🔥'));

        $this->assertContains(now()->toDateString(), $user->fresh()->focus_data['impulse_log']);

        Volt::test('impulses.index')->call('toggleSeenToday');
        $this->assertNotContains(now()->toDateString(), $user->fresh()->focus_data['impulse_log']);
    }

    public function test_the_learning_area_keeps_personal_notes(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $component = Volt::test('impulses.index')->set('newNote', 'KaWa für "Fokus" bauen')->call('addNote')->assertSet('newNote', '');
        $notes = $user->fresh()->focus_data['notes'];
        $this->assertCount(1, $notes);
        $this->assertSame('KaWa für "Fokus" bauen', $notes[0]['text']);

        $component->call('removeNote', $notes[0]['id']);
        $this->assertSame([], $user->fresh()->focus_data['notes']);
    }

    public function test_the_learning_exercises_save_to_notes(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('learn-tools.index')
            ->set('abcTopic', 'Lernen')->set('abc.A', 'Assoziation')->call('saveAbc')->assertHasNoErrors()
            ->set('tab', 'kawa')->set('kawaWord', 'Tee')->set('kawa.0', 'trinken')->call('saveKawa')->assertHasNoErrors()
            ->set('tab', 'decode')->set('decodeSentence', 'Je suis')->set('decode.0', 'Ich')->set('decodeSteps.decode', true)->call('saveDecode')->assertHasNoErrors();

        $texts = collect($user->fresh()->focus_data['notes'])->pluck('text');
        $this->assertCount(3, $texts);
        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'ABC')));
        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'KaWa – TEE')));
        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'Je suis') && str_contains($text, '[Ich]')));
    }

    public function test_the_exercises_can_prefill_a_worked_example(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('learn-tools.index')
            ->call('loadKawaExample')->assertSet('kawaWord', 'FOKUS')
            ->call('loadDecodeExample')->assertSet('decodeSentence', "Je m'appelle Anna")
            ->call('saveKawa')->assertHasNoErrors();

        $this->assertStringContainsString('KaWa – FOKUS', $user->fresh()->focus_data['notes'][0]['text']);
    }

    public function test_the_daily_impulse_reminder_reaches_opted_in_members(): void
    {
        [$keen, $household] = $this->memberWithHousehold();
        $quiet = $this->addMemberTo($household);
        $keen->forceFill(['focus_data' => ['impulse_reminder' => true]])->save();

        $this->artisan('impulses:remind')->assertSuccessful();

        $this->assertSame(1, $keen->fresh()->notifications()->count());
        $this->assertSame(0, $quiet->fresh()->notifications()->count());
    }

    public function test_the_focus_hub_shows_recent_reflections(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        ReflectionEntry::create(['user_id' => $user->id, 'household_id' => $household->id, 'kind' => ReflectionEntry::KIND_GRATITUDE, 'title' => 'Sonne genossen', 'data' => ['items' => ['Sonne']]]);

        Volt::test('focus.hub')->set('way', 'week')->assertSee(__('Recent reflections'))->assertSee('Sonne genossen');
    }
}
