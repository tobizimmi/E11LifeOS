<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailWait;
use App\Models\User;
use App\Support\QuickCapture;
use App\Support\Today\DayLoad;
use App\Support\Today\Decisions;
use App\Support\Today\Replan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class TodayDecisionsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday.
        Carbon::setTestNow('2026-12-02 09:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function task(string $title, string $due, ?int $minutes = null): Item
    {
        $task = QuickCapture::task($this->user, $this->household->id, $title, $due);
        $task->forceFill(['estimate_minutes' => $minutes])->save();

        return $task;
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        return array_column(Decisions::for($this->user, $this->household->id)['entries'], 'key');
    }

    public function test_only_what_needs_a_decision_is_listed_and_every_action_works(): void
    {
        $task = $this->task('Paket abholen', '2026-12-02');
        $this->task('Reifen wechseln', '2026-12-09');
        QuickCapture::inbox($this->user, $this->household->id, 'Idee');
        $account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id]);
        MailMessage::factory()->create(['mail_account_id' => $account->id, 'folder' => 'INBOX', 'is_read' => false, 'category' => 'personal']);
        MailMessage::factory()->create(['mail_account_id' => $account->id, 'folder' => 'INBOX', 'is_read' => false, 'category' => 'newsletter']);
        $wait = MailWait::create(['mail_account_id' => $account->id, 'message_id' => 'a@x', 'recipients' => ['amt@example.com'], 'subject' => 'Antrag', 'sent_at' => now()->subWeek(), 'remind_at' => now()->subHour()]);
        $this->assertSame(['task:'.$task->id, 'wait:'.$wait->id, 'mail', 'inbox'], $this->keys());

        $page = Volt::test('dashboard')->call('loadWidgets')->assertSee('Das braucht dich heute')->assertSee('1 neue persönliche Mail')
            ->call('decide', 'mail', 'later')->call('decide', 'wait:'.$wait->id, 'done')->call('decide', 'task:'.$task->id, 'tomorrow')->assertDispatched('toast');
        $this->assertSame(['inbox'], $this->keys());
        $this->assertSame('2026-12-03', $task->refresh()->dueDate());
        $page->call('decide', 'task:999', 'done')->call('decide', 'unsinn', 'done');

        // Put off until tomorrow, not forever.
        $this->travelTo('2026-12-03 08:00:00');
        $this->assertSame(['task:'.$task->id, 'mail', 'inbox'], $this->keys());
        Volt::test('dashboard')->call('decide', 'task:'.$task->id, 'done');
        $this->assertTrue((bool) $task->refresh()->done);
    }

    public function test_tasks_of_others_and_private_ones_stay_out(): void
    {
        $other = User::factory()->create(['name' => 'Kim']);
        $this->household->members()->create(['user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        $private = QuickCapture::task($other, $this->household->id, 'Geheim', '2026-12-02', private: true);
        QuickCapture::task($this->user, $this->household->id, 'Für dich @Kim', '2026-12-02');

        $this->assertSame([], $this->keys());
        $this->assertNull(Decisions::decide($this->user, $this->household->id, 'task:'.$private->id, 'done'));
        $this->assertCount(2, Decisions::for($other, $this->household->id)['entries']);
    }

    public function test_overdue_tasks_are_spread_over_the_week_and_can_be_taken_back(): void
    {
        $tasks = collect(range(1, 7))->map(fn (int $number): Item => $this->task('Alt '.$number, '2026-11-2'.$number, 60));
        $this->task('Heute schon voll', '2026-12-02', 120);
        $this->assertContains('replan', $this->keys());

        $days = Replan::suggest($this->user, $this->household->id)->pluck('date', 'task.id');
        $this->assertCount(7, $days);
        $this->assertNotContains('2026-12-02', $days->all());
        // Two hours on a weekday: two tasks of an hour; more at the weekend, but never more than three.
        $this->assertSame(['2026-12-03' => 2, '2026-12-04' => 2, '2026-12-05' => 3], $days->countBy()->all());

        $page = Volt::test('tasks.replan')->call('show')->assertSee('Alt 1')->set('days.'.$tasks[0]->id, '')->set('days.'.$tasks[1]->id, '1999-01-01')->call('apply')->assertDispatched('task-updated');
        $this->assertNull($tasks[0]->refresh()->dueDate());
        $this->assertSame('2026-11-22', $tasks[1]->refresh()->dueDate());
        $this->assertSame('2026-12-04', $tasks[2]->refresh()->dueDate());
        $this->assertSame(1, $tasks[2]->postponed());

        $page->call('undoPlan');
        $this->assertSame(['2026-11-21', '2026-11-23', 0], [$tasks[0]->refresh()->dueDate(), $tasks[2]->refresh()->dueDate(), $tasks[2]->postponed()]);
    }

    public function test_a_day_that_is_too_full_is_relieved(): void
    {
        $this->task('Wichtig !hoch', '2026-12-02', 90);
        $small = $this->task('Kann warten !niedrig', '2026-12-02', 60);
        $this->assertSame('replan', $this->keys()[0]);
        $this->assertSame([$small->id], Replan::suggest($this->user, $this->household->id)->pluck('task.id')->all());

        Volt::test('tasks.replan')->call('show')->call('setMinutes', 'weekday', '180')->call('setMinutes', 'weekday', '7');
        $this->assertSame(180, DayLoad::minutes($this->user->refresh())['weekday']);
        $this->assertNotContains('replan', $this->keys());
    }

    public function test_after_three_postponements_the_app_asks_what_would_help(): void
    {
        $other = User::factory()->create(['name' => 'Kim']);
        $this->household->members()->create(['user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        $task = $this->task('Keller aufräumen', '2026-12-02');

        foreach ([3, 4, 5] as $day) {
            Volt::test('tasks.index')->call('postpone', $task->id);
            $this->travelTo("2026-12-0{$day} 09:00:00");
        }

        $this->assertSame(3, $task->refresh()->postponed());
        $entry = collect(Decisions::for($this->user, $this->household->id)['entries'])->firstWhere('key', 'task:'.$task->id);
        $this->assertSame(['done', 'rethink'], array_column($entry['actions'], 'do'));

        Volt::test('tasks.replan')->call('show', $task->id)->assertSee('Schon 3-mal verschoben')->call('handOver', $task->id, 999)->call('handOver', $task->id, $other->id)->assertSet('open', false);
        $this->assertSame(0, $task->refresh()->postponed());
        $this->assertNotContains('task:'.$task->id, $this->keys());

        // Editing the date of a task that is not due yet is planning, not postponing.
        $later = $this->task('Später', '2026-12-10');
        Replan::move($later, '2026-12-20');
        $this->assertSame(0, $later->refresh()->postponed());
    }

    public function test_a_single_move_is_taken_back_but_not_for_tasks_of_others(): void
    {
        $task = $this->task('Paket abholen', '2026-12-02');
        $undo = Replan::move($task, '2026-12-03');
        Volt::test('tasks.replan')->call('undoMove', $undo);
        $this->assertSame(['2026-12-02', 0], [$task->refresh()->dueDate(), $task->postponed()]);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('tasks.replan')->call('undoMove', ['id' => $task->id, 'due' => '2026-01-01'])->call('done', $task->id)->call('remove', $task->id);
        $this->assertSame('2026-12-02', $task->refresh()->dueDate());
        $this->assertFalse((bool) $task->done);
    }

    public function test_an_inbox_entry_comes_back_after_deleting(): void
    {
        $entry = QuickCapture::inbox($this->user, $this->household->id, 'Idee für #Garten', private: true);
        Volt::test('inbox.index')->call('delete', $entry->id)->assertDispatched('toast')->call('undoDelete')->call('undoDelete')->assertSee($entry->title);
        $back = Item::query()->ofType(Item::TYPE_INBOX)->sole();
        $this->assertTrue($back->isPrivate());
        $this->assertSame(1, $back->tags()->count());
    }

    public function test_an_inbox_entry_turned_into_a_task_goes_back(): void
    {
        $entry = QuickCapture::inbox($this->user, $this->household->id, 'Klempner anrufen');
        $page = Volt::test('inbox.index')->call('convertToTodo', $entry->id);
        $this->assertSame(Item::TYPE_TODO, $entry->refresh()->type);
        $page->call('undoTask')->call('undoTask')->assertSee('Klempner anrufen');
        $this->assertSame(Item::TYPE_INBOX, $entry->refresh()->type);
    }

    public function test_decisions_and_plan_in_the_app(): void
    {
        $old = $this->task('Alt', '2026-11-20');
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/today', $headers)->assertOk()->assertJsonPath('data.decisions.entries.0.key', 'replan');
        $date = $this->getJson('/api/v1/today/plan', $headers)->assertOk()->assertJsonPath('data.0.task_id', $old->id)->json('data.0.date');
        $this->postJson('/api/v1/today/plan', ['tasks' => [['id' => $old->id, 'date' => $date]]], $headers)->assertOk()->assertJsonPath('data.undo.0.due', '2026-11-20');
        $this->postJson('/api/v1/today/decide', ['key' => 'task:'.$old->id, 'action' => 'done'], $headers)->assertOk();
        $this->postJson('/api/v1/today/decide', ['key' => 'task:9999', 'action' => 'done'], $headers)->assertNotFound();
        $this->postJson('/api/v1/today/decide', ['key' => 'x; drop', 'action' => 'done'], $headers)->assertUnprocessable();
        $this->assertTrue((bool) $old->refresh()->done);
    }
}
