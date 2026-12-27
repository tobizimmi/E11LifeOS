<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use App\Support\Pantry;
use App\Support\Shopping\ShoppingNeeds;
use App\Support\Shopping\ShoppingTrip;
use App\Support\ShoppingLists;
use App\Support\TaskContext;
use App\Support\Today\DayLoad;
use App\Support\Today\DayPlan;
use App\Support\Today\Decisions;
use App\Support\Today\Errands;
use App\Support\Today\OpenTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ShoppingNeedsAndErrandsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private ShoppingList $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-05 10:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->list = ShoppingList::defaultFor($this->household->id);
        $this->actingAs($this->user);
    }

    private function task(string $title, ?string $due = null, ?int $minutes = null): Item
    {
        $tasks = Collection::tasksFor($this->household->id);
        $task = Item::factory()->todo()->for($this->household)->create(['title' => $title, 'collection_id' => $tasks->id, 'estimate_minutes' => $minutes]);
        $task->setPropertyValue($tasks->systemProperty('due'), $due);
        $task->save();

        return $task;
    }

    /**
     * @return array<string, array{label: string, quantity: ?string, reason: string}>
     */
    private function needs(?User $user = null): array
    {
        return array_column(ShoppingNeeds::for($user ?? $this->user, $this->list), null, 'label');
    }

    /**
     * @param  list<array{name: string, amount: string, unit: string}>  $ingredients
     */
    private function meal(string $title, array $ingredients, string $visibility = Item::VISIBILITY_SHARED): void
    {
        $recipe = Recipe::factory()->create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'title' => $title, 'servings' => 2, 'visibility' => $visibility, 'ingredients' => $ingredients]);
        MealPlan::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'date' => '2027-01-05', 'meal_type' => 'dinner', 'recipe_id' => $recipe->id, 'title' => 'Abendessen', 'servings' => 2]);
    }

    public function test_the_meals_of_the_week_say_what_is_missing(): void
    {
        $this->meal('Suppe', [['name' => 'Linsen', 'amount' => '200', 'unit' => 'g'], ['name' => 'Karotte', 'amount' => '3', 'unit' => ''], ['name' => 'Salz', 'amount' => '1', 'unit' => 'Prise'], ['name' => 'Reis', 'amount' => '100', 'unit' => 'g']]);
        Pantry::ensure($this->user, $this->household->id);
        Pantry::add($this->user, $this->household->id, ['name' => 'Reis', 'quantity' => 500.0, 'unit' => 'g', 'minimum' => null, 'best_before' => null, 'kind' => 'food', 'place' => '']);
        ShoppingLists::add($this->list, 'Karotten', null, $this->user->id);

        $this->assertSame(['Linsen'], array_keys($this->needs()));
        $this->assertSame('Für Suppe', $this->needs()['Linsen']['reason']);

        Volt::test('shopping-list.index')->assertSee('Fehlt noch etwas?')->call('addNeed', 'Linsen');
        $this->assertSame('200 g', $this->list->entries()->where('label', 'Linsen')->value('quantity'));
        $this->assertSame([], $this->needs());
    }

    public function test_the_ingredients_of_a_private_recipe_stay_private(): void
    {
        $partner = $this->addMemberTo($this->household);
        $this->meal('Geburtstagstorte', [['name' => 'Marzipan', 'amount' => '200', 'unit' => 'g']], Item::VISIBILITY_PRIVATE);

        $this->assertArrayHasKey('Marzipan', $this->needs());
        $this->assertSame([], $this->needs($partner));
        $blocks = (new DayPlan($partner, $this->household->id, today()))->show()['blocks'];
        $this->assertStringNotContainsString('Geburtstagstorte', (string) json_encode($blocks));
    }

    public function test_supplies_and_rhythm_are_suggested_until_somebody_waves_them_off(): void
    {
        Pantry::ensure($this->user, $this->household->id);
        Pantry::add($this->user, $this->household->id, ['name' => 'Spülmittel', 'quantity' => 1.0, 'unit' => '', 'minimum' => 3.0, 'best_before' => null, 'kind' => 'supplies', 'place' => '']);
        $stat = ['household_id' => $this->household->id, 'count' => 5, 'created_at' => now()->subDays(35), 'updated_at' => now()];
        DB::table('shopping_item_stats')->insert([
            $stat + ['label' => 'Milch', 'label_key' => 'milch', 'last_bought_at' => now()->subDays(7)],
            $stat + ['label' => 'Kaffee', 'label_key' => 'kaffee', 'last_bought_at' => now()->subDays(3)],
        ]);

        $this->assertSame(['Spülmittel', 'Milch'], array_keys($this->needs()));
        $this->assertSame(['2', 'Sonst alle 7 Tage'], [$this->needs()['Spülmittel']['quantity'], $this->needs()['Milch']['reason']]);

        ShoppingNeeds::dismiss($this->user, $this->household->id, 'Milch');
        $this->assertSame(['Spülmittel'], array_keys($this->needs()));
        $this->travel(8)->days();
        $this->assertArrayHasKey('Milch', $this->needs());
    }

    public function test_errands_join_the_shopping_and_can_be_taken_back(): void
    {
        $parcel = $this->task('Paket abgeben', '2027-01-07');
        $this->task('Auto verkaufen');
        $this->task('Geschenk kaufen', '2027-03-01');
        $this->assertNull($this->errands(), 'Nobody goes shopping today.');

        ShoppingLists::add($this->list, 'Milch', null, $this->user->id);
        ShoppingTrip::plan($this->user, $this->list, '2027-01-05');
        $this->assertSame('Paket abgeben', $this->errands()['hint'] ?? null);

        $page = Volt::test('tasks.day-plan', ['date' => '2027-01-05'])->assertSee('Gleich miterledigen?')->call('takeErrands');
        $this->assertSame('2027-01-05', $parcel->fresh()->dueDate());
        $page->call('takeBack');
        $this->assertSame('2027-01-07', $parcel->fresh()->dueDate());

        $undos = Decisions::decide($this->user, $this->household->id, 'errands', 'along')['undos'] ?? [];
        $this->assertSame('2027-01-05', $parcel->fresh()->dueDate());
        Volt::test('tasks.replan')->dispatch('task-moves-undo', undos: $undos);
        $this->assertSame('2027-01-07', $parcel->fresh()->dueDate());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function errands(): ?array
    {
        return collect(Decisions::for($this->user, $this->household->id)['entries'])->firstWhere('key', 'errands');
    }

    public function test_an_errand_is_known_by_its_words(): void
    {
        foreach (['Paket zurückschicken', 'Medikamente aus der Apotheke', 'Geschenk besorgen', 'Brot kaufen'] as $title) {
            $this->assertTrue(Errands::is($title), $title);
        }

        foreach (['Auto verkaufen', 'Steuer machen', 'Postfach aufräumen', 'Keller streichen'] as $title) {
            $this->assertFalse(Errands::is($title), $title);
        }
    }

    public function test_how_long_a_task_took_counts_for_the_next_one_of_that_name(): void
    {
        $done = $this->task('Bad putzen', '2027-01-05');
        $next = $this->task('Bad putzen', '2027-01-12', 30);
        $done->update(['done' => true]);
        Volt::test('tasks.day-plan', ['date' => '2027-01-05'])->call('setDuration', $done->id, '60');
        $this->assertSame(60, $next->fresh()->estimate_minutes);

        $later = $this->task('bad putzen ', '2027-01-19');
        $tasks = new OpenTasks($this->user, $this->household->id, TaskContext::PERSONAL);
        $this->assertSame(60, DayLoad::of($tasks->all->firstWhere('id', $later->id)));
        $this->assertNull($later->fresh()->estimate_minutes, 'Only used for the plan, never written.');
    }

    public function test_the_app_gets_the_same(): void
    {
        $this->meal('Suppe', [['name' => 'Linsen', 'amount' => '200', 'unit' => 'g']]);
        $parcel = $this->task('Paket abgeben');
        $done = $this->task('Fenster putzen');
        $done->update(['done' => true]);
        ShoppingLists::add($this->list, 'Milch', null, $this->user->id);
        ShoppingTrip::plan($this->user, $this->list, '2027-01-05');
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));

        $this->getJson('/api/v1/shopping/lists/'.$this->list->id)->assertOk()->assertJsonPath('data.needs.0.label', 'Linsen');
        $this->postJson('/api/v1/shopping/needs/dismiss', ['label' => 'Linsen'])->assertOk();
        $this->getJson('/api/v1/shopping/lists/'.$this->list->id)->assertJsonPath('data.needs', []);
        $this->getJson('/api/v1/day')->assertJsonPath('data.errands.0.id', $parcel->id);
        $this->postJson('/api/v1/day/errands')->assertOk()->assertJsonPath('data.undo.0.id', $parcel->id)->assertJsonPath('data.day.errands', []);
        $this->postJson('/api/v1/day/duration', ['task' => $done->id, 'minutes' => 45])->assertOk();
        $this->assertSame(45, $done->fresh()->estimate_minutes);
        $this->postJson('/api/v1/day/duration', ['task' => $parcel->id, 'minutes' => 45])->assertNotFound();
    }
}
