<?php

namespace Tests\Feature;

use App\Models\MailAccount;
use App\Models\MailDraft;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The shared inbox of several mail accounts, their colours and folders (web and app).
 */
class MailSharedInboxTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private MailAccount $private;

    private MailAccount $work;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $household] = $this->memberWithHousehold();
        $owner = ['user_id' => $this->user->id, 'household_id' => $household->id];
        $this->private = MailAccount::factory()->create($owner + ['label' => 'Privat', 'color' => '#10b981', 'signature' => 'Gruß privat']);
        $this->work = MailAccount::factory()->create($owner + ['label' => 'Verein', 'color' => '#ef4444', 'signature' => 'Gruß Verein']);

        // Another member of the same household: must never show up.
        $other = $this->addMemberTo($household);
        $foreign = MailAccount::factory()->create(['user_id' => $other->id, 'household_id' => $household->id, 'label' => 'Fremd']);
        $this->mail($foreign, 'Fremde Mail');
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function mail(MailAccount $account, string $subject, array $with = []): MailMessage
    {
        return MailMessage::factory()->create($with + ['mail_account_id' => $account->id, 'folder' => 'INBOX', 'subject' => $subject, 'is_read' => false]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_the_shared_inbox_mixes_all_own_inboxes_by_date(): void
    {
        $this->mail($this->private, 'Älteste', ['date' => now()->subDays(3)]);
        $this->mail($this->work, 'Mittlere', ['date' => now()->subDays(2)]);
        $this->mail($this->private, 'Neueste', ['date' => now()->subDay()]);
        $this->mail($this->work, 'Gesendet', ['folder' => 'Sent']);
        $this->actingAs($this->user);

        Volt::test('mail.index')
            ->assertSeeInOrder(['Neueste', 'Mittlere', 'Älteste'])->assertDontSee('Gesendet')->assertDontSee('Fremde Mail')
            ->assertSee('background-color: #10b981', false)->assertSee('background-color: #ef4444', false)
            ->call('selectAccount', $this->work->id)->assertSee('Mittlere')->assertDontSee('Neueste')
            ->call('openFolder', 'Sent', $this->work->id)->assertSee('Gesendet')->assertDontSee('Mittlere')
            ->call('selectAll')->assertSet('folder', 'INBOX')->assertSee('Neueste')->assertSee('Mittlere');
    }

    public function test_the_same_conversation_in_two_accounts_stays_two_rows(): void
    {
        $this->mail($this->private, 'Rundmail', ['thread_key' => 'x']);
        $this->mail($this->work, 'Rundmail', ['thread_key' => 'x']);

        $this->getJson('/api/v1/mail/messages', $this->headers())->assertOk()->assertJsonCount(2, 'data.threads')->assertJsonPath('data.threads.0.count', 1);
    }

    public function test_actions_in_the_shared_inbox_use_the_server_of_the_mails_account(): void
    {
        $this->work->update(['imap_host' => 'imap.verein.example']);
        $message = $this->mail($this->work, 'Einladung');
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open')->once()->withArgs(fn (array $config): bool => $config['host'] === 'imap.verein.example');
            $mailbox->shouldReceive('selectFolder')->once()->andReturn(['exists' => 1, 'uidvalidity' => 1, 'uidnext' => 2]);
            $mailbox->shouldReceive('uidMove')->once();
            $mailbox->shouldReceive('logout')->once();
        });
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('open', $message->id)->assertSet('openId', $message->id)->call('archive', $message->id);
        $this->assertModelMissing($message);
    }

    public function test_a_mail_of_another_member_cannot_be_opened(): void
    {
        $foreign = MailMessage::query()->whereNotIn('mail_account_id', [$this->private->id, $this->work->id])->firstOrFail();
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('open', $foreign->id)->assertSet('openId', null);
        $this->assertFalse($foreign->fresh()->is_read);
    }

    public function test_a_reply_is_sent_from_the_mails_account_and_the_sender_can_be_switched(): void
    {
        $message = $this->mail($this->work, 'Frage');
        $this->mock(MailSender::class, fn (MockInterface $sender) => $sender->shouldReceive('send')->once()->withArgs(fn (MailAccount $account): bool => $account->id === $this->private->id));
        $this->actingAs($this->user);

        $component = Volt::test('mail.index')->call('reply', $message->id)->assertSet('composeAccountId', $this->work->id);
        $this->assertStringContainsString('Gruß Verein', $component->get('composeBody'));

        $component->call('sendFrom', $this->private->id);
        $this->assertStringContainsString('Gruß privat', $component->get('composeBody'));
        $this->assertStringNotContainsString('Gruß Verein', $component->get('composeBody'));
        $component->set('composeTo', 'a@example.com')->call('sendMail')->assertHasNoErrors();
    }

    public function test_syncing_all_accounts_goes_on_after_an_error(): void
    {
        $this->mock(MailSync::class, function (MockInterface $sync) {
            $sync->shouldReceive('syncAccount')->twice()->andReturnUsing(fn (MailAccount $account): int => $account->label === 'Privat' ? throw new RuntimeException('Zeitüberschreitung') : 2);
        });
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('syncNow')->assertSee('Privat – Zeitüberschreitung');
        $this->assertSame('Zeitüberschreitung', $this->private->fresh()->last_error);
        $this->assertNull($this->work->fresh()->last_error);
    }

    public function test_the_colour_can_be_changed_and_must_be_a_hex_colour(): void
    {
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('editAccount', $this->work->id)->assertSet('aColor', '#ef4444')
            ->set('aColor', '#123ABC')->call('saveAccount')->assertHasNoErrors()->assertSet('selectedAccountId', null);
        $this->assertSame('#123abc', $this->work->fresh()->color);

        Volt::test('mail.index')->call('editAccount', $this->work->id)->set('aColor', 'red;background:url(x)')->call('saveAccount')->assertHasErrors('aColor');
        $this->assertSame('#123abc', $this->work->fresh()->color);
    }

    public function test_a_new_account_gets_an_unused_colour(): void
    {
        $account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->private->household_id]);

        $this->assertContains($account->color, MailAccount::COLORS);
        $this->assertNotContains($account->color, ['#10b981', '#ef4444']);
    }

    public function test_the_app_gets_the_shared_inbox_colours_and_folders(): void
    {
        $this->mail($this->private, 'Privatpost', ['date' => now()->subHour()]);
        $this->mail($this->work, 'Vereinspost', ['date' => now()]);
        $this->mail($this->work, 'Altes Protokoll', ['folder' => 'Archive']);
        $headers = $this->headers();

        $this->getJson('/api/v1/mail/accounts', $headers)->assertOk()
            ->assertJsonPath('data.colors', MailAccount::COLORS)->assertJsonPath('data.accounts.1.color', '#ef4444')->assertJsonPath('data.accounts.1.unread', 1)
            ->assertJsonPath('data.accounts.1.folders', [['name' => 'INBOX', 'unread' => 1], ['name' => 'Archive', 'unread' => 1]]);

        $this->getJson('/api/v1/mail/messages?limit=1', $headers)->assertOk()->assertJsonPath('data.more', true)
            ->assertJsonPath('data.threads.0.subject', 'Vereinspost')->assertJsonPath('data.threads.0.account_id', $this->work->id);
        $this->getJson('/api/v1/mail/messages?limit=50', $headers)->assertOk()->assertJsonCount(2, 'data.threads');
        $this->getJson('/api/v1/mail/messages?q=protokoll', $headers)->assertOk()->assertJsonCount(1, 'data.threads')->assertJsonPath('data.threads.0.folder', 'Archive');
    }

    public function test_the_app_saves_a_colour_and_older_versions_keep_it(): void
    {
        $headers = $this->headers();
        $data = ['label' => 'Verein', 'provider' => 'generic_imap', 'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'validate_cert' => true, 'username' => 'me@example.com'];
        $url = "/api/v1/mail/accounts/{$this->work->id}";

        $this->putJson($url, $data + ['color' => '#0ea5e9'], $headers)->assertOk()->assertJsonPath('data.color', '#0ea5e9');
        $this->putJson($url, $data, $headers)->assertOk()->assertJsonPath('data.color', '#0ea5e9');
        $this->putJson($url, $data + ['color' => 'blau'], $headers)->assertStatus(422);
    }

    public function test_the_app_lists_all_drafts_and_can_move_one_to_another_sender(): void
    {
        $headers = $this->headers();
        $id = $this->postJson("/api/v1/mail/accounts/{$this->work->id}/drafts", ['to' => 'a@example.com', 'subject' => 'Entwurf'], $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/mail/drafts', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.account_id', $this->work->id);

        $this->postJson("/api/v1/mail/accounts/{$this->private->id}/drafts", ['id' => $id, 'subject' => 'Entwurf 2'], $headers)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('data.account_id', $this->private->id);
        $this->assertSame(1, MailDraft::count());
    }
}
