<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\CalendarSubscription;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Today\DayPlan;
use App\Support\Today\Decisions;
use App\Support\Today\TravelTimes;
use App\Support\Today\WeekReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class WeekReviewAndTravelTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 18:04'); // a Sunday
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function task(string $title, ?string $due, ?string $priority = null, ?string $repeat = null): Item
    {
        $tasks = Collection::tasksFor($this->household->id);
        $task = Item::factory()->todo()->for($this->household)->create(['title' => $title, 'collection_id' => $tasks->id, 'estimate_minutes' => 60, 'created_by' => $this->user->id]);

        foreach (['due' => $due, 'priority' => $priority, 'repeat' => $repeat] as $key => $value) {
            $value !== null && $task->setPropertyValue($tasks->systemProperty($key), $value);
        }

        $task->save();

        return $task;
    }

    private function review(): WeekReview
    {
        return new WeekReview($this->user->refresh(), $this->household->id);
    }

    public function test_it_looks_back_on_what_got_done(): void
    {
        $this->travelTo('2027-01-01 10:00');
        $this->task('Vorletzte Woche', null)->update(['done' => true]);
        $this->travelTo('2027-01-06 10:00');
        $this->task('Steuer', null)->update(['done' => true]);
        $weekly = $this->task('Müll rausbringen', '2027-01-06', repeat: 'weekly');
        $weekly->update(['done' => true]);
        $this->assertFalse($weekly->fresh()->done, 'It opens again for the next week.');
        $this->travelTo('2027-01-10 18:04');

        $this->assertEqualsCanonicalizing(['Steuer', 'Müll rausbringen'], array_column($this->review()->done(), 'title'));
        $this->assertSame(['Vorletzte Woche'], array_column($this->review()->done(1), 'title'));
    }

    public function test_what_is_left_gets_days_with_time_and_is_only_moved_when_accepted(): void
    {
        $late = $this->task('Keller', '2027-01-05');
        $idea = $this->task('Vorsorge prüfen', null, 'high');
        $this->task('Irgendwann', null);
        $fixed = $this->task('Schon geplant', '2027-01-12');

        $plan = array_column($this->review()->plan(), 'date', 'title');
        $this->assertSame(['Keller', 'Vorsorge prüfen'], collect($plan)->keys()->sort()->values()->all());
        $this->assertGreaterThanOrEqual('2027-01-11', min($plan));

        $page = Volt::test('tasks.week')->assertSee('Keller')->assertSet('days.'.$late->id, $plan['Keller'])->set('days.'.$late->id, '2027-01-14')->set('days.'.$idea->id, '')->call('accept')->assertDispatched('toast');
        $this->assertSame(['2027-01-14', null, '2027-01-12'], [$late->fresh()->dueDate(), $idea->fresh()->dueDate(), $fixed->fresh()->dueDate()]);
        $this->assertFalse(WeekReview::due($this->user->refresh()));

        $page->call('takeBack');
        $this->assertSame('2027-01-05', $late->fresh()->dueDate());
    }

    public function test_no_day_gets_more_than_it_can_take(): void
    {
        foreach (range(1, 8) as $number) {
            $this->task('Aufgabe '.$number, '2027-01-04');
        }

        foreach (array_count_values(array_column($this->review()->plan(), 'date')) as $date => $count) {
            $this->assertLessThanOrEqual(3, $count, $date);
        }
    }

    public function test_the_invitation_comes_on_sunday_until_it_is_done_or_switched_off(): void
    {
        $this->artisan('week:remind');
        $this->assertSame(0, $this->user->notifications()->count(), 'Nothing to look at.');

        $this->task('Keller', '2027-01-05');
        $entries = fn (): array => array_column(Decisions::for($this->user->refresh(), $this->household->id)['entries'], 'key');
        $this->assertContains('weekreview', $entries());
        WeekReview::saveReminds($this->user, false);
        $this->artisan('week:remind');
        $this->assertSame(0, $this->user->notifications()->count());
        WeekReview::saveReminds($this->user, true);
        $this->artisan('week:remind');
        $this->assertSame(1, $this->user->notifications()->count());

        WeekReview::finish($this->user);
        $this->assertNotContains('weekreview', $entries());
        $this->travelTo('2027-01-13 10:00');
        $this->assertFalse(WeekReview::due($this->user), 'Not in the middle of the week.');
        $this->travelTo('2027-01-17 10:00');
        $this->assertTrue(WeekReview::due($this->user));
    }

    public function test_the_app_reviews_the_week(): void
    {
        $late = $this->task('Keller', '2027-01-05');
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $this->getJson('/api/v1/day/week')->assertOk()->assertJsonPath('data.plan.0.id', $late->id)->assertJsonPath('data.reminds', true);
        $this->postJson('/api/v1/day/week', ['tasks' => [['id' => $late->id, 'date' => '2027-01-13']]])->assertOk()->assertJsonPath('data.undo.0.due', '2027-01-05');
        $this->assertSame('2027-01-13', $late->fresh()->dueDate());
    }

    // ── Travel times ─────────────────────────────────────────────────────

    private function calendarAndMaps(): void
    {
        Sleep::fake();
        $event = fn (string $title, string $time, string $location): string => "BEGIN:VEVENT\r\nDTSTART;TZID=Europe/Berlin:20270111T{$time}\r\nSUMMARY:{$title}\r\nLOCATION:{$location}\r\nEND:VEVENT\r\n";
        Http::fake([
            'calendar.example.com/*' => Http::response("BEGIN:VCALENDAR\r\n".$event('Geheime Untersuchung', '180000', 'Praxis\, Hauptstraße 5\, 80331 München').$event('Teamrunde', '090000', 'https://zoom.us/j/123').$event('Besprechung', '110000', 'Raum 204').'END:VCALENDAR'),
            'nominatim.openstreetmap.org/*' => Http::response([['lat' => '48.1', 'lon' => '11.5', 'display_name' => 'x', 'name' => 'x', 'category' => 'place', 'type' => 'house']]),
            'routing.openstreetmap.de/*' => Http::response(['routes' => [['duration' => 1500, 'distance' => 12000, 'legs' => [['duration' => 1500, 'distance' => 12000]], 'geometry' => ['coordinates' => [[11.5, 48.1], [11.6, 48.2]]]]]]),
        ]);
        CalendarSubscription::create(['user_id' => $this->user->id, 'household_id' => $this->household->id, 'name' => 'Privat', 'url' => 'https://calendar.example.com/a.ics', 'color' => 'sky', 'visibility' => 'private']);
    }

    /**
     * @return array<string, mixed>
     */
    private function monday(): array
    {
        return (new DayPlan($this->user->refresh(), $this->household->id, Carbon::parse('2027-01-11')))->show();
    }

    public function test_nothing_leaves_the_house_before_it_is_switched_on(): void
    {
        $this->calendarAndMaps();
        $this->artisan('pages:warm');
        $this->assertSame(['Teamrunde · Privat', 'Besprechung · Privat', 'Geheime Untersuchung · Privat'], array_column($this->monday()['timed'], 'title'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'openstreetmap'));
    }

    public function test_the_day_says_when_to_leave_and_only_addresses_are_sent(): void
    {
        $this->calendarAndMaps();
        Volt::test('tasks.day')->set('travel', ['on' => true, 'mode' => 'car', 'address' => 'Bahnhofstr. 1, 80335 München'])->call('saveTravel')->assertHasNoErrors();
        $this->artisan('pages:warm');

        $day = $this->monday();
        $leave = collect($day['timed'])->firstWhere('title', '🚗 Losfahren: Geheime Untersuchung');
        $this->assertSame(['17:30', 25], [$leave['time'] ?? null, $leave['minutes'] ?? null]);
        $this->assertSame(50, $day['load']['planned'], 'There and back.');

        $maps = Http::recorded(fn ($request): bool => str_contains($request->url(), 'openstreetmap'))->map(fn (array $pair): string => urldecode($pair[0]->url()))->implode("\n");
        $this->assertStringContainsString('Hauptstraße 5', $maps);
        $this->assertStringNotContainsString('Untersuchung', $maps);
        $this->assertStringNotContainsString('Raum 204', $maps);
        $this->assertStringNotContainsString('zoom', strtolower($maps));

        Volt::test('tasks.day')->set('travel.on', false)->call('saveTravel');
        $this->assertNull(TravelTimes::settings($this->user->refresh())['home'], 'The address is not kept.');
        $this->assertSame(0, $this->monday()['load']['planned']);
    }

    public function test_an_unknown_address_is_said_and_the_app_can_set_it_too(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::sequence([Http::response([]), Http::response([['lat' => '48.1', 'lon' => '11.5', 'display_name' => 'x', 'name' => 'x', 'category' => 'place', 'type' => 'house']])])]);
        Volt::test('tasks.day')->set('travel', ['on' => true, 'mode' => 'car', 'address' => 'Nirgendwo 99'])->call('saveTravel')->assertHasErrors('travel.address');
        $this->assertFalse(TravelTimes::settings($this->user->refresh())['on']);

        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $this->putJson('/api/v1/day/travel', ['on' => true, 'mode' => 'bike', 'address' => ''])->assertUnprocessable();
        $this->putJson('/api/v1/day/travel', ['on' => true, 'mode' => 'bike', 'address' => 'Bahnhofstr. 1, München'])->assertOk()->assertJsonPath('data.mode', 'bike')->assertJsonPath('data.on', true);
    }

    public function test_only_what_looks_like_an_address_counts(): void
    {
        foreach (['Hauptstr. 5, 80331 München', 'Marienplatz 1', '80331 München', 'Klinikum, Ismaninger Straße 22'] as $text) {
            $this->assertTrue(TravelTimes::isAddress($text), $text);
        }

        foreach (['Raum 204', 'Online', 'https://meet.google.com/abc 80331 München', 'Büro', 'Bei Oma'] as $text) {
            $this->assertFalse(TravelTimes::isAddress($text), $text);
        }
    }
}
