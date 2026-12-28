<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\HabitBreak;
use App\Models\JournalEntry;
use App\Models\Learning;
use App\Models\User;
use App\Support\Life\SuccessJournal;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The success journal: five good things and one thing learned, every day.
 */
class SuccessJournalTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const FIVE = ['Fertig', 'Gelacht', 'Gelaufen', 'Geholfen', 'Genossen'];

    private function day(User $user, int $daysAgo, bool $complete = true): JournalEntry
    {
        return JournalEntry::create(['user_id' => $user->id, 'date' => today()->subDays($daysAgo)->toDateString(), 'successes' => $complete ? self::FIVE : ['Fertig'], 'learned' => $complete ? 'Etwas' : null]);
    }

    public function test_a_day_is_done_with_five_things_and_what_was_learned(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $page = Volt::test('journal.index')->assertSee('Erfolgsjournal')->assertSet('reminder.on', false);

        foreach (self::FIVE as $line => $text) {
            $page->set('successes.'.$line, $text);
        }

        // The first lines switch the reminder on at the usual time.
        $page->assertSet('reminder', ['on' => true, 'at' => '20:30'])->assertNotDispatched('celebrate');
        $this->assertSame('Es fehlt nur noch, was du gelernt hast', SuccessJournal::status($user)['line']);
        $page->set('learned', 'Früher anfangen hilft')->assertDispatched('celebrate')->call('keepLearned')->call('keepLearned');

        $entry = JournalEntry::sole();
        $this->assertTrue($entry->success_done);
        $this->assertSame(self::FIVE, $entry->successes);
        $this->assertStringNotContainsString('Gelacht', (string) DB::table('journal_entries')->value('successes'));
        $this->assertSame(['Früher anfangen hilft', 'private'], [Learning::sole()->title, Learning::sole()->visibility]);

        // Taking everything away again leaves no empty day behind.
        $page->set('successes', ['', '', '', '', ''])->set('learned', '');
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_days_in_a_row_survive_a_break_and_an_open_today(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->assertSame(0, SuccessJournal::streak($user));
        $this->day($user, 1);
        $this->day($user, 2);
        // Ill on the third day, written again on the fourth; the sixth is missing.
        HabitBreak::create(['user_id' => $user->id, 'starts_on' => today()->subDays(3)->toDateString(), 'ends_on' => today()->subDays(3)->toDateString(), 'reason' => 'ill']);
        $this->day($user, 4);
        $this->day($user, 5, complete: false);
        $this->day($user, 6);
        $this->assertSame(3, SuccessJournal::streak($user));
        $this->day($user, 0);
        $this->assertSame(4, SuccessJournal::streak($user));
    }

    public function test_the_reminder_comes_at_the_chosen_time_only_while_something_is_missing(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $partner = $this->addMemberTo($household);
        $sent = [];
        $this->mock(WebPush::class, function (MockInterface $push) use (&$sent): void {
            $push->shouldReceive('send')->andReturnUsing(function (User $to, string $title, string $text) use (&$sent): void {
                $sent[] = [$to->id, $text];
            });
        });
        $remind = function (string $time): void {
            $this->travelTo(today()->setTimeFromTimeString($time));
            $this->artisan('successes:remind')->assertSuccessful();
        };

        // Nobody is reminded unasked.
        $remind('20:30');
        $this->assertSame([], $sent);

        $this->actingAs($user);
        Volt::test('journal.index')->set('reminder.on', true)->set('reminder.at', '19:15')->assertHasNoErrors()->set('reminder.at', 'abc')->assertHasErrors('reminder.at');
        $remind('20:30');
        $this->assertSame([], $sent);
        $this->day($user, 0, complete: false);
        $remind('19:15');
        $this->assertSame([[$user->id, '1 von 5 guten Dingen']], $sent);

        JournalEntry::sole()->update(['successes' => self::FIVE, 'learned' => 'Etwas']);
        $remind('19:15');
        $this->assertCount(1, $sent);

        // The other settings of the focus area stay.
        $user->refresh()->forceFill(['focus_data' => ['values' => ['Mut']] + $user->focus_data])->save();
        SuccessJournal::saveReminder($user, false, '19:15');
        $this->assertSame(['Mut'], $user->fresh()->focus_data['values']);
        $this->assertFalse(SuccessJournal::reminder($partner)['on']);
    }

    public function test_successes_are_read_again_and_stay_private(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->travelTo(today()->startOfWeek()->addDays(2)->setTime(12, 0));
        $this->day($user, 0);
        JournalEntry::create(['user_id' => $user->id, 'date' => today()->subWeek()->toDateString(), 'successes' => ['Alte Sache']]);
        $this->actingAs($user);
        Volt::test('journal.index', ['tab' => 'successes'])->set('tab', 'successes')->assertSee('Gelacht')->assertDontSee('Alte Sache')->assertSee('5 gute Dinge')
            ->call('shiftSuccesses', -1)->assertSee('Alte Sache')->assertDontSee('Gelacht');
        $this->get(route('dashboard'))->assertOk()->assertSee('Für heute geschafft');
        $this->get(route('tasks.day'))->assertOk()->assertSee('Erfolgsjournal');

        $this->actingAs($this->addMemberTo($household));
        Volt::test('journal.index')->set('tab', 'successes')->assertDontSee('Gelacht');
        $this->get(route('tasks.day'))->assertOk()->assertDontSee('Für heute geschafft');
    }

    public function test_the_app_writes_reads_and_sets_the_reminder(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->withToken(ApiToken::issue($user, 'iPhone'));
        $day = today()->toDateString();

        $this->putJson("/api/v1/journal/{$day}", ['successes' => [' Fertig ', '', 'Gelaufen', '', '']])->assertOk()
            ->assertJsonPath('data.successes', ['Fertig', '', 'Gelaufen'])->assertJsonPath('data.success_done', false);
        $this->getJson('/api/v1/journal')->assertOk()->assertJsonPath('data.success.filled', 2)->assertJsonPath('data.success.reminder', ['on' => true, 'at' => '20:30']);
        $this->putJson("/api/v1/journal/{$day}", ['successes' => self::FIVE, 'learned' => 'Pausen helfen'])->assertOk()->assertJsonPath('data.success_done', true);
        $this->putJson("/api/v1/journal/{$day}", ['successes' => [...self::FIVE, 'Sechs']])->assertUnprocessable();
        $this->putJson('/api/v1/journal/success/reminder', ['on' => true, 'at' => '21:00'])->assertOk()->assertJsonPath('data.reminder.at', '21:00')->assertJsonPath('data.streak', 1);
        $this->putJson('/api/v1/journal/success/reminder', ['on' => true, 'at' => '25:00'])->assertUnprocessable();
        $this->postJson("/api/v1/journal/{$day}/learning")->assertOk()->assertJsonPath('data.added', true);
        $this->postJson("/api/v1/journal/{$day}/learning")->assertOk()->assertJsonPath('data.added', false);
        $this->getJson('/api/v1/journal/success')->assertOk()->assertJsonPath('data.done', true);

        JournalEntry::create(['user_id' => $user->id, 'date' => today()->subMonthNoOverflow()->toDateString(), 'successes' => ['Alte Sache']]);
        $this->getJson('/api/v1/journal/successes?period=week')->assertOk()->assertJsonPath('data.good', 5)->assertJsonPath('data.complete', 1)->assertJsonPath('data.days.0.learned', 'Pausen helfen')->assertJsonCount(1, 'data.days');
        $this->getJson('/api/v1/journal/successes?period=month&back=1')->assertOk()->assertJsonPath('data.days.0.successes', ['Alte Sache']);
        $this->getJson('/api/v1/journal/successes?period=year')->assertUnprocessable();
    }
}
