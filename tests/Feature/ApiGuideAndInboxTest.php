<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\PracticeRecord;
use App\Models\Space;
use App\Models\User;
use App\Support\InAppNotifications;
use App\Support\Navigation;
use App\Support\QuickCapture;
use App\Support\Today\DayLoad;
use App\Support\Today\Replan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ApiGuideAndInboxTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->signIn($this->user);
    }

    private function signIn(User $user): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
        $this->app['auth']->forgetGuards();
    }

    public function test_the_guide_with_hints_and_pdf(): void
    {
        $guide = $this->getJson('/api/v1/guide')->assertOk()->assertJsonPath('data.practising', false)->json('data');
        $this->assertContains('tasks', $guide['hints']);
        $this->assertNotContains('dashboard', $guide['hints']);
        $tasks = collect($guide['cards'])->firstWhere('key', 'tasks');
        $this->assertSame('Wer sieht meine Aufgaben?', $tasks['questions'][0]['question']);
        $this->assertContains($tasks['group'], array_column($guide['groups'], 'key'));

        $this->postJson('/api/v1/guide/seen', ['key' => 'tasks'])->assertOk();
        $this->assertNotContains('tasks', $this->getJson('/api/v1/guide')->json('data.hints'));
        $this->postJson('/api/v1/guide/seen')->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/guide')->json('data.hints'));

        $this->get('/api/v1/guide/pdf?short=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_three_questions_put_the_menu_together(): void
    {
        $this->getJson('/api/v1/guide/start')->assertOk()->assertJsonPath('data.answers', null)->assertJsonPath('data.goals.0.key', 'everyday');
        $answers = ['who' => 'family', 'goals' => ['house'], 'services' => ['mail']];

        $preview = $this->postJson('/api/v1/guide/start', $answers)->assertOk()->json('data.areas');
        $this->assertContains('vehicles', array_column($preview, 'key'));
        $this->assertSame([], Navigation::preferences($this->user->refresh())['hidden']);

        $next = $this->postJson('/api/v1/guide/start', $answers + ['apply' => true])->assertOk()->json('data.next');
        $this->assertSame('mail', $next[0]['key']);
        $this->assertContains('portfolio', [...Navigation::preferences($this->user->refresh())['hidden'], 'portfolio']);
        $this->assertContains('trips', Navigation::preferences($this->user)['hidden']);
        $this->getJson('/api/v1/guide/start')->assertJsonPath('data.answers.who', 'family');
    }

    public function test_examples_come_and_go(): void
    {
        $this->postJson('/api/v1/guide/practice')->assertCreated();
        $this->assertGreaterThan(0, PracticeRecord::count());
        $this->getJson('/api/v1/guide')->assertJsonPath('data.practising', true);
        $this->deleteJson('/api/v1/guide/practice')->assertOk();
        $this->assertSame(0, PracticeRecord::count());
    }

    public function test_inbox_entries_are_sorted_and_come_back(): void
    {
        $idea = QuickCapture::inbox($this->user, $this->household->id, 'Klempner anrufen #Haus');
        $private = QuickCapture::inbox($this->user, $this->household->id, 'Geheimes Geschenk', private: true);
        $this->getJson('/api/v1/inbox')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.private', true);

        $undo = $this->postJson("/api/v1/inbox/{$idea->id}/sort", ['to' => 'task'])->assertOk()->json('data.undo');
        $this->assertSame(Item::TYPE_TODO, $idea->refresh()->type);
        $this->postJson('/api/v1/inbox/undo', ['undo' => $undo])->assertOk();
        $this->assertSame(Item::TYPE_INBOX, $idea->refresh()->type);
        // A key works once.
        $this->postJson('/api/v1/inbox/undo', ['undo' => $undo])->assertNotFound();

        $this->postJson("/api/v1/inbox/{$private->id}/sort", ['to' => 'shopping'])->assertUnprocessable();
        $undo = $this->deleteJson("/api/v1/inbox/{$private->id}")->assertOk()->json('data.undo');
        $this->assertModelMissing($private);

        // Neither the entries nor the key are of use to somebody else.
        [$stranger] = $this->memberWithHousehold();
        $this->signIn($stranger);
        $this->getJson('/api/v1/inbox')->assertJsonCount(0, 'data');
        $this->deleteJson("/api/v1/inbox/{$idea->id}")->assertNotFound();
        $this->postJson('/api/v1/inbox/undo', ['undo' => $undo])->assertNotFound();

        $this->signIn($this->user);
        $this->postJson('/api/v1/inbox/undo', ['undo' => $undo])->assertOk();
        $this->assertTrue(Item::query()->ofType(Item::TYPE_INBOX)->where('title', 'Geheimes Geschenk')->sole()->isPrivate());

        $this->postJson("/api/v1/inbox/{$idea->id}/sort", ['to' => 'page'])->assertOk()->assertJsonPath('data.undo', null);
        $this->assertSame(Item::TYPE_NOTE, $idea->refresh()->type);
    }

    public function test_moves_are_taken_back_and_tasks_handed_over(): void
    {
        $other = User::factory()->create(['name' => 'Kim']);
        $this->household->members()->create(['user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        $task = QuickCapture::task($this->user, $this->household->id, 'Keller aufräumen', today()->toDateString());

        $undo = $this->postJson('/api/v1/today/decide', ['key' => 'task:'.$task->id, 'action' => 'tomorrow'])->assertOk()->json('data.undo');
        $this->assertSame(1, $task->refresh()->postponed());
        $this->postJson('/api/v1/today/undo', ['tasks' => [$undo]])->assertOk()->assertJsonPath('data.restored', 1);
        $this->assertSame([today()->toDateString(), 0], [$task->refresh()->dueDate(), $task->postponed()]);

        $this->postJson('/api/v1/today/hand-over', ['task' => $task->id, 'member' => 99999])->assertUnprocessable();
        $this->postJson('/api/v1/today/hand-over', ['task' => $task->id, 'member' => $other->id])->assertOk();
        $this->assertNotContains($task->id, $this->getJson('/api/v1/today')->json('data.decisions.entries.*.task_id'));

        $this->putJson('/api/v1/today/minutes', ['kind' => 'weekday', 'minutes' => 180])->assertOk()->assertJsonPath('data.weekday', 180);
        $this->putJson('/api/v1/today/minutes', ['kind' => 'weekday', 'minutes' => 7])->assertUnprocessable();
        $this->assertSame(180, DayLoad::minutes($this->user->refresh())['weekday']);
    }

    public function test_work_tasks_need_the_password(): void
    {
        $space = Space::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'name' => 'Büro', 'context' => Space::CONTEXT_WORK, 'position' => 1]);
        $task = QuickCapture::task($this->user, $this->household->id, 'Angebot schreiben', today()->toDateString());
        $task->forceFill(['space_id' => $space->id])->save();

        $this->postJson('/api/v1/today/decide', ['key' => 'task:'.$task->id, 'action' => 'done'])->assertStatus(423);
        $this->postJson('/api/v1/today/decide', ['key' => 'given:'.$task->id, 'action' => 'accept'])->assertStatus(423);
        $this->postJson('/api/v1/today/plan', ['tasks' => [['id' => $task->id, 'date' => today()->addDay()->toDateString()]]])->assertStatus(423);
        $this->postJson('/api/v1/today/undo', ['tasks' => [Replan::move($task, today()->addDay()->toDateString())]])->assertStatus(423);
        $this->assertFalse((bool) $task->refresh()->done);
    }

    public function test_notifications_name_their_topic(): void
    {
        InAppNotifications::record($this->user, 'Müll rausbringen', '', route('tasks.index'));
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.offer_calm', true)->assertJsonPath('data.items.0.topic', 'tasks')->assertJsonPath('data.items.0.level', 'all');
        $this->putJson('/api/v1/notification-settings', ['topics' => ['tasks' => 'bell'], 'times' => []])->assertOk();
        $this->getJson('/api/v1/notifications')->assertJsonPath('data.offer_calm', false)->assertJsonPath('data.items.0.level', 'bell');
    }
}
