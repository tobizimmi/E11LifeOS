<?php

namespace Tests\Feature;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Models\MailRule;
use App\Models\User;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailRuleActions;
use App\Support\Mail\MailSender;
use App\Support\Mail\MailSnooze;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailSync;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class MailSortingTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday morning.
        Carbon::setTestNow('2026-12-02 09:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'archive_folder' => 'Archiv']);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function mail(string $subject, array $with = [], bool $sort = true): MailMessage
    {
        $message = MailMessage::factory()->create($with + ['mail_account_id' => $this->account->id, 'subject' => $subject, 'from_address' => 'info@firma.example', 'from_name' => 'Firma', 'date' => now()->subHour()]);

        if ($sort) {
            app(MailSorter::class)->sort($message, $this->account);
        }

        return $message;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function mails(): array
    {
        $list = ['unsubscribe' => '<https://shop.example/off>'];

        return [
            'a person' => [['subject' => 'Kaffee am Samstag?'], 'personal', 'default'],
            'newsletter' => [['subject' => 'Unsere Angebote der Woche'] + $list, 'newsletter', 'list'],
            'advert that mentions paying by invoice' => [['subject' => 'Jetzt bequem auf Rechnung kaufen'] + $list, 'newsletter', 'list'],
            'invoice from a shop that also sends newsletters' => [['subject' => 'Deine Rechnung vom 1. Dezember'] + $list, 'receipt', 'receipt'],
            'order confirmation' => [['subject' => 'Bestellbestätigung 4711'] + $list, 'receipt', 'receipt'],
            'invoice as attachment' => [['subject' => 'Ihre Unterlagen', 'has_attachments' => true, 'attachments_meta' => [['name' => 'Rechnung_12.pdf', 'mime' => 'application/pdf', 'size' => 10]]], 'receipt', 'receipt_file'],
            'answer about an invoice' => [['subject' => 'Re: Rechnung vom Handwerker? Beleg fehlt'], 'personal', 'answer'],
            'parcel' => [['subject' => 'Dein Paket ist unterwegs'], 'notice', 'notice'],
            'login code' => [['subject' => '123456 ist dein Bestätigungscode'], 'notice', 'notice'],
            'robot' => [['subject' => 'Statusbericht', 'from_address' => 'no-reply@dienst.example'], 'notice', 'robot'],
            'reminder stays' => [['subject' => 'Mahnung: Rechnung 12 überfällig'] + $list, 'personal', 'important'],
            'security warning stays' => [['subject' => 'Neue Anmeldung bei deinem Konto', 'from_address' => 'no-reply@bank.example'], 'personal', 'security'],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('mails')]
    public function test_mails_are_sorted_with_a_reason(array $attributes, string $category, string $reason): void
    {
        $message = $this->mail($attributes['subject'], $attributes);

        $this->assertSame([$category, $reason], [$message->category->value, $message->category_reason]);
    }

    public function test_people_and_conversations_of_the_member_are_personal(): void
    {
        Contact::factory()->create(['household_id' => $this->household->id, 'email' => 'Oma@Familie.example', 'created_by' => $this->user->id]);
        $list = ['unsubscribe' => '<https://x.example>'];
        MailMessage::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'Sent', 'thread_key' => 'abc']);

        $this->assertSame('contact', $this->mail('Rundbrief', $list + ['from_address' => 'oma@familie.example'])->category_reason);
        $this->assertSame('replied', $this->mail('Vereinsliste', $list + ['thread_key' => 'abc'])->category_reason);
    }

    public function test_sorting_by_hand_can_be_remembered_for_the_sender(): void
    {
        $first = $this->mail('Neues aus dem Verein', ['from_address' => 'post@verein.example', 'from_name' => 'Verein']);
        $second = $this->mail('Noch etwas Neues', ['from_address' => 'post@verein.example']);
        $other = $this->mail('Hallo');
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('open', $first->id)->assertSee('nichts deutet auf eine automatische Mail hin')
            ->call('moveToGroup', $first->id, 'newsletter')->assertSee('Verein immer nach „Newsletter“ sortieren?');
        $this->assertSame(['newsletter', 'manual'], [$first->refresh()->category->value, $first->category_reason]);
        $this->assertSame('personal', $second->refresh()->category->value);

        $page->call('alwaysLikeThis')->assertSet('askAlways', null);
        $this->assertSame('newsletter', $second->refresh()->category->value);
        $this->assertSame('personal', $other->refresh()->category->value);
        $this->assertSame('rule', $this->mail('Dritte Mail', ['from_address' => 'Post@Verein.example'])->category_reason);

        // A later decision replaces the earlier one.
        $page->call('open', $first->id)->call('moveToGroup', $first->id, 'personal')->call('alwaysLikeThis');
        $this->assertSame(MailCategory::Personal, MailRule::sole()->category);
    }

    public function test_own_rules_win_and_the_most_exact_one_first(): void
    {
        $this->actingAs($this->user);
        $waiting = $this->mail('Einladung Elternabend', ['from_address' => 'info@schule.example']);

        Volt::test('mail.index')->call('openSorting', 'rules')
            ->set('rule.field', 'domain')->set('rule.value', 'schule.example')->set('rule.category', '')->call('addRule')->assertHasErrors('rule.category')
            ->set('rule.category', 'notice')->call('addRule')->assertHasNoErrors()->assertSee('schule.example');
        MailRule::create(['user_id' => $this->user->id, 'field' => 'sender', 'value' => 'lehrer@schule.example', 'category' => 'personal']);

        $this->assertSame('notice', $waiting->refresh()->category->value);
        $this->assertSame('personal', $this->mail('Gespräch', ['from_address' => 'lehrer@schule.example'])->category->value);
        $this->assertSame('notice', $this->mail('Speiseplan', ['from_address' => 'mensa@schule.example'])->category->value);

        // Rules of somebody else have no effect.
        MailRule::create(['user_id' => $this->addMemberTo($this->household)->id, 'field' => 'subject', 'value' => 'kaffee', 'category' => 'newsletter']);
        $this->assertSame('personal', $this->mail('Kaffee?')->category->value);
    }

    public function test_the_inbox_shows_one_group_at_a_time(): void
    {
        $this->mail('Kaffee am Samstag?');
        $this->mail('Angebote der Woche', ['unsubscribe' => '<https://x.example>']);
        $this->mail('Noch nicht sortiert', sort: false);
        $this->actingAs($this->user);

        Volt::test('mail.index')->assertSee('Kaffee am Samstag?')->assertSee('Noch nicht sortiert')->assertDontSee('Angebote der Woche')
            ->call('showGroup', 'newsletter')->assertSee('Angebote der Woche')->assertDontSee('Kaffee am Samstag?')
            // A search looks everywhere.
            ->set('search', 'kaffee')->assertSee('Kaffee am Samstag?')->set('search', '')
            ->call('toggleGroups')->assertSee('Angebote der Woche')->assertSee('Kaffee am Samstag?');
    }

    public function test_only_mails_past_their_time_are_due(): void
    {
        $list = ['unsubscribe' => '<https://x.example>'];
        $old = $this->mail('Alte Angebote', $list + ['date' => now()->subDays(15)]);
        $this->mail('Neue Angebote', $list + ['date' => now()->subDays(13)]);
        $this->mail('Alte Angebote mit Stern', $list + ['date' => now()->subDays(15), 'is_flagged' => true]);
        $this->mail('Zurückgestellt', $list + ['date' => now()->subDays(15), 'snoozed_until' => now()->addDay()]);
        $this->mail('Alter Brief', ['date' => now()->subYear()]);
        $this->mail('Mahnung', ['date' => now()->subYear()]);
        $invoice = $this->mail('Deine Rechnung vom Oktober', ['date' => now()->subDays(29), 'is_read' => true]);
        $this->mail('Deine Rechnung vom September', ['date' => now()->subDays(60)]);

        $this->assertSame([$old->id], MailTidy::due($this->account)->pluck('id')->all());

        $this->account->update(['tidy_days' => ['newsletter' => null, 'receipt' => 20]]);
        $this->assertSame([$invoice->id], MailTidy::due($this->account)->pluck('id')->all());
    }

    public function test_the_automatic_archive_needs_consent_and_asks_the_server_first(): void
    {
        $list = ['unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)];
        $normal = $this->mail('Angebote', $list + ['uid' => 1]);
        $starred = $this->mail('Am Handy markiert', $list + ['uid' => 2]);
        $gone = $this->mail('Anderswo gelöscht', $list + ['uid' => 3]);

        // Only suggesting: the hourly run does not touch the mailbox.
        $this->mock(Mailbox::class, fn (MockInterface $mailbox) => $mailbox->shouldNotReceive('open'));
        $this->artisan('mail:tidy')->assertSuccessful();
        $this->assertSame(3, MailMessage::count());

        $this->account->update(['tidy_mode' => MailTidy::AUTO]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'logout')->once();
            $mailbox->shouldReceive('selectFolder')->once()->with('INBOX')->andReturn(['uidvalidity' => 1, 'exists' => 2]);
            $mailbox->shouldReceive('flagsOf')->once()->andReturn([1 => ['\\seen'], 2 => ['\\flagged']]);
            $mailbox->shouldReceive('uidMove')->once()->with([1], 'Archiv');
        });
        $this->artisan('mail:tidy')->assertSuccessful();

        $this->assertModelMissing($normal);
        $this->assertModelMissing($gone);
        $this->assertTrue($starred->refresh()->is_flagged);
        $move = MailMove::sole();
        $this->assertSame(['Angebote', 'Archiv', true], [$move->subject, $move->to_folder, $move->automatic]);
    }

    public function test_hundreds_of_mails_are_archived_in_steps_with_few_commands(): void
    {
        foreach (range(1, 130) as $uid) {
            $this->mail('Angebot '.$uid, ['uid' => $uid, 'unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)]);
        }

        $sent = 0;
        $this->mock(Mailbox::class, function (MockInterface $mailbox) use (&$sent) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->times(3)->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->times(3)->andReturnUsing(function (array $uids) use (&$sent): void {
                $sent += count($uids);
            });
        });
        $this->actingAs($this->user);

        // The first request stops after a part and lets the page ask for the rest.
        $page = Volt::test('mail.index')->call('tidyNow')->assertSee('100 archiviert, noch 30');
        $this->assertStringContainsString('tidyNow(null, 100)', json_encode($page->effects['xjs'] ?? []));
        $this->assertSame(30, MailMessage::count());

        $page->call('tidyNow', null, 100)->assertSee('130 Mails archiviert.');
        $this->assertArrayNotHasKey('xjs', $page->effects);
        $this->assertSame([130, 130, 0], [$sent, MailMove::count(), MailMessage::count()]);
    }

    public function test_a_mailbox_that_fails_stops_the_steps(): void
    {
        $this->mail('Angebot', ['uid' => 1, 'unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open')->once()->andThrow(new \RuntimeException('keine Verbindung'));
            $mailbox->shouldReceive('logout');
        });
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('tidyNow')->assertSee('keine Verbindung');
        $this->assertArrayNotHasKey('xjs', $page->effects);
    }

    public function test_an_archived_mail_can_be_brought_back_and_stays_then(): void
    {
        $mail = $this->mail('Angebote', ['uid' => 7, 'message_id' => 'm7@x.example', 'unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)]);
        $this->actingAs($this->user);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'logout');
            $mailbox->shouldReceive('selectFolder')->andReturn(['uidvalidity' => 1, 'exists' => 1]);
            $mailbox->shouldReceive('uidMove')->once()->with(7, 'Archiv');
            $mailbox->shouldReceive('uidSearchMessageId')->once()->with('m7@x.example')->andReturn([3]);
            $mailbox->shouldReceive('uidMove')->once()->with([3], 'INBOX');
        });
        $this->mock(MailSync::class, fn (MockInterface $sync) => $sync->shouldReceive('sync')->once()->andReturnUsing(function (): int {
            $this->mail('Angebote', ['uid' => 8, 'message_id' => 'm7@x.example', 'unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)]);

            return 1;
        }));

        $page = Volt::test('mail.index')->call('archive', $mail->id)->assertSee('Rückgängig');
        $move = MailMove::sole();
        $page->call('undoMove', $move->id)->assertSee('1 Mail ist wieder im Posteingang.');

        $this->assertNotNull($move->refresh()->undone_at);
        $this->assertSame(['personal', 'manual'], [MailMessage::sole()->category->value, MailMessage::sole()->category_reason]);
        $this->assertSame(0, MailTidy::due($this->account)->count());
    }

    public function test_a_snoozed_mail_disappears_and_comes_back_on_top(): void
    {
        $this->mail('Neuere Mail', ['date' => now()]);
        $mail = $this->mail('Steuerunterlagen', ['date' => now()->subDays(3), 'is_read' => true]);
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('snooze', $mail->id, '2026-12-01 10:00')->assertSee('Bitte wähle einen Zeitpunkt in der Zukunft.')->assertSee('Steuerunterlagen')
            ->call('snoozeTomorrow', $mail->id)->assertDontSee('Steuerunterlagen')->assertSee('1 Mail zurückgestellt')
            ->call('showSnoozed')->assertSee('Steuerunterlagen')->assertDontSee('Neuere Mail');
        $this->assertSame('2026-12-03 08:00', $mail->refresh()->snoozed_until->format('Y-m-d H:i'));

        $this->mock(WebPush::class, fn (MockInterface $push) => $push->shouldReceive('send')->once()->andReturn(1));
        $this->travelTo('2026-12-03 08:01:00');
        $this->artisan('mail:sort')->assertSuccessful();
        $this->artisan('mail:sort')->assertSuccessful();

        Volt::test('mail.index')->assertSeeInOrder(['Steuerunterlagen', 'Neuere Mail'])->assertSee('Wieder da')->call('open', $mail->id);
        $this->assertNull($mail->refresh()->woken_at);
    }

    public function test_snooze_offers_only_moments_ahead(): void
    {
        $this->assertSame(['evening', 'tomorrow', 'weekend', 'week'], array_keys(MailSnooze::options()));
        $this->travelTo('2026-12-04 20:00:00');
        $this->assertSame(['tomorrow', 'week'], array_keys(MailSnooze::options()));
    }

    public function test_new_mail_is_sorted_rules_act_and_only_personal_mail_notifies(): void
    {
        MailRule::create(['user_id' => $this->user->id, 'field' => 'subject', 'value' => 'elternabend', 'category' => 'personal', 'actions' => ['task']]);
        $raw = fn (string $from, string $subject, string $extra = ''): string => "From: {$from}\r\nSubject: {$subject}\r\nDate: Wed, 02 Dec 2026 08:00:00 +0100\r\nMessage-ID: <".md5($subject)."@x.example>\r\n{$extra}\r\nText";
        $this->mock(Mailbox::class, function (MockInterface $mailbox) use ($raw) {
            $mailbox->shouldReceive('open', 'logout');
            $mailbox->shouldReceive('listFolders')->andReturn(['INBOX', 'Archiv']);
            $mailbox->shouldReceive('selectFolder')->andReturnUsing(fn (string $folder): array => $folder === 'INBOX' ? ['uidvalidity' => 1, 'exists' => 2] : throw new \RuntimeException('no such folder'));
            $mailbox->shouldReceive('uidSearchAll')->andReturn([1, 2]);
            $mailbox->shouldReceive('uidFetch')->with(1)->andReturn(['seen' => false, 'size' => 10, 'raw' => $raw('Shop <a@shop.example>', 'Angebote', "List-Unsubscribe: <https://shop.example/off>\r\n")]);
            $mailbox->shouldReceive('uidFetch')->with(2)->andReturn(['seen' => false, 'size' => 10, 'raw' => $raw('Schule <a@schule.example>', 'Elternabend am Montag')]);
        });
        $this->account->update(['notify_new_mail' => true]);
        $this->mock(WebPush::class, fn (MockInterface $push) => $push->shouldReceive('send')->once()->withArgs(fn (User $user, string $title, string $body): bool => str_contains($body, 'Elternabend') && str_contains($title, '1')));

        $this->artisan('mail:sync')->assertSuccessful();

        $this->assertSame(['newsletter', 'personal'], MailMessage::orderBy('uid')->get()->map(fn (MailMessage $mail) => $mail->category->value)->all());
        $this->assertStringContainsString('Elternabend', (string) Item::latest('id')->first()?->title);
        $this->assertSame('task', MailMessage::firstWhere('uid', 2)->processed_as);
    }

    public function test_changes_on_other_devices_are_followed(): void
    {
        $kept = $this->mail('Bleibt', ['uid' => 1]);
        $gone = $this->mail('Anderswo archiviert', ['uid' => 2]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'logout');
            $mailbox->shouldReceive('selectFolder')->andReturn(['uidvalidity' => 1, 'exists' => 1]);
            $mailbox->shouldReceive('uidSearchAll')->andReturn([1]);
            $mailbox->shouldReceive('uidSearchFlag')->with('FLAGGED')->andReturn([1]);
            $mailbox->shouldReceive('uidSearchFlag')->with('SEEN')->andReturn([1]);
        });

        app(MailSync::class)->sync($this->account);

        $this->assertModelMissing($gone);
        $this->assertSame([true, true], [$kept->refresh()->is_flagged, $kept->is_read]);
    }

    public function test_an_incomplete_answer_of_the_server_removes_nothing(): void
    {
        $this->mail('Bleibt', ['uid' => 1]);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'logout');
            $mailbox->shouldReceive('selectFolder')->andReturn(['uidvalidity' => 1, 'exists' => 5]);
            $mailbox->shouldReceive('uidSearchAll')->andReturn([]);
        });

        app(MailSync::class)->sync($this->account);

        $this->assertSame(1, MailMessage::count());
    }

    public function test_newsletters_are_listed_by_number_of_mails(): void
    {
        foreach (range(1, 3) as $number) {
            $this->mail('Angebot '.$number, ['from_address' => 'a@shop.example', 'from_name' => 'Shop', 'unsubscribe' => '<https://shop.example/off>']);
        }

        $this->mail('Magazin', ['from_address' => 'b@magazin.example', 'from_name' => 'Magazin', 'unsubscribe' => '<https://magazin.example/off>']);
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('openSorting', 'lists')->assertSeeInOrder(['Shop', '3 Mails', 'Magazin', '1 Mail'])->assertSee('https://shop.example/off');
    }

    public function test_the_weekly_report_counts_what_the_app_archived(): void
    {
        foreach ([true, true, false] as $automatic) {
            MailMove::create(['mail_account_id' => $this->account->id, 'message_id' => 'x', 'from_folder' => 'INBOX', 'to_folder' => 'Archiv', 'automatic' => $automatic]);
        }

        $this->mock(WebPush::class, fn (MockInterface $push) => $push->shouldReceive('send')->once()->withArgs(fn (User $user, string $title): bool => str_contains($title, '2')));
        $this->artisan('mail:tidy --report')->assertSuccessful();
    }

    public function test_the_app_can_do_the_same_and_only_with_own_mail(): void
    {
        $mail = $this->mail('Angebote', ['unsubscribe' => '<https://x.example>', 'date' => now()->subDays(20)]);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/mail/messages', $headers)->assertOk()->assertJsonCount(1, 'data.threads')->assertJsonPath('data.groups.newsletter.total', 1)->assertJsonPath('data.threads.0.group', 'newsletter');
        $this->getJson('/api/v1/mail/messages?group=personal', $headers)->assertOk()->assertJsonCount(0, 'data.threads');
        $this->getJson('/api/v1/mail/sorting', $headers)->assertOk()->assertJsonPath('data.accounts.0.due', 1)->assertJsonPath('data.accounts.0.days.newsletter', 14);
        $this->putJson('/api/v1/mail/sorting/accounts/'.$this->account->id, ['mode' => 'auto', 'days' => ['newsletter' => 30]], $headers)->assertOk()->assertJsonPath('data.due', 0)->assertJsonPath('data.days.receipt', 30);
        $this->postJson("/api/v1/mail/messages/{$mail->id}/group", ['group' => 'personal', 'always' => true], $headers)->assertOk();
        $this->assertSame(1, MailRule::count());
        $this->postJson("/api/v1/mail/messages/{$mail->id}/snooze", ['until' => 'tomorrow'], $headers)->assertOk();
        $this->getJson('/api/v1/mail/messages?folder='.MailThreads::SNOOZED, $headers)->assertJsonCount(1, 'data.threads');
        $this->postJson("/api/v1/mail/messages/{$mail->id}/snooze", ['until' => 'gestern früh'], $headers)->assertUnprocessable();

        $foreign = MailMessage::factory()->create(['mail_account_id' => MailAccount::factory()->create(['user_id' => $this->addMemberTo($this->household)->id, 'household_id' => $this->household->id])->id]);
        $this->postJson("/api/v1/mail/messages/{$foreign->id}/group", ['group' => 'notice'], $headers)->assertNotFound();
        $this->putJson("/api/v1/mail/sorting/accounts/{$foreign->mail_account_id}", ['mode' => 'auto'], $headers)->assertNotFound();
    }

    public function test_one_tap_marks_a_mail_and_can_be_taken_back(): void
    {
        $mail = $this->mail('Kaffee am Samstag?');
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('mark', $mail->id, 'later')->assertSee('Für später gespeichert.')->assertDontSee('Kaffee am Samstag?')
            ->call('showGroup', 'later')->assertSee('Kaffee am Samstag?')
            ->call('undoMark')->assertDontSee('Kaffee am Samstag?')
            ->call('showGroup', 'personal')->assertSee('Kaffee am Samstag?');
        $this->assertNull($mail->refresh()->mark);

        $page->call('mark', $mail->id, 'unsinn');
        $this->assertNull($mail->refresh()->mark);
    }

    public function test_a_todo_gets_one_private_task_and_finishing_it_archives_the_mail(): void
    {
        $mail = $this->mail('Formular ausfüllen', ['uid' => 5, 'message_id' => 'f1@x.example']);
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('mark', $mail->id, 'todo');
        $task = $mail->refresh()->task;
        $this->assertTrue($task->isPrivate());
        $this->assertStringContainsString('f1%40x.example', $task->content['body']);

        // Changing one's mind and back does not create a second task; taking it back removes it.
        $page->call('mark', $mail->id, 'later')->call('mark', $mail->id, 'todo');
        $this->assertSame($task->id, $mail->refresh()->task_id);

        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout')->once();
            $mailbox->shouldReceive('uidMove')->once()->with(5, 'Archiv');
        });
        $page->call('finishTodo', $mail->id);
        $this->assertTrue((bool) $task->refresh()->done);
        $this->assertModelMissing($mail);

        $other = $this->mail('Noch ein Formular');
        $page->call('mark', $other->id, 'todo');
        $taskId = $other->refresh()->task_id;
        $page->call('undoMark');
        $this->assertNull(Item::find($taskId));
        $this->assertNull($other->refresh()->task_id);
    }

    public function test_unimportant_is_remembered_for_the_sender_and_archived_after_some_days(): void
    {
        $first = $this->mail('Statusmeldung 1', ['from_address' => 'a@laut.example']);
        $second = $this->mail('Statusmeldung 2', ['from_address' => 'a@laut.example']);
        $todo = $this->mail('Alt und offen', ['unsubscribe' => '<https://x.example>', 'date' => now()->subYear(), 'mark' => 'todo']);
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('mark', $first->id, 'unimportant')->assertSee('Immer bei Firma')->call('alwaysLikeThis');

        $this->assertSame('unimportant', $second->refresh()->mark->value);
        $this->assertSame('unimportant', $this->mail('Statusmeldung 3', ['from_address' => 'a@laut.example'])->refresh()->mark->value);
        $this->assertNull($this->mail('Etwas anderes')->mark);
        $this->assertSame(0, MailTidy::due($this->account)->count());

        $this->travel(4)->days();
        $this->assertSame(3, MailTidy::due($this->account)->count());
        $this->assertFalse(MailTidy::due($this->account)->whereKey($todo->id)->exists());
    }

    public function test_going_through_the_mails_opens_the_next_one_after_each_decision(): void
    {
        [$first, $second, $third] = [$this->mail('Erste', ['date' => now()->subHours(1)]), $this->mail('Zweite', ['date' => now()->subHours(2)]), $this->mail('Dritte', ['date' => now()->subHours(3)])];
        $this->actingAs($this->user);

        Volt::test('mail.index')->call('startWalking')->assertSet('openId', $first->id)
            ->call('mark', $first->id, 'later')->assertSet('openId', $second->id)
            ->call('skip', $second->id)->assertSet('openId', $third->id)
            ->call('snoozeTomorrow', $third->id)->assertSet('openId', null)->assertSet('walking', false)->assertSee('Das war die letzte.');
        $this->assertNull($second->refresh()->mark);

        // Without going through, a decision leads back to the list.
        Volt::test('mail.index')->call('open', $second->id)->call('mark', $second->id, 'unimportant')->assertSet('openId', null);
    }

    public function test_marks_in_the_app(): void
    {
        $mail = $this->mail('Kaffee am Samstag?');
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->postJson("/api/v1/mail/messages/{$mail->id}/mark", ['mark' => 'todo'], $headers)->assertOk()->assertJsonPath('data.task_id', $mail->refresh()->task_id);
        $this->getJson('/api/v1/mail/messages?mark=todo', $headers)->assertOk()->assertJsonCount(1, 'data.threads')->assertJsonPath('data.marks.todo', 1);
        $this->getJson('/api/v1/mail/messages?group=personal', $headers)->assertJsonCount(0, 'data.threads');
        $this->postJson("/api/v1/mail/messages/{$mail->id}/mark", ['mark' => null], $headers)->assertOk()->assertJsonPath('data.mark', null);
        $this->postJson("/api/v1/mail/messages/{$mail->id}/mark", ['mark' => 'egal'], $headers)->assertUnprocessable();
    }

    public function test_a_todo_gets_its_day_with_one_more_tap(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $mail = $this->mail('Formular ausfüllen');
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('mark', $mail->id, 'todo')->assertSee('Bis wann?')
            ->call('setTodoDue', $mail->id, 'week')->assertDontSee('Bis wann?')->assertSee('Rückgängig');
        $this->assertSame('2026-12-28', $mail->refresh()->task->dueDate());

        $page->call('setTodoDue', $mail->id, 'irgendwann');
        $this->assertSame('2026-12-28', $mail->refresh()->task->dueDate());
    }

    public function test_the_app_offers_to_do_it_by_itself_after_the_third_time(): void
    {
        $this->actingAs($this->user);
        $page = Volt::test('mail.index');
        $mails = array_map(fn (int $number): MailMessage => $this->mail('Protokoll '.$number, ['from_address' => 'a@verein.example', 'date' => now()]), [1, 2, 3, 4]);

        $page->call('mark', $mails[0]->id, 'later')->assertSet('askAlways', null)
            ->call('mark', $mails[1]->id, 'later')->call('undoMark')
            ->call('mark', $mails[1]->id, 'later')->assertSet('askAlways', null)
            ->call('mark', $mails[2]->id, 'later')->assertSee('schon 3-mal')
            ->call('alwaysLikeThis');

        $this->assertSame('later', $mails[3]->refresh()->mark->value);
        $rule = MailRule::firstOrFail();
        $this->assertSame(['later'], $rule->actions);
        $new = $this->mail('Protokoll 5', ['from_address' => 'a@verein.example']);
        $this->assertSame('later', $new->refresh()->mark->value);

        // What was unmarked by hand is not marked again when the rules are applied anew.
        $page->call('mark', $new->id, 'later')->call('removeRule', 0);
        $this->assertNull($new->refresh()->mark);
    }

    public function test_a_rule_for_todos_turns_only_new_mails_into_tasks(): void
    {
        $old = $this->mail('Alt', ['from_address' => 'schule@x.example']);
        $rule = MailSorter::always($this->user, $old, MailMark::Todo);
        $this->assertNull($old->refresh()->mark);

        $new = $this->mail('Elternbrief', ['from_address' => 'schule@x.example', 'date' => now()]);
        $actions = app(MailRuleActions::class);
        $actions->remember($rule, $new);
        $actions->run($this->account);

        $this->assertSame('todo', $new->refresh()->mark->value);
        $this->assertTrue($new->task->isPrivate());
    }

    public function test_going_through_the_mails_shows_the_progress_and_can_archive(): void
    {
        [$first, $second] = [$this->mail('Erste', ['date' => now()->subHours(1), 'uid' => 7]), $this->mail('Zweite', ['date' => now()->subHours(2)])];
        $this->actingAs($this->user);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout')->once();
            $mailbox->shouldReceive('uidMove')->once()->with(7, 'Archiv');
        });

        Volt::test('mail.index')->call('startWalking')->assertSee('1 von 2')->call('archive', $first->id)->assertSet('openId', $second->id)->assertSee('2 von 2')
            ->call('mark', $second->id, 'later')->assertSet('walking', false);
    }

    public function test_several_mails_are_marked_at_once_and_taken_back(): void
    {
        $first = $this->mail('Eins', ['thread_key' => 'a']);
        $older = $this->mail('Eins, früher', ['thread_key' => 'a', 'date' => now()->subDays(2)]);
        $second = $this->mail('Zwei', ['mark' => 'later']);
        $foreign = MailMessage::factory()->create();
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('markMany', [$first->id, $second->id, $foreign->id, 'x'], 'unimportant')->assertSee('2 Mails unter „Unwichtig“ einsortiert.');
        $this->assertSame(['unimportant', 'unimportant', 'unimportant'], [$first->refresh()->mark->value, $older->refresh()->mark->value, $second->refresh()->mark->value]);
        $this->assertNull($foreign->refresh()->mark);

        $page->call('undoMark');
        $this->assertNull($first->refresh()->mark);
        $this->assertNull($older->refresh()->mark);
        $this->assertSame('later', $second->refresh()->mark->value);

        // One task per conversation; taking it back removes the tasks.
        $page->call('markMany', [$first->id, $second->id], 'todo');
        $this->assertSame(2, Item::query()->where('type', Item::TYPE_TODO)->count());
        $page->call('undoMark');
        $this->assertSame(0, Item::query()->where('type', Item::TYPE_TODO)->count());
    }

    public function test_several_mails_are_archived_with_their_conversation_and_brought_back(): void
    {
        $first = $this->mail('Eins', ['thread_key' => 'a', 'uid' => 1, 'message_id' => 'eins@x.example']);
        $older = $this->mail('Eins, früher', ['thread_key' => 'a', 'uid' => 2, 'message_id' => 'frueher@x.example']);
        $stays = $this->mail('Bleibt', ['uid' => 3]);
        $this->actingAs($this->user);
        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->once()->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once()->withArgs(fn (array $uids, string $folder): bool => collect($uids)->sort()->values()->all() === [1, 2] && $folder === 'Trash');
            $mailbox->shouldReceive('uidSearchMessageId')->twice()->andReturn([8]);
            $mailbox->shouldReceive('uidMove')->once()->with([8], 'INBOX');
        });

        $page = Volt::test('mail.index')->call('trashMany', [$first->id])->assertSee('2 Mails in den Papierkorb verschoben.')->assertSee('Rückgängig');
        $this->assertModelMissing($older);
        $this->assertModelExists($stays);
        $page->call('undoMany')->assertSet('lastMoves', null);
        $this->assertSame(2, MailMove::whereNotNull('undone_at')->count());
    }

    public function test_a_conversation_is_marked_and_archived_as_a_whole(): void
    {
        $new = $this->mail('AW: Ausflug', ['thread_key' => 't', 'uid' => 11]);
        $old = $this->mail('Ausflug', ['thread_key' => 't', 'uid' => 10, 'date' => now()->subDays(3)]);
        $this->actingAs($this->user);

        $page = Volt::test('mail.index')->call('mark', $new->id, 'todo')->assertDontSee('Ausflug');
        $this->assertSame([$new->refresh()->task_id, 'todo'], [$old->refresh()->task_id, $old->mark->value]);
        $this->assertSame(1, Item::query()->where('type', Item::TYPE_TODO)->count());
        $this->assertSame(1, MailThreads::marks([$this->account->id])['todo']);

        $page->call('undoMark');
        $this->assertSame([null, null, null], [$new->refresh()->mark, $old->refresh()->mark, $old->task_id]);

        $page->call('mark', $new->id, 'later')->call('mark', $new->id, 'later');
        $this->assertNull($old->refresh()->mark);

        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once()->withArgs(fn (array $uids, string $folder): bool => collect($uids)->sort()->values()->all() === [10, 11] && $folder === 'Archiv');
        });
        $page->call('open', $new->id)->call('archive', $new->id)->assertSet('openId', null)->assertSee('2 Mails archiviert.');
    }

    public function test_a_rule_forwards_new_mails_but_never_codes_or_in_circles(): void
    {
        $this->account->update(['smtp_host' => 'smtp.example.com', 'username' => 'ich@example.com']);
        $this->actingAs($this->user);
        $page = Volt::test('mail.index')->call('openSorting', 'rules')->set('rule.field', 'domain')->set('rule.value', 'firma.example')->set('rule.actions', ['forward'])
            ->set('rule.forward', 'Ich@example.com')->call('addRule')->assertHasErrors('rule.forward')
            ->set('rule.forward', '')->call('addRule')->assertHasErrors('rule.forward')
            ->set('rule.forward', 'Steuer@kanzlei.example')->call('addRule')->assertHasNoErrors()->assertSee('steuer@kanzlei.example');
        $rule = MailRule::sole();
        $this->assertStringNotContainsString('kanzlei', (string) $rule->getRawOriginal('forward_to'));

        $this->mock(MailSender::class, fn (MockInterface $sender) => $sender->shouldReceive('send')->once()
            ->withArgs(fn ($account, string $to, string $subject, string $body): bool => $to === 'steuer@kanzlei.example' && $subject === 'Fwd: Rechnung 12' && str_contains($body, 'info@firma.example')));
        $actions = app(MailRuleActions::class);

        foreach ([['Rechnung 12', []], ['123456 ist dein Bestätigungscode', []], ['Passwort zurücksetzen', []], ['Willkommen zurück', ['body_text' => 'Dein Anmeldecode lautet 4711.']], ['Rechnung 13', ['from_address' => 'steuer@kanzlei.example']]] as [$subject, $with]) {
            $actions->remember($rule, $this->mail($subject, $with + ['date' => now()]));
        }

        $actions->run($this->account);
        $this->assertSame(1, MailMessage::where('processed_as', 'forward')->count());
    }

    public function test_several_mails_at_once_in_the_app(): void
    {
        $one = $this->mail('Eins', ['uid' => 1, 'thread_key' => 'a']);
        $two = $this->mail('Zwei', ['uid' => 2, 'thread_key' => 'b']);
        $foreign = MailMessage::factory()->create();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $ids = [$one->id, $two->id, $foreign->id];

        $this->postJson('/api/v1/mail/messages/bulk', ['ids' => $ids, 'action' => 'later'], $headers)->assertOk()->assertJsonPath('data.done', 2);
        $this->assertSame(['later', null], [$two->refresh()->mark->value, $foreign->refresh()->mark]);
        $this->postJson('/api/v1/mail/messages/bulk', ['ids' => $ids, 'action' => 'unmark'], $headers)->assertOk();
        $this->assertNull($two->refresh()->mark);
        $this->postJson('/api/v1/mail/messages/bulk', ['ids' => $ids, 'action' => 'egal'], $headers)->assertUnprocessable();

        $this->mock(Mailbox::class, function (MockInterface $mailbox) {
            $mailbox->shouldReceive('open', 'selectFolder', 'logout');
            $mailbox->shouldReceive('flagsOf')->andReturnUsing(fn (array $uids): array => array_fill_keys($uids, []));
            $mailbox->shouldReceive('uidMove')->once();
        });
        $this->postJson('/api/v1/mail/messages/bulk', ['ids' => $ids, 'action' => 'archive'], $headers)->assertOk()->assertJsonPath('data.done', 2)->assertJsonCount(2, 'data.moves');
        $this->assertModelExists($foreign);
    }

    public function test_large_mailboxes_are_sorted_within_the_memory_of_the_server(): void
    {
        $body = str_repeat('Ein langer Newsletter. ', 9000);
        MailMessage::factory()->count(60)->create(['mail_account_id' => $this->account->id, 'body_text' => 'x', 'body_html' => $body, 'date' => now()->subDays(40), 'unsubscribe' => '<https://x.example>', 'snoozed_until' => null]);
        $snoozed = $this->mail('Später', ['snoozed_until' => now()->subMinute()]);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->artisan('mail:sort')->assertSuccessful();

        $this->assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertSame(0, MailMessage::whereNull('category')->count());
        $this->assertNotNull($snoozed->refresh()->woken_at);
        $this->assertSame($body, MailMessage::where('category', 'newsletter')->firstOrFail()->body_html);
    }
}
