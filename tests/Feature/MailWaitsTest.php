<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailWait;
use App\Models\User;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailWaits;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class MailWaitsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-02 09:30:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'username' => 'ich@example.com', 'smtp_host' => 'smtp.example.com']);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function received(array $with): void
    {
        $message = MailMessage::factory()->create($with + ['mail_account_id' => $this->account->id, 'from_address' => 'amt@example.com', 'date' => now()]);
        app(MailSorter::class)->sort($message, $this->account);
    }

    private function wait(int $days = 3): MailWait
    {
        return MailWaits::expect($this->account, '<frage_1@example.com>', 'Amt <Amt@example.com>', 'Antrag', $days);
    }

    public function test_an_answer_ends_the_wait(): void
    {
        $wait = $this->wait();
        $this->received(['subject' => 'Automatische Antwort: Antrag', 'in_reply_to' => 'frage_1@example.com']);
        $this->received(['subject' => 'Newsletter Dezember']);
        $this->received(['subject' => 'AW: Antrag', 'date' => now()->subWeek()]);
        $this->received(['subject' => 'AW: Antrag', 'references_ids' => 'frageX1@example.com', 'from_address' => 'jemand@example.org']);
        $this->assertNull(MailWaits::answer($wait));

        $this->received(['subject' => 'Ihr Anliegen', 'references_ids' => 'start@example.com frage_1@example.com', 'from_address' => 'kollegin@example.com']);
        $this->artisan('mail:sort')->assertSuccessful();
        $this->assertModelMissing($wait);
    }

    public function test_an_answer_is_also_recognised_when_the_server_changed_the_id(): void
    {
        $wait = $this->wait();
        $this->received(['subject' => 'Re: AW: Antrag', 'in_reply_to' => 'andere-id@server.example']);
        $this->assertNotNull(MailWaits::answer($wait));
    }

    public function test_the_member_is_reminded_once_when_nobody_answers(): void
    {
        $wait = $this->wait();
        $this->mock(WebPush::class, fn (MockInterface $push) => $push->shouldReceive('send')->once()->withArgs(fn (User $user, string $title): bool => $user->is($this->user) && str_contains($title, 'Antrag')));

        $this->artisan('mail:sort');
        $this->assertNull($wait->refresh()->reminded_at);

        $this->travelTo('2026-12-05 09:05:00');
        $this->artisan('mail:sort');
        $this->artisan('mail:sort');
        $this->assertNotNull($wait->refresh()->reminded_at);
    }

    public function test_a_wait_starts_with_sending_and_a_follow_up_replaces_it(): void
    {
        $this->mock(MailSender::class, fn (MockInterface $sender) => $sender->shouldReceive('send')->times(3)->andReturn('eins@example.com', 'zwei@example.com', 'drei@example.com'));
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('compose')->set('composeTo', 'amt@example.com')->set('composeSubject', 'Antrag')->set('composeWait', '7')->call('sendMail')
            ->assertSet('showCompose', false)->assertSee('Du wirst erinnert, wenn niemand antwortet.');
        $wait = MailWait::sole();
        $this->assertSame(['eins@example.com', ['amt@example.com'], '2026-12-09'], [$wait->message_id, $wait->recipients, $wait->remind_at->toDateString()]);

        $page->call('openWaits')->assertSee('Nachfassen')->call('followUp', $wait->id)
            ->assertSet('composeTo', 'amt@example.com')->assertSet('composeSubject', 'Re: Antrag')->assertSet('composeWait', '3')->call('sendMail');
        $this->assertSame('zwei@example.com', MailWait::sole()->message_id);

        // An ordinary mail does not wait for anything.
        $page->call('compose')->set('composeTo', 'x@example.com')->call('sendMail');
        $this->assertSame(1, MailWait::count());
    }

    public function test_a_wait_can_start_from_a_sent_mail_but_not_from_somebody_elses(): void
    {
        $sent = MailMessage::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'Sent', 'message_id' => 'alt@example.com', 'to_addresses' => 'amt@example.com', 'subject' => 'Antrag', 'date' => now()->subDay()]);
        $this->actingAs($this->user);
        Volt::test('mail.index')->call('openFolder', 'Sent', $this->account->id)->call('open', $sent->id)->assertSee('Erinnern, wenn niemand antwortet')
            ->call('waitFor', $sent->id, 3)->assertSee('Du wirst am')->call('endWait', MailWait::sole()->id)
            ->call('waitFor', $sent->id, 5);
        $this->assertSame(0, MailWait::count());

        [$stranger] = $this->memberWithHousehold();
        $wait = $this->wait();
        $this->actingAs($stranger);
        Volt::test('mail.index')->call('waitFor', $sent->id, 3)->call('endWait', $wait->id)->call('followUp', $wait->id)->assertSet('showCompose', false);
        $this->assertSame(1, MailWait::count());
    }

    public function test_waits_in_the_app(): void
    {
        $sent = MailMessage::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'Sent', 'to_addresses' => 'amt@example.com', 'subject' => 'Antrag']);
        $inbox = MailMessage::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'INBOX']);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $id = $this->postJson("/api/v1/mail/messages/{$sent->id}/wait", ['days' => 7], $headers)->assertCreated()->assertJsonPath('data.to.0', 'amt@example.com')->json('data.id');
        $this->postJson("/api/v1/mail/messages/{$inbox->id}/wait", ['days' => 7], $headers)->assertUnprocessable();
        $this->getJson('/api/v1/mail/waits', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.overdue', false);
        $this->deleteJson("/api/v1/mail/waits/{$id}", [], $headers)->assertOk();
        $this->assertSame(0, MailWait::count());
    }

    public function test_the_sender_returns_the_id_the_mail_really_has(): void
    {
        $transport = new class extends EsmtpTransport
        {
            public string $raw = '';

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->raw = $message->toString();

                return null;
            }
        };
        $sender = new class($transport) extends MailSender
        {
            public function __construct(private EsmtpTransport $fake) {}

            protected function transport(MailAccount $account): EsmtpTransport
            {
                return $this->fake;
            }
        };

        $id = $sender->send($this->account, 'amt@example.com', 'Antrag', 'Text');
        $this->assertSame(1, preg_match_all('/^Message-ID: <(.+)>\r?$/mi', $transport->raw, $found));
        $this->assertSame($id, $found[1][0]);
    }
}
