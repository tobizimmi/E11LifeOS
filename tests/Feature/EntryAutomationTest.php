<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Automation;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Automation\EntryEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Entries of collections start automations and are made or changed by them.
 */
class EntryAutomationTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Collection $collection;

    private CollectionProperty $status;

    private CollectionProperty $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        $this->travelTo('2026-06-10 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
        $this->collection = Collection::factory()->for($this->household)->create(['name' => 'Reparaturen']);
        $this->status = CollectionProperty::create(['collection_id' => $this->collection->id, 'name' => 'Status', 'type' => 'select', 'position' => 1, 'options' => [['id' => 'o', 'name' => 'Offen', 'color' => 'red'], ['id' => 'f', 'name' => 'Fertig', 'color' => 'green']]]);
        $this->day = CollectionProperty::create(['collection_id' => $this->collection->id, 'name' => 'Erledigt am', 'type' => 'date', 'position' => 2]);
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  list<array<string, mixed>>  $actions
     */
    private function automation(array $trigger, array $actions, ?User $user = null): Automation
    {
        return Automation::create(['household_id' => $this->household->id, 'user_id' => ($user ?? $this->user)->id, 'name' => 'Test', 'active' => true, 'trigger' => $trigger, 'conditions' => [], 'actions' => $actions, 'cooldown_minutes' => 1]);
    }

    private function entry(string $title, string $visibility = 'shared'): Item
    {
        return Item::create(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'collection_id' => $this->collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title, 'visibility' => $visibility]);
    }

    public function test_a_new_entry_adds_a_task_each_time(): void
    {
        $automation = $this->automation(['type' => 'entry_created', 'collection' => (string) $this->collection->id], [['type' => 'task', 'title' => 'Teile für {entry} bestellen', 'due' => '']]);
        $this->entry('Waschmaschine');
        $this->entry('Trockner');

        $this->assertSame(['Teile für Trockner bestellen', 'Teile für Waschmaschine bestellen'], Item::where('type', Item::TYPE_TODO)->orderBy('title')->pluck('title')->all());
        $this->assertSame('Neu in „Reparaturen“: Trockner', $automation->runs()->latest('id')->firstOrFail()->reason);
    }

    public function test_a_field_that_gets_a_value_sets_another_one(): void
    {
        $this->automation(['type' => 'entry_changed', 'field' => $this->collection->id.':'.$this->status->id, 'value' => 'fertig'], [['type' => 'entry_set', 'field' => $this->collection->id.':'.$this->day->id, 'value' => 'heute']]);
        $entry = $this->entry('Waschmaschine');
        $change = function (string $option) use ($entry): ?string {
            $entry->refresh()->setPropertyValue($this->status, $option);
            $entry->save();

            return $entry->fresh()->propertyValue($this->day);
        };

        $this->assertNull($change('o'));
        $entry->update(['title' => 'Waschmaschine unten']);
        $this->assertNull($entry->fresh()->propertyValue($this->day));
        $this->assertSame('2026-06-10', $change('f'));
    }

    public function test_automations_do_not_call_each_other_forever(): void
    {
        $this->automation(['type' => 'entry_created', 'collection' => (string) $this->collection->id], [['type' => 'entry', 'collection' => (string) $this->collection->id, 'title' => 'Folge von {entry}']]);
        $this->entry('Eins');

        $this->assertSame(['Eins', 'Folge von Eins'], Item::where('collection_id', $this->collection->id)->orderBy('id')->pluck('title')->all());
    }

    public function test_private_and_protected_entries_start_nothing(): void
    {
        $automation = $this->automation(['type' => 'entry_created', 'collection' => (string) $this->collection->id], [['type' => 'task', 'title' => '{entry}', 'due' => '']]);
        $this->entry('Geheim', 'private');
        $this->assertSame(0, $automation->runs()->count());

        $this->collection->update(['protected' => true]);
        $this->entry('Vertrag');
        $this->assertSame(0, $automation->runs()->count());
        $this->assertStringNotContainsString('Reparaturen', implode(EntryEvents::collectionChoices($this->user, $this->household->id)));

        $this->collection->update(['protected' => false, 'visibility' => 'private']);
        $this->entry('Tagebuch');
        $this->assertSame(0, $automation->runs()->count());
    }

    public function test_the_editor_of_the_app_offers_collections_and_fields(): void
    {
        $this->app['auth']->forgetGuards();
        $triggers = collect($this->withToken(ApiToken::issue($this->user, 'iPhone'))->getJson(route('api.v1.automations.catalog'))->assertOk()->json('data.triggers'))->keyBy('type');

        $this->assertContains(['value' => (string) $this->collection->id, 'label' => 'Reparaturen'], $triggers['entry_created']['fields'][0]['options']);
        $this->assertContains(['value' => $this->collection->id.':'.$this->status->id, 'label' => 'Reparaturen: Status'], $triggers['entry_changed']['fields'][0]['options']);
    }

    public function test_the_editor_saves_such_an_automation(): void
    {
        Volt::test('automations.index')->call('create')->call('setTrigger', 'entry_changed')->assertSee('Reparaturen: Status')
            ->set('form.name', 'Fertig melden')->set('form.trigger.field', $this->collection->id.':'.$this->status->id)->set('form.trigger.value', 'Fertig')
            ->call('addAction', 'entry_set')->set('form.actions.0.field', $this->collection->id.':'.$this->day->id)->set('form.actions.0.value', 'heute')
            ->call('save')->assertHasNoErrors()->assertSee('Reparaturen: Status = Fertig');
    }
}
