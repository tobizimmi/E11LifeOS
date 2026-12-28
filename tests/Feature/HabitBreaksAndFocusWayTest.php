<?php

namespace Tests\Feature;

use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\HabitBreak;
use App\Models\HabitLog;
use App\Models\ReflectionEntry;
use App\Models\User;
use App\Support\Life\FocusWay;
use App\Support\Life\HabitTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class HabitBreaksAndFocusWayTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-14 10:00')); // a Wednesday
    }

    /**
     * @param  list<int>  $daysAgo
     */
    private function done(Habit $habit, array $daysAgo): void
    {
        foreach ($daysAgo as $days) {
            HabitLog::create(['habit_id' => $habit->id, 'date' => today()->subDays($days)->toDateString(), 'value' => 1]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(Habit $habit): array
    {
        return HabitTracker::stats($habit, HabitTracker::logs(collect([$habit]))[$habit->id]);
    }

    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
    }

    public function test_days_of_a_break_neither_end_a_streak_nor_lower_the_share(): void
    {
        [$user] = $this->memberWithHousehold();
        $habit = Habit::factory()->create(['user_id' => $user->id, 'created_at' => today()->subDays(20)]);
        $this->done($habit, [1, 2, 3, 7, ...range(9, 20)]);

        $this->assertSame([3, 80], [$this->stats($habit)['streak'], $this->stats($habit)['rate']]); // 16 of 20

        // Ill from day 8 to day 4; done anyway on day 7, which counts.
        HabitBreak::create(['user_id' => $user->id, 'starts_on' => today()->subDays(8), 'ends_on' => today()->subDays(4), 'reason' => 'ill']);

        $this->assertSame([16, 100, 16], [$this->stats($habit)['streak'], $this->stats($habit)['rate'], $this->stats($habit)['planned']]);
        $this->assertFalse($habit->isDueOn(today()->subDays(5)));
        $this->assertTrue($habit->isDueOn(today()));
    }

    public function test_a_break_lowers_the_goal_of_a_week_and_a_week_off_does_not_count(): void
    {
        [$user] = $this->memberWithHousehold();
        $habit = Habit::factory()->create(['user_id' => $user->id, 'schedule' => Habit::WEEKLY, 'per_week' => 3, 'created_at' => today()->startOfWeek()->subWeeks(3)]);
        $monday = today()->startOfWeek();
        // Three weeks ago reached, two weeks ago off, last week one time with four days off.
        $this->done($habit, [2 + 21, 2 + 20, 2 + 19, 2 + 7]);
        HabitBreak::create(['user_id' => $user->id, 'starts_on' => $monday->copy()->subWeeks(2), 'ends_on' => $monday->copy()->subWeek()->subDay(), 'reason' => 'holiday']);
        HabitBreak::create(['user_id' => $user->id, 'starts_on' => $monday->copy()->subDays(5), 'ends_on' => $monday->copy()->subDay(), 'reason' => 'ill']);

        $this->assertSame(1, HabitTracker::weekTarget($habit, $monday->copy()->subWeek()));
        $this->assertSame([2, 100, 2], [$this->stats($habit)['streak'], $this->stats($habit)['rate'], $this->stats($habit)['planned']]);
    }

    public function test_a_member_pauses_in_the_journal_and_no_reminder_comes(): void
    {
        [$user] = $this->memberWithHousehold();
        Habit::factory()->create(['user_id' => $user->id, 'name' => 'Lesen', 'reminder_at' => '10:00']);
        $this->actingAs($user);

        Volt::test('journal.index')->call('newBreak')->set('breakForm.ends_on', '2026-10-01')->call('saveBreak')->assertHasErrors('breakForm.ends_on')
            ->set('breakForm.ends_on', '2026-10-16')->call('saveBreak')->assertHasNoErrors()->assertSee('zählt nichts als verpasst')->assertSee('Lesen');
        $this->artisan('habits:remind')->assertSuccessful();
        $this->assertSame(0, $user->notifications()->count());
        Volt::test('dashboard')->call('loadWidgets')->assertOk();

        $this->travel(1)->days();
        $break = HabitBreak::sole();
        Volt::test('journal.index')->call('endBreak', $break->id);
        $this->assertSame('2026-10-14', $break->fresh()->ends_on->toDateString()); // The day already spent stays free.

        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($stranger);
        Volt::test('journal.index')->call('endBreak', $break->id)->assertStatus(404);
    }

    public function test_the_app_pauses_and_resumes_habits(): void
    {
        [$user] = $this->memberWithHousehold();
        Habit::factory()->create(['user_id' => $user->id]);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($user)];

        $id = $this->postJson('/api/v1/habits/breaks', ['starts_on' => '2026-10-14', 'ends_on' => '2026-10-15', 'reason' => 'ill'], $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/habits', $headers)->assertOk()->assertJsonPath('data.break.id', $id)->assertJsonPath('data.habits.0.due', false)->assertJsonPath('data.habits.0.paused', true);
        $this->deleteJson("/api/v1/habits/breaks/{$id}", [], $headers)->assertOk();
        $this->getJson('/api/v1/habits', $headers)->assertJsonPath('data.break', null)->assertJsonPath('data.habits.0.due', true);
    }

    public function test_the_way_leads_from_one_open_step_to_the_next(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $habit = Habit::factory()->create(['user_id' => $user->id, 'name' => 'Lesen']);
        $this->actingAs($user);
        $way = new FocusWay($user, $household->id);

        $this->assertSame(['tidy', 'impulse', 'plan', 'habits', 'success'], array_column($way->stations(FocusWay::DAY), 'key'));
        $this->assertSame('impulse', $way->next(FocusWay::DAY)['key'] ?? null);
        $this->assertSame('habits', $way->next(FocusWay::DAY, 'focus')['key'] ?? null);

        FocusEntry::factory()->create(['user_id' => $user->id, 'household_id' => $household->id, 'date' => today(), 'is_mit' => true]);
        Volt::test('focus.hub')->assertSee('Lesen')->call('tapHabit', $habit->id);
        $done = collect($way->stations(FocusWay::DAY))->where('done', true)->pluck('key')->all();
        $this->assertSame(['tidy', 'plan', 'habits'], $done);

        ReflectionEntry::create(['user_id' => $user->id, 'household_id' => $household->id, 'kind' => ReflectionEntry::KIND_RETRO, 'title' => 'Woche', 'data' => []]);
        $this->assertSame('good', $way->next(FocusWay::WEEK)['key'] ?? null);
        $this->get(route('focus.index'))->assertOk()->assertSee('Weiter: ');
        $this->get(route('focus-hub.index', ['way' => 'goals']))->assertOk()->assertSee('Benennen, was dir wichtig ist');
    }
}
