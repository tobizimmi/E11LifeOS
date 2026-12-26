<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Models\MailRule;
use App\Models\MailWait;
use App\Models\User;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Several mails at once, taking things back, newsletters and older mails for the mobile app.
 */
class ApiMailBatchTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'archive_folder' => 'Archiv']);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function mail(string $subject, array $with = []): MailMessage
    {
        $message = MailMessage::factory()->create($with + ['mail_account_id' => $this->account->id, 'folder' => 'INBOX', 'subject' => $subject, 'from_address' => 'info@firma.example', 'from_name' => 'Firma', 'date' => now()->subHour()]);
        app(MailSorter::class)->sort($message, $this->account);

        return $message;
    }

    public function test_several_mails_are_marked_and_taken_back_but_never_those_of_others(): void
    {
        $first = $this->mail('Eins', ['thread_key' => 'a']);
        $older = $this->mail('Eins, früher', ['thread_key' => 'a', 'date' => now()->subDays(2)]);
        $second = $this->mail('Zwei', ['mark' => 'later']);
        $foreign = MailMessage::factory()->create(['mark' => 'later']);
        $ids = [$first->id, $second->id, $foreign->id];

        $undo = $this->postJson('/api/v1/mail/messages/bulk', ['ids' => $ids, 'action' => 'unimportant'])->assertOk()->assertJsonPath('data.done', 2)->json('data.undo');
        $this->assertSame(['unimportant', 'unimportant', 'unimportant'], [$first->refresh()->mark->value, $older->refresh()->mark->value, $second->refresh()->mark->value]);
        $this->assertSame('later', $foreign->refresh()->mark->value);

        $this->postJson('/api/v1/mail/marks/undo', ['items' => [...$undo, ['id' => $foreign->id, 'mark' => null, 'task' => null]]])->assertOk();
        $this->assertNull($first->refresh()->mark);
        $this->assertSame('later', $second->refresh()->mark->value);
        $this->assertSame('later', $foreign->refresh()->mark->value);

    }

    public function test_taking_back_a_single_todo_removes_its_task(): void
    {
        $mail = $this->mail('Angebot');
        $undo = $this->postJson("/api/v1/mail/messages/{$mail->id}/mark", ['mark' => 'todo', 'due' => 'tomorrow'])->assertOk()->json('data.undo');
        $this->getJson("/api/v1/mail/messages/{$mail->id}")->assertJsonPath('data.task_done', false)->assertJsonPath('data.task_due', today()->addDay()->toDateString());
        $this->assertSame(1, Item::query()->where('type', Item::TYPE_TODO)->count());

        $this->postJson('/api/v1/mail/marks/undo', ['items' => $undo])->assertOk();
        $this->assertSame(0, Item::query()->where('type', Item::TYPE_TODO)->count());
        $this->assertNull($mail->refresh()->mark);
    }

    public function test_several_mails_are_deleted_with_their_conversation_and_brought_back(): void
    {
        $first = $this->mail('Eins', ['thread_key' => 'a', 'uid' => 1, 'message_id' => 'eins@x.example']);
        $older = $this->mail('Eins, früher', ['thread_key' => 'a', 'uid' => 2, 'message_id' => 'frueher@x.example']);
        $stays = $this->mail('Bleibt', ['uid' => 3]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->once()->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once()->withArgs(fn (array $uids, string $folder): bool => collect($uids)->sort()->values()->all() === [1, 2] && $folder === 'Trash');
            $mailbox->shouldReceive('uidSearchMessageId')->twice()->andReturn([8]);
            $mailbox->shouldReceive('uidMove')->once()->with([8], 'INBOX');
        });

        $moves = $this->postJson('/api/v1/mail/messages/bulk', ['ids' => [$first->id], 'action' => 'trash'])->assertOk()->assertJsonPath('data.done', 2)->assertJsonPath('data.errors', [])->json('data.moves');
        $this->assertCount(2, $moves);
        $this->assertModelMissing($older);
        $this->assertModelExists($stays);

        $foreign = MailMove::create(['mail_account_id' => MailAccount::factory()->create()->id, 'message_id' => 'f@x.example', 'from_folder' => 'INBOX', 'to_folder' => 'Archiv', 'sender' => 'x', 'automatic' => false]);
        $this->postJson('/api/v1/mail/moves/undo', ['ids' => [...$moves, $foreign->id]])->assertOk()->assertJsonPath('data.restored', 2);
        $this->assertNull($foreign->refresh()->undone_at);
    }

    public function test_a_mailbox_that_fails_is_named(): void
    {
        $mail = $this->mail('Eins', ['uid' => 1]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open')->andThrow(new \RuntimeException('keine Verbindung'));
            $mailbox->shouldReceive('logout');
        });

        $this->postJson('/api/v1/mail/messages/bulk', ['ids' => [$mail->id], 'action' => 'archive'])->assertOk()->assertJsonPath('data.done', 0)
            ->assertJsonPath('data.errors.0', $this->account->label.': keine Verbindung');
        $this->assertModelExists($mail);
    }

    public function test_a_finished_todo_completes_its_task_and_leaves_the_inbox(): void
    {
        $mail = $this->mail('Rechnung prüfen', ['uid' => 5]);
        $task = $this->postJson("/api/v1/mail/messages/{$mail->id}/mark", ['mark' => 'todo'])->json('data.task_id');
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once()->with([5], 'Archiv');
        });

        $this->postJson("/api/v1/mail/messages/{$mail->id}/finish")->assertOk()->assertJsonPath('data.done', 1);
        $this->assertTrue((bool) Item::find($task)->done);
        $this->assertModelMissing($mail);
        $this->postJson('/api/v1/mail/messages/'.MailMessage::factory()->create(['mark' => 'todo'])->id.'/finish')->assertNotFound();
    }

    public function test_newsletters_and_unimportant_mails_are_archived_but_starred_ones_stay(): void
    {
        $list = ['unsubscribe' => '<https://shop.example/off>', 'from_address' => 'news@shop.example', 'from_name' => 'Shop'];
        $letter = $this->mail('Angebote', $list + ['uid' => 1]);
        $starred = $this->mail('Gutschein', $list + ['uid' => 2, 'is_flagged' => true]);
        $unimportant = $this->mail('Egal', ['uid' => 3, 'mark' => 'unimportant']);
        $sender = $this->getJson('/api/v1/mail/newsletters')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.count', 2)->assertJsonPath('data.0.url', 'https://shop.example/off')->json('data.0');
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once()->with([1], 'Archiv');
            $mailbox->shouldReceive('uidMove')->once()->with([3], 'Archiv');
        });

        $this->postJson('/api/v1/mail/newsletters/archive', ['hash' => $sender['hash']])->assertOk()->assertJsonPath('data.done', 1);
        $this->postJson('/api/v1/mail/unimportant/archive')->assertOk()->assertJsonPath('data.done', 1);
        $this->assertModelMissing($letter);
        $this->assertModelMissing($unimportant);
        $this->assertModelExists($starred);
    }

    public function test_older_mails_and_the_view_in_groups(): void
    {
        $this->mock(MailSync::class, fn (MockInterface $sync) => $sync->shouldReceive('backfill')->once()->andReturn(['stored' => 50, 'left' => 120]));
        $this->postJson("/api/v1/mail/sorting/accounts/{$this->account->id}/older")->assertOk()->assertJsonPath('data.left', 120);
        $this->postJson('/api/v1/mail/sorting/accounts/'.MailAccount::factory()->create()->id.'/older')->assertNotFound();

        $this->getJson('/api/v1/mail/sorting')->assertOk()->assertJsonPath('data.grouped', true)->assertJsonCount(4, 'data.fields')->assertJsonCount(count(MailRule::ACTIONS), 'data.actions')->assertJsonPath('data.accounts.0.preview', []);
        $this->putJson('/api/v1/mail/sorting/grouped', ['grouped' => false])->assertOk();
        $this->getJson('/api/v1/mail/messages')->assertOk()->assertJsonPath('data.grouped', false);
    }

    public function test_a_wait_names_the_sent_mail_to_follow_up_on(): void
    {
        $sent = $this->mail('Frage', ['folder' => 'Sent', 'message_id' => 'frage@x.example', 'to_addresses' => 'amt@example.org']);
        $this->postJson("/api/v1/mail/messages/{$sent->id}/wait", ['days' => 3])->assertCreated()->assertJsonPath('data.message_id', $sent->id);
        $this->getJson('/api/v1/mail/waits')->assertOk()->assertJsonPath('data.0.message_id', $sent->id);
        $this->assertSame(1, MailWait::count());
    }
}
