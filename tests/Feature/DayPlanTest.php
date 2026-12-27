<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\FocusEntry;
use App\Models\Habit;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Today\DayPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class DayPlanTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private const DAY = '2027-01-05'; // a Tuesday with 120 minutes for tasks

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::DAY.' 08:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function task(string $title, ?string $due = self::DAY, ?int $minutes = 30, ?string $priority = null, ?Household $household = null): Item
    {
        $household ??= $this->household;
        $tasks = Collection::tasksFor($household->id);
        $task = Item::factory()->todo()->for($household)->create(['title' => $title, 'collection_id' => $tasks->id, 'estimate_minutes' => $minutes]);
        $task->setPropertyValue($tasks->systemProperty('due'), $due);

        if ($priority !== null) {
            $task->setPropertyValue($tasks->systemProperty('priority'), $priority);
        }

        $task->save();

        return $task;
    }

    private function plan(string $day = self::DAY): DayPlan
    {
        return new DayPlan($this->user->refresh(), $this->household->id, Carbon::parse($day));
    }

    public function test_the_suggestion_fits_into_the_time_and_starts_with_what_is_important(): void
    {
        $this->task('Steuer', null, 60, 'high');
        $this->task('Keller', self::DAY, 60);
        $this->task('Garage', self::DAY, 120);
        $this->task('Anruf', null, 10);
        $this->task('Irgendwann in drei Wochen', '2027-01-26', 10);

        $suggestion = $this->plan()->suggest();
        $this->assertSame(['Steuer', 'Keller'], array_column($suggestion['top'], 'title'));
        $this->assertSame([], $suggestion['small'], 'The two take all of the time.');
        $this->assertContains('Garage', array_column($suggestion['spare'], 'title'));
        $this->assertNotContains('Irgendwann in drei Wochen', array_column([...$suggestion['top'], ...$suggestion['small'], ...$suggestion['spare']], 'title'));
    }

    public function test_the_plan_is_swapped_accepted_and_taken_back(): void
    {
        $important = $this->task('Steuer', null, 60, 'high');
        $late = $this->task('Keller', '2027-01-03', 30);
        $other = $this->task('Garage', self::DAY, 90);

        $page = Volt::test('tasks.day-plan', ['date' => self::DAY])->call('startPlanning')->assertSee('Steuer');
        $this->assertNull($important->fresh()->dueDate(), 'Nothing changes before it is accepted.');

        $page->call('dropPick', $late->id)->assertSet('without', [$late->id])->set('clear', true)->call('accept')->assertDispatched('toast');
        $this->assertSame(self::DAY, $important->fresh()->dueDate());
        $this->assertSame('2027-01-06', $other->fresh()->dueDate());
        $this->assertSame('2027-01-03', $late->fresh()->dueDate());
        $this->assertTrue(collect($this->plan()->show()['open'])->firstWhere('id', $important->id)['top']);

        $page->call('takeBack');
        $this->assertNull($important->fresh()->dueDate());
        $this->assertSame(self::DAY, $other->fresh()->dueDate());
    }

    public function test_a_swapped_task_makes_room_for_the_next_one(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $title) {
            $this->task($title, self::DAY, 40);
        }

        $page = Volt::test('tasks.day-plan', ['date' => self::DAY])->call('startPlanning');
        [$first] = $page->get('top');
        $this->assertCount(3, $page->get('top'));
        $page->call('swap', $first);
        $this->assertCount(3, $page->get('top'));
        $this->assertNotContains($first, $page->get('top'));
    }

    public function test_only_three_tasks_of_a_day_can_be_important(): void
    {
        $tasks = array_map(fn (string $title): Item => $this->task($title), ['A', 'B', 'C', 'D']);

        foreach (array_slice($tasks, 0, 3) as $task) {
            $this->assertTrue($this->plan()->setTop($task->id, true));
        }

        $this->assertFalse($this->plan()->setTop($tasks[3]->id, true));
        $this->plan()->setTop($tasks[0]->id, false);
        $this->assertTrue($this->plan()->setTop($tasks[3]->id, true));
    }

    public function test_blocks_take_their_time_and_a_habit_is_ticked_off_with_its_block(): void
    {
        $habit = Habit::factory()->create(['user_id' => $this->user->id, 'name' => 'Laufen']);
        $page = Volt::test('tasks.day-plan', ['date' => self::DAY])->assertSee('Laufen');
        $page->call('addOffer', 0)
            ->set('block', ['title' => 'Spielplatz', 'minutes' => '60', 'time' => '16:00'])->call('addOwn')->assertHasNoErrors()->assertSee('Spielplatz');

        $day = $this->plan()->show();
        $this->assertSame(90, $day['load']['planned']);
        $this->assertSame(['16:00'], array_column($day['timed'], 'time'));
        $this->assertNotContains('habit', array_column($day['blocks'], 'kind'));

        $page->call('toggleBlock', FocusEntry::where('kind', 'habit')->value('id'));
        $this->assertSame(60, $this->plan()->show()['load']['planned']);
        $this->assertSame(1, $habit->logs()->count());
    }

    public function test_blocks_and_tasks_of_others_stay_out_of_reach(): void
    {
        [$stranger, $theirs] = $this->memberWithHousehold();
        $foreign = $this->task('Fremd', self::DAY, 30, null, $theirs);
        $block = (new DayPlan($stranger, $theirs->id, today()))->addBlock(DayPlan::OWN, 'Fremder Block', 30);

        $this->get(route('tasks.day'))->assertOk()->assertDontSee('Fremd');
        $this->assertFalse($this->plan()->setTop($foreign->id, true));
        $this->assertSame([], $this->plan()->apply([$foreign->id], []));

        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $this->putJson('/api/v1/day/blocks/'.$block->id, ['done' => true])->assertNotFound();
        $this->deleteJson('/api/v1/day/blocks/'.$block->id)->assertNotFound();
        $this->postJson('/api/v1/day/blocks', ['kind' => 'habit', 'title' => 'x', 'minutes' => 30, 'ref_id' => 999])->assertUnprocessable();
    }

    public function test_the_app_plans_the_day(): void
    {
        $task = $this->task('Steuer', null, 60, 'high');
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));

        $this->getJson('/api/v1/day/suggestion?date=2027-01-06')->assertOk()->assertJsonPath('data.top.0.id', $task->id);
        $undo = $this->postJson('/api/v1/day/plan', ['date' => '2027-01-06', 'top' => [$task->id], 'small' => []])->assertOk()
            ->assertJsonPath('data.day.open.0.top', true)->json('data.undo');
        $this->assertSame('2027-01-06', $task->fresh()->dueDate());

        $id = $this->postJson('/api/v1/day/blocks', ['date' => '2027-01-06', 'kind' => 'way', 'title' => 'Weg', 'minutes' => 20])->assertCreated()->json('data.open.1.id');
        $this->putJson('/api/v1/day/blocks/'.$id, ['time' => '17:30'])->assertOk()->assertJsonPath('data.timed.0.time', '17:30');
        $this->deleteJson('/api/v1/day/blocks/'.$id)->assertOk()->assertJsonPath('data.timed', []);

        $this->postJson('/api/v1/today/undo', ['tasks' => $undo])->assertOk();
        $this->assertNull($task->fresh()->dueDate());
        $this->getJson('/api/v1/day?date=2027-01-01')->assertUnprocessable();
    }
}
