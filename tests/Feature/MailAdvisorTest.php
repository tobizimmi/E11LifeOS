<?php

namespace Tests\Feature;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\Mail\MailAdvisor;
use App\Support\Mail\MailDates;
use App\Support\Mail\MailSorter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class MailAdvisorTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-23 12:00'));
        config(['services.anthropic.provider' => 'anthropic', 'services.anthropic.key' => 'test', 'services.anthropic.disabled_features' => '']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function mail(User $user, string $subject, string $body, array $attributes = []): MailMessage
    {
        $account = MailAccount::where('user_id', $user->id)->first() ?? MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $user->currentHousehold()->id]);

        return MailMessage::factory()->create($attributes + ['mail_account_id' => $account->id, 'folder' => 'INBOX', 'subject' => $subject, 'body_text' => $body, 'date' => now()->subHour(), 'category' => MailCategory::Personal]);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function aiAnswers(array $answer, int $times): void
    {
        $this->partialMock(MailAdvisor::class, function (MockInterface $mock) use ($answer, $times): void {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('ask')->times($times)->andReturn($answer);
        });
    }

    public function test_one_mail_is_explained_on_request_and_only_a_tap_applies_the_suggestion(): void
    {
        [$user] = $this->memberWithHousehold();
        $mail = $this->mail($user, 'Wg. Vorgang', 'Bitte melden Sie sich in der zweiten Januarwoche.');
        $this->actingAs($user);
        $this->aiAnswers(['summary' => 'Du sollst dich melden.', 'reason' => 'Antwort nötig', 'target' => 'todo', 'dates' => [
            ['title' => 'Amt anrufen', 'date' => '2027-01-11', 'time' => '', 'deadline' => true],
            ['title' => 'Vorbei', 'date' => '2025-01-11', 'time' => '', 'deadline' => true],
            ['title' => 'Unsinn', 'date' => '2027-02-31', 'time' => '25:00', 'deadline' => false],
        ]], 1);

        $component = Volt::test('mail.index')->call('open', $mail->id)->assertSee('KI fragen')->assertDontSee('Was die KI sagt')
            ->call('askAi', $mail->id)->assertSee('Du sollst dich melden.')->assertSee('In „To-do“ einsortieren')->assertSee('Amt anrufen')->assertDontSee('Vorbei')->assertDontSee('Unsinn');
        $this->assertNull($mail->fresh()->mark);
        $this->assertSame(0, Item::where('type', Item::TYPE_TODO)->count());

        // Opened again: the answer is still there and nothing is sent a second time.
        Volt::test('mail.index')->call('open', $mail->id)->assertSee('Du sollst dich melden.');

        $component->call('takeDate', $mail->id, MailDates::in($mail, (int) $user->currentHousehold()->id)[0]['key']);
        $this->assertSame('2027-01-11', Item::where('title', 'Amt anrufen')->sole()->dueDate());
        $component->call('followAdvice', $mail->id);
        $this->assertSame(MailMark::Todo, $mail->fresh()->mark);
    }

    public function test_nothing_goes_to_the_ai_by_itself_or_against_the_rules(): void
    {
        [$user] = $this->memberWithHousehold();
        $mail = $this->mail($user, 'Frage', 'Was meinst du?');
        $code = $this->mail($user, 'Dein Bestätigungscode', 'Code 123456');
        $this->aiAnswers([], 0);

        app(MailSorter::class)->sortPending();
        $this->actingAs($user);
        Volt::test('mail.index')->call('open', $code->id)->assertDontSee('KI fragen')->call('askAi', $code->id);

        config(['services.anthropic.disabled_features' => 'mail']);
        Volt::test('mail.index')->call('open', $mail->id)->assertDontSee('KI fragen')->call('askAi', $mail->id);
        config(['services.anthropic.disabled_features' => '']);

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('mail.index')->call('askAi', $mail->id)->call('followAdvice', $mail->id);
        $this->assertNull(MailAdvisor::known($mail));
    }

    public function test_the_app_asks_the_same_way(): void
    {
        [$user] = $this->memberWithHousehold();
        $mail = $this->mail($user, 'Wg. Vorgang', 'Bitte melden Sie sich.');
        $code = $this->mail($user, 'Dein Bestätigungscode', 'Code 123456');
        $foreign = MailMessage::factory()->create();
        $this->aiAnswers(['summary' => 'Du sollst dich melden.', 'reason' => '', 'target' => 'erfunden', 'dates' => [['title' => 'Melden', 'date' => '2027-01-11', 'time' => '09:30', 'deadline' => false]]], 1);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token]);

        $this->postJson("/api/v1/mail/messages/{$mail->id}/ask")->assertOk()->assertJsonPath('data.advice.summary', 'Du sollst dich melden.')->assertJsonPath('data.advice.target', null)->assertJsonPath('data.dates.0.time', '09:30');
        $this->getJson("/api/v1/mail/messages/{$mail->id}")->assertJsonPath('data.ai_ready', true)->assertJsonPath('data.advice.summary', 'Du sollst dich melden.');
        $this->postJson("/api/v1/mail/messages/{$code->id}/ask")->assertStatus(422);
        $this->postJson("/api/v1/mail/messages/{$foreign->id}/ask")->assertNotFound();
    }
}
