<?php

namespace Tests\Feature;

use App\Models\Dashboard;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\OdysseyPlan;
use App\Models\Trip;
use App\Models\TripPackingItem;
use App\Models\User;
use App\Support\Life\Journal;
use App\Support\Mail\Mailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * The newer web areas for the mobile app: focus overview, impulses, reflection, Mandala, own
 * templates, several dashboards, task planning, packing quantities and taking mails over.
 */
class ApiGrowthTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_hub_and_values(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        OdysseyPlan::create(['user_id' => $user->id, 'household_id' => $household->id, 'variant' => 'current', 'next_step' => 'Kurs buchen']);

        $this->postJson('/api/v1/growth/values', ['value' => 'Ehrlich sein'], $headers)->assertCreated()->assertJsonPath('data.values', ['Ehrlich sein']);
        $this->postJson('/api/v1/growth/values', ['value' => 'Ehrlich sein'], $headers)->assertJsonCount(1, 'data.values');
        $this->getJson('/api/v1/growth', $headers)->assertOk()->assertJsonPath('data.values.0', 'Ehrlich sein')->assertJsonPath('data.next_steps.0.step', 'Kurs buchen');
        $this->getJson('/api/v1/today', $headers)->assertOk()->assertJsonPath('data.next_steps.0.step', 'Kurs buchen')->assertJsonPath('data.budgets', []);
        $this->postJson('/api/v1/growth/values/remove', ['value' => 'Ehrlich sein'], $headers)->assertOk()->assertJsonPath('data.values', []);
    }

    public function test_impulses_keep_streak_notes_and_reminder(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 09:00:00'));
        [$user] = $this->memberWithHousehold();
        $user->forceFill(['focus_data' => ['impulse_log' => ['2026-06-13', '2026-06-14'], 'values' => ['bleibt']]])->save();
        $headers = $this->headersFor($user);

        $this->getJson('/api/v1/growth/impulses', $headers)->assertOk()->assertJsonPath('data.streak', 2)->assertJsonPath('data.seen_today', false)->assertJsonPath('data.reminder', false);
        $this->postJson('/api/v1/growth/impulses/seen', [], $headers)->assertOk()->assertJsonPath('data.streak', 3)->assertJsonPath('data.seen_today', true);
        $this->postJson('/api/v1/growth/impulses/seen', [], $headers)->assertJsonPath('data.streak', 2);
        $this->postJson('/api/v1/growth/impulses/kawa/kept', [], $headers)->assertOk()->assertJsonPath('data.active', true);
        $this->postJson('/api/v1/growth/impulses/kawa/kept', [], $headers)->assertJsonPath('data.active', false);
        $this->postJson('/api/v1/growth/impulses/unsinn/kept', [], $headers)->assertNotFound();
        $this->putJson('/api/v1/growth/reminder', ['enabled' => true], $headers)->assertOk()->assertJsonPath('data.reminder', true);

        $id = $this->postJson('/api/v1/growth/notes', ['text' => 'Merken'], $headers)->assertCreated()->assertJsonPath('data.notes.0.text', 'Merken')->json('data.notes.0.id');
        $this->deleteJson("/api/v1/growth/notes/{$id}", [], $headers)->assertOk()->assertJsonCount(0, 'data.notes');
        $this->assertSame(['bleibt'], $user->fresh()->focus_data['values']);
    }

    public function test_reflections_and_mandalas_are_private(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $id = $this->postJson('/api/v1/reflections', ['kind' => 'aufreger', 'trigger' => 'Stau', 'learn' => 'Früher los'], $headers)->assertCreated()->assertJsonPath('data.title', 'Stau')->json('data.id');
        $this->postJson('/api/v1/reflections', ['kind' => 'aufreger'], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/reflections', ['kind' => 'gratitude', 'items' => ['Sonne', '']], $headers)->assertCreated()->assertJsonPath('data.data.items', ['Sonne']);
        $this->postJson('/api/v1/reflections', ['kind' => 'retro', 'good' => 'Viel geschafft', 'period' => 'month'], $headers)->assertCreated()->assertJsonPath('data.data.period', 'month');
        $this->postJson('/api/v1/reflections', ['kind' => 'abc', 'topic' => 'Lernen', 'items' => ['A' => 'Anfangen', 'B' => null, '1' => 'nein']], $headers)->assertCreated()->assertJsonPath('data.data.items', ['A' => 'Anfangen']);
        $this->getJson('/api/v1/reflections', $headers)->assertOk()->assertJsonCount(1, 'data.aufreger')->assertJsonCount(1, 'data.abc');

        $plan = $this->postJson('/api/v1/mandalas', ['center' => 'Marathon', 'themes' => ['Training', null, 'Schlaf'], 'actions' => [['Laufen', null], [], ['22 Uhr ins Bett']]], $headers)
            ->assertCreated()->assertJsonCount(8, 'data.themes')->assertJsonPath('data.actions.2.0', '22 Uhr ins Bett')->assertJsonPath('data.actions.1', [])->json('data.id');
        $this->putJson("/api/v1/mandalas/{$plan}", ['center' => 'Halbmarathon', 'themes' => [], 'actions' => []], $headers)->assertOk()->assertJsonPath('data.center', 'Halbmarathon');

        $other = $this->headersFor($this->addMemberTo($household));
        $this->getJson('/api/v1/mandalas', $other)->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson("/api/v1/mandalas/{$plan}", [], $other)->assertNotFound();
        $this->deleteJson("/api/v1/reflections/{$id}", [], $other)->assertNotFound();
        $this->deleteJson("/api/v1/reflections/{$plan}", [], $headers = $this->headersFor($user))->assertNotFound();
        $this->deleteJson("/api/v1/reflections/{$id}", [], $headers)->assertOk();
        $this->deleteJson("/api/v1/mandalas/{$plan}", [], $headers)->assertOk();
    }

    public function test_the_journal_has_the_daily_question(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $day = today()->toDateString();

        $this->putJson("/api/v1/journal/{$day}", ['reflection' => 'Ein ruhiger Moment'], $headers)->assertOk()->assertJsonPath('data.reflection', 'Ein ruhiger Moment');
        $this->getJson('/api/v1/journal', $headers)->assertOk()->assertJsonPath('data.reflection_questions', Journal::reflectionQuestions())->assertJsonPath('data.entries.0.reflection', 'Ein ruhiger Moment');
    }

    public function test_own_templates_work_for_tasks_and_trips(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $body = ['name' => 'Zelten', 'private' => true, 'quantities' => true, 'items' => [['label' => 'Socken', 'category' => 'clothes', 'quantity' => 7, 'scale' => true], ['label' => 'Zelt']]];

        $this->postJson('/api/v1/checklist-templates', ['items' => []] + $body, $headers)->assertUnprocessable();
        $id = $this->postJson('/api/v1/checklist-templates', $body, $headers)->assertCreated()->assertJsonPath('data.items.1', ['label' => 'Zelt', 'category' => 'other', 'quantity' => 1, 'scale' => false])->json('data.id');
        $this->assertSame([['Socken', 7], ['Zelt', null]], array_map(fn (array $entry) => [$entry['text'], $entry['qty'] ?? null], $this->taskTemplatesApplied($headers, $id)));

        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'starts_on' => '2026-07-01', 'ends_on' => '2026-07-03']);
        $this->getJson('/api/v1/trips/templates', $headers)->assertOk()->assertJsonFragment(['key' => "own-{$id}", 'count' => 2, 'own' => true]);
        $this->postJson("/api/v1/trips/{$trip->id}/template", ['template' => "own-{$id}"], $headers)->assertOk()->assertJsonPath('data.added', 2);
        $this->assertSame(3, TripPackingItem::where('trip_id', $trip->id)->where('label', 'Socken')->value('quantity'));
        $this->postJson("/api/v1/trips/{$trip->id}/template", ['template' => 'unsinn'], $headers)->assertUnprocessable();
        $this->postJson("/api/v1/trips/{$trip->id}/save-template", ['name' => 'Vom Zelten'], $headers)->assertCreated();

        $other = $this->headersFor($this->addMemberTo($household));
        $this->putJson("/api/v1/checklist-templates/{$id}", $body, $other)->assertNotFound();
        $this->getJson('/api/v1/checklist-templates', $other)->assertOk()->assertJsonCount(1, 'data.templates')->assertJsonPath('data.templates.0.name', 'Vom Zelten');

        $headers = $this->headersFor($user);
        $this->putJson("/api/v1/checklist-templates/{$id}", ['name' => 'Wochenstart', 'quantities' => false, 'items' => [['label' => 'Müll']]], $headers)->assertOk()->assertJsonPath('data.quantities', false)->assertJsonPath('data.private', true);
        $this->deleteJson("/api/v1/checklist-templates/{$id}", [], $headers)->assertOk();
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<array{text: string, qty?: int}>
     */
    private function taskTemplatesApplied(array $headers, int $template): array
    {
        $this->postJson("/api/v1/task-templates/own-{$template}/apply", ['date' => '2026-07-01'], $headers)->assertCreated();
        $task = collect($this->getJson('/api/v1/tasks', $headers)->json('data'))->firstWhere('title', 'Zelten');

        return $this->getJson("/api/v1/tasks/{$task['id']}", $headers)->json('data.subtasks');
    }

    public function test_packing_counts_and_personal_lists(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $member = $this->addMemberTo($household);
        $trip = Trip::factory()->create(['household_id' => $household->id, 'created_by' => $user->id]);
        $headers = $this->headersFor($user);

        $shared = $this->postJson("/api/v1/trips/{$trip->id}/packing", ['label' => 'Shirts', 'quantity' => 4, 'personal' => false], $headers)->assertCreated()->assertJsonPath('data.personal', false)->json('data.id');
        $own = $this->postJson("/api/v1/trips/{$trip->id}/packing", ['label' => 'Tagebuch'], $headers)->assertCreated()->assertJsonPath('data.personal', true)->json('data.id');

        $this->putJson("/api/v1/trip-packing/{$shared}", ['packed_count' => 3], $headers)->assertOk()->assertJsonPath('data.packed', false)->assertJsonPath('data.packed_count', 3);
        $this->putJson("/api/v1/trip-packing/{$shared}", ['label' => 'T-Shirts', 'packed' => false], $headers)->assertOk()->assertJsonPath('data.packed_count', 3);
        $this->putJson("/api/v1/trip-packing/{$shared}", ['quantity' => 3], $headers)->assertOk()->assertJsonPath('data.packed', true);
        $this->putJson("/api/v1/trip-packing/{$own}", ['packed' => true], $headers)->assertOk()->assertJsonPath('data.packed_count', 1);

        $other = $this->headersFor($member);
        $this->getJson("/api/v1/trips/{$trip->id}", $other)->assertOk()->assertJsonCount(1, 'data.packing')->assertJsonPath('data.packing.0.label', 'T-Shirts');
        $this->putJson("/api/v1/trip-packing/{$own}", ['packed' => false], $other)->assertNotFound();
        $this->deleteJson("/api/v1/trip-packing/{$own}", [], $other)->assertNotFound();

        $this->postJson("/api/v1/trips/{$trip->id}/unpack", [], $this->headersFor($user))->assertOk();
        $this->assertSame(0, (int) TripPackingItem::where('trip_id', $trip->id)->sum('packed_count'));
    }

    public function test_task_planning_is_either_estimated_or_exact(): void
    {
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $id = $this->postJson('/api/v1/tasks', ['text' => 'Keller aufräumen'], $headers)->assertCreated()->assertJsonPath('data.estimate', null)->json('data.id');

        $this->getJson("/api/v1/tasks/{$id}", $headers)->assertJsonPath('data.needs_info', true);
        $this->putJson("/api/v1/tasks/{$id}/details", ['estimate' => 90], $headers)->assertOk()->assertJsonPath('data.estimate', 90)->assertJsonPath('data.needs_info', false);
        $this->putJson("/api/v1/tasks/{$id}/details", ['start_time' => '14:00', 'end_time' => '13:00'], $headers)->assertOk()
            ->assertJsonPath('data.estimate', null)->assertJsonPath('data.start_time', '14:00')->assertJsonPath('data.end_time', null)->assertJsonPath('data.due', today()->toDateString());
        $this->putJson("/api/v1/tasks/{$id}/details", ['start_time' => '25:00'], $headers)->assertUnprocessable();
        $this->putJson("/api/v1/tasks/{$id}/details", ['start_time' => null], $headers)->assertOk()->assertJsonPath('data.start_time', null);
    }

    public function test_several_dashboards(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $first = $this->getJson('/api/v1/dashboard', $headers)->assertOk()->assertJsonCount(1, 'data.dashboards')->assertJsonFragment(['key' => 'impulse', 'link' => '/impulses'])->json('data.dashboard');

        $phone = $this->postJson('/api/v1/dashboards', ['name' => 'Handy'], $headers)->assertCreated()->json('data.id');
        $this->putJson("/api/v1/dashboards/{$phone}", ['device' => 'mobile', 'name' => 'Unterwegs'], $headers)->assertOk()->assertJsonPath('data.name', 'Unterwegs');
        $this->getJson('/api/v1/dashboard', $headers)->assertJsonPath('data.dashboard', $phone);

        $this->putJson('/api/v1/dashboard', ['dashboard' => $first, 'widgets' => ['inbox']], $headers)->assertOk();
        $this->assertSame(['inbox', 'smart_home_board'], array_values(array_intersect(Dashboard::find($first)->widgets, ['inbox', 'smart_home_board', 'tasks'])));
        $this->assertContains('tasks', Dashboard::find($phone)->widgets);

        $other = $this->headersFor($this->addMemberTo($household));
        $this->getJson("/api/v1/dashboard?dashboard={$phone}", $other)->assertNotFound();
        $this->deleteJson("/api/v1/dashboards/{$phone}", [], $other)->assertNotFound();

        $headers = $this->headersFor($user);
        $this->deleteJson("/api/v1/dashboards/{$phone}", [], $headers)->assertOk();
        $this->deleteJson("/api/v1/dashboards/{$first}", [], $headers)->assertUnprocessable();
    }

    public function test_capture_preview_saves_nothing(): void
    {
        [$user] = $this->memberWithHousehold();

        $this->postJson('/api/v1/capture/preview', ['text' => 'Einkauf: Milch, Brot'], $this->headersFor($user))->assertOk()->assertJsonPath('data.kind', 'shopping');
        $this->assertDatabaseCount('shopping_list_entries', 0);
    }

    public function test_a_mail_is_taken_over_with_link_and_attachments(): void
    {
        Storage::fake('secure');
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $account = MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $household->id]);
        $mail = MailMessage::factory()->create([
            'mail_account_id' => $account->id, 'subject' => 'Rechnung', 'body_text' => 'Bitte zahlen', 'message_id' => '<abc@example.com>', 'unsubscribe' => '<https://news.example.com/ab>',
            'attachments_meta' => [['name' => 'rechnung.pdf', 'mime' => 'application/pdf', 'size' => 8], ['name' => 'seite.html', 'mime' => 'text/html', 'size' => 8]],
        ]);
        $raw = "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nBitte zahlen\r\n--b\r\nContent-Type: application/pdf; name=\"rechnung.pdf\"\r\nContent-Disposition: attachment; filename=\"rechnung.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('%PDF-1.4')."\r\n--b--\r\n";
        $this->mock(Mailbox::class, function (MockInterface $mailbox) use ($raw) {
            $mailbox->shouldReceive('open')->twice();
            $mailbox->shouldReceive('selectFolder')->twice()->andReturn([]);
            $mailbox->shouldReceive('uidFetch')->twice()->andReturn(['raw' => $raw, 'flags' => []]);
            $mailbox->shouldReceive('logout')->twice();
        });

        $this->getJson("/api/v1/mail/messages/{$mail->id}", $headers)->assertOk()->assertJsonPath('data.unsubscribe_url', 'https://news.example.com/ab')->assertJsonPath('data.linkable', true)->assertJsonPath('data.attachments.0.savable', true)->assertJsonPath('data.attachments.1.savable', false);
        $task = $this->postJson("/api/v1/mail/messages/{$mail->id}/task", ['with_text' => false, 'with_link' => true, 'with_attachments' => true], $headers)->assertOk()->assertJsonPath('data.attachments', 1)->json('data.id');
        $notes = (string) $this->getJson("/api/v1/tasks/{$task}", $headers)->assertOk()->json('data.notes');
        $this->assertStringContainsString('ref=', $notes);
        $this->assertStringNotContainsString('Bitte zahlen', $notes);
        $this->assertDatabaseHas('attachments', ['item_id' => $task, 'original_name' => 'rechnung.pdf']);

        $this->postJson("/api/v1/mail/messages/{$mail->id}/attachments/0/files", [], $headers)->assertCreated()->assertJsonPath('data.name', 'rechnung.pdf');
        $this->postJson("/api/v1/mail/messages/{$mail->id}/attachments/1/files", [], $headers)->assertUnprocessable();
        $this->getJson('/api/v1/mail/lookup?ref='.urlencode('<abc@example.com>'), $headers)->assertOk()->assertJsonPath('data.id', $mail->id);
        $this->getJson('/api/v1/mail/lookup?ref='.urlencode('<abc@example.com>'), $this->headersFor($this->addMemberTo($household)))->assertNotFound();
    }
}
