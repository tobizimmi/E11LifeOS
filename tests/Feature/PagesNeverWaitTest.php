<?php

namespace Tests\Feature;

use App\Http\Middleware\RecordSlowRequests;
use App\Models\CalendarSubscription;
use App\Models\User;
use App\Support\IcsCalendar;
use App\Support\Weather;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Pages show what was fetched in advance and never wait for another service themselves.
 */
class PagesNeverWaitTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const DAILY = ['weather_code' => [0], 'temperature_2m_max' => [21.4], 'temperature_2m_min' => [9.6], 'precipitation_probability_max' => [0]];

    public function test_a_page_leaves_the_weather_to_the_background(): void
    {
        Queue::fake();
        Http::fake();

        $this->assertNull(Weather::stored(48.1, 11.5));
        $this->assertNull(Weather::stored(48.1, 11.5));

        Http::assertNothingSent();
        Queue::assertCount(1);
    }

    public function test_the_weather_is_fetched_in_advance_and_stays_when_the_service_is_away(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        User::factory()->create(['weather_latitude' => 48.1, 'weather_longitude' => 11.5]);
        Http::fakeSequence('api.open-meteo.com/*')->push(['daily' => self::DAILY])->pushStatus(502);

        $this->artisan('pages:warm')->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan('pages:warm')->assertSuccessful();

        $this->assertSame(21, Weather::stored(48.1, 11.5)['max'] ?? null);
        Http::assertSentCount(2);
    }

    public function test_a_subscribed_calendar_keeps_its_events_when_the_service_is_away(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $calendar = CalendarSubscription::create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'Verein', 'url' => 'https://example.com/a.ics']);
        Http::fakeSequence('example.com/*')->push("BEGIN:VCALENDAR\nBEGIN:VEVENT\nDTSTART;VALUE=DATE:".today()->format('Ymd')."\nSUMMARY:Training\nEND:VEVENT\nEND:VCALENDAR")->pushStatus(500);

        $this->artisan('pages:warm');
        $this->artisan('pages:warm');

        $this->assertSame(['Training'], array_column(IcsCalendar::eventsBetween($calendar->refresh(), today(), today()), 'title'));
    }

    public function test_a_page_never_asks_the_calendar_service_itself_not_even_after_an_update(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        CalendarSubscription::create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'Proton', 'url' => 'https://example.com/a.ics', 'visibility' => 'private']);
        Http::fake(['example.com/*' => Http::response("BEGIN:VCALENDAR\nBEGIN:VEVENT\nDTSTART;VALUE=DATE:".today()->format('Ymd')."\nSUMMARY:Training\nEND:VEVENT\nEND:VCALENDAR")]);
        $this->artisan('pages:warm');
        Http::assertSentCount(1);

        foreach (range(1, 3) as $visit) {
            // Every update empties the usual cache.
            Cache::store()->flush();
            $this->travel(3)->hours();
            $this->get(route('dashboard'))->assertOk();
            $this->get(route('tasks.day', ['date' => today()->toDateString()]))->assertOk();
        }

        Http::assertSentCount(1);
    }

    public function test_a_calendar_nobody_fetched_yet_is_left_to_the_background(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $calendar = CalendarSubscription::create(['household_id' => $household->id, 'user_id' => $user->id, 'name' => 'Neu', 'url' => 'https://example.com/a.ics']);
        Queue::fake();
        Http::fake();

        $this->assertSame([], IcsCalendar::eventsBetween($calendar, today(), today()));
        $this->assertSame([], IcsCalendar::eventsBetween($calendar->refresh(), today(), today()));

        Http::assertNothingSent();
        Queue::assertCount(1);
    }

    public function test_a_slow_request_names_its_component_and_the_service_it_waited_for(): void
    {
        Http::fake(function () {
            usleep(1_100_000);

            return Http::response();
        });
        $request = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'dashboard']])]]]);
        $request->setRouteResolver(fn (): Route => (new Route('POST', 'livewire/update', []))->name('default.livewire.update'));

        (new RecordSlowRequests)->handle($request, function (): Response {
            Http::get('https://slow.example.com/data');

            return new Response;
        });

        $slow = Cache::store('monitoring')->get(RecordSlowRequests::SLOW_KEY)[0];
        $this->assertSame(['livewire:dashboard', 'slow.example.com'], [$slow['route'], $slow['host']]);
        $this->assertGreaterThan(1000, $slow['waited']);
    }
}
