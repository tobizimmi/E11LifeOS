<?php

namespace Tests\Feature;

use App\Models\CalendarConnection;
use App\Models\CalendarExport;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Calendar\GoogleCalendar;
use App\Support\CalendarEvents;
use App\Support\QuickCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class GoogleExportTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private CalendarConnection $connection;

    /** @var array<string, array<string, mixed>> The calendar at Google, by event id. */
    private array $google = [];

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-21 09:00');
        config(['services.google_calendar' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://app.test/callback']]);
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->connection = CalendarConnection::create(['user_id' => $this->user->id, 'provider' => 'google', 'calendar_id' => 'primary', 'access_token' => 'token', 'token_expires_at' => now()->addYear(), 'export_sources' => [CalendarEvents::TASKS]]);

        // A small Google Calendar that remembers what is written.
        Http::fake(function (Request $request) {
            $id = str_contains($request->url(), '/events/') ? basename((string) parse_url($request->url(), PHP_URL_PATH)) : null;

            if ($request->method() === 'GET') {
                return Http::response(['items' => array_values($this->google)]);
            }

            $this->calls[] = $request->method();

            if ($request->method() === 'POST' && isset($request['id'])) {
                if (isset($this->google[$request['id']])) {
                    return Http::response([], 409);
                }

                $this->google[$request['id']] = $request->data();
            } elseif ($request->method() === 'PATCH') {
                $this->google[$id] = $request->data() + ['id' => $id] + ($this->google[$id] ?? []);
            } elseif ($request->method() === 'DELETE') {
                unset($this->google[$id]);
            }

            return Http::response(['id' => $id]);
        });
    }

    private function task(string $title, string $date, ?string $time = null): Item
    {
        $task = QuickCapture::task($this->user, $this->household->id, $title, $date);
        $task->update(['due_time' => $time]);

        return $task;
    }

    /**
     * @return list<string>
     */
    private function sync(): array
    {
        $this->calls = [];
        GoogleCalendar::sync($this->connection->refresh());

        return $this->calls;
    }

    public function test_dates_are_written_once_changed_and_removed(): void
    {
        $task = $this->task('Zahnarzt', '2026-10-23', '14:30');
        $this->task('Müll', '2026-10-24');

        $this->assertSame(['POST', 'POST'], $this->sync());
        $event = collect($this->google)->firstWhere('summary', 'Zahnarzt');
        $this->assertSame(['2026-10-23T14:30:00+02:00', '2026-10-23T15:00:00+02:00', 'private'], [$event['start']['dateTime'], $event['end']['dateTime'], $event['visibility']]);
        $this->assertSame(['2026-10-24', '2026-10-25'], [collect($this->google)->firstWhere('summary', 'Müll')['start']['date'], collect($this->google)->firstWhere('summary', 'Müll')['end']['date']]);

        // Nothing new: nothing is sent, and our own events do not come back as foreign ones.
        $this->assertSame([], $this->sync());
        $this->assertSame([], $this->connection->refresh()->cached_events);

        $task->update(['title' => 'Zahnarzt Dr. Weiß']);
        $this->assertSame(['PATCH'], $this->sync());

        $task->update(['done' => true]);
        $this->assertSame(['DELETE'], $this->sync());
        $this->assertSame(['Müll'], array_column($this->google, 'summary'));
    }

    public function test_an_interrupted_run_does_not_write_an_event_twice(): void
    {
        $this->task('Zahnarzt', '2026-10-23');
        $this->sync();
        CalendarExport::query()->delete();

        $this->assertSame(['POST', 'PATCH'], $this->sync());
        $this->assertCount(1, $this->google);
    }

    public function test_a_task_moved_in_google_moves_here_unless_it_was_changed_here(): void
    {
        $task = $this->task('Zahnarzt', '2026-10-23', '14:30');
        $this->sync();
        $id = array_key_first($this->google);

        $this->google[$id]['start'] = ['dateTime' => '2026-10-26T09:15:00+01:00'];
        $this->sync();
        $this->assertSame(['2026-10-26', '09:15'], [$task->refresh()->dueDate(), $task->due_time]);

        // Changed on both sides: the app counts, and Google is put right.
        $this->google[$id]['start'] = ['dateTime' => '2026-10-28T10:00:00+01:00'];
        $task->update(['due_time' => '11:00']);
        $this->sync();
        $this->assertSame(['2026-10-26', '11:00'], [$task->refresh()->dueDate(), $task->due_time]);
        $this->assertSame('2026-10-26T11:00:00+01:00', $this->google[$id]['start']['dateTime']);
    }

    public function test_an_event_deleted_in_google_stays_away_until_the_task_changes(): void
    {
        $task = $this->task('Zahnarzt', '2026-10-23');
        $this->sync();
        $this->google = [];

        $this->assertSame([], $this->sync());
        $this->assertSame([], $this->sync());
        $this->assertFalse((bool) $task->refresh()->done);

        $task->update(['due_time' => '08:00']);
        $this->assertSame(['PATCH'], $this->sync());
    }

    public function test_only_chosen_and_visible_dates_are_written_and_foreign_events_stay_untouched(): void
    {
        [$other] = [User::factory()->create()];
        $this->household->users()->attach($other, ['role' => 'member', 'joined_at' => now()]);
        Item::factory()->create(['household_id' => $this->household->id, 'collection_id' => Collection::tasksFor($this->household->id)->id, 'type' => Item::TYPE_TODO, 'title' => 'Geheim', 'visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $other->id]);
        $this->google['fremd'] = ['id' => 'fremd', 'summary' => 'Konzert', 'start' => ['date' => '2026-10-25']];
        $this->task('Zahnarzt', '2026-10-23');
        $this->sync();

        $this->assertSame(['Konzert', 'Zahnarzt'], array_column($this->google, 'summary'));
        $this->assertSame(['Konzert'], array_column($this->connection->refresh()->cached_events, 'title'));

        // Switched off: only what the app wrote disappears.
        $this->connection->update(['export_sources' => []]);
        $this->sync();
        $this->assertSame(['fremd'], array_keys($this->google));
        $this->assertSame(0, CalendarExport::count());
    }

    public function test_the_member_chooses_and_disconnecting_cleans_up(): void
    {
        $this->task('Zahnarzt', '2026-10-23');
        $this->connection->update(['export_sources' => null]);
        $this->sync();
        $this->assertSame([], $this->google);

        $this->actingAs($this->user);
        $page = Volt::test('profile.calendar-sync-form')->assertSee('Auch in Google eintragen')->call('toggleExport', CalendarEvents::TASKS);
        $this->assertCount(1, $this->google);
        $page->call('toggleExport', CalendarEvents::GOOGLE)->assertStatus(422);

        Volt::test('profile.calendar-sync-form')->call('disconnect');
        $this->assertSame([[], 0], [$this->google, CalendarConnection::count()]);
    }

    public function test_the_app_chooses_what_goes_to_google(): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/account', $headers)->assertOk()->assertJsonPath('data.google_calendar.sources.0', ['key' => 'tasks', 'label' => 'Aufgaben', 'on' => true]);
        $this->putJson('/api/v1/account/google-calendar/export', ['source' => 'dates', 'on' => true], $headers)->assertOk();
        $this->putJson('/api/v1/account/google-calendar/export', ['source' => 'tasks', 'on' => false], $headers)->assertOk();
        $this->assertSame(['dates'], $this->connection->refresh()->exportSources());
        $this->putJson('/api/v1/account/google-calendar/export', ['source' => 'google', 'on' => true], $headers)->assertUnprocessable();
    }
}
