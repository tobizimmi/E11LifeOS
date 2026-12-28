<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\FormulaEvaluator;
use App\Support\EntryFilters;
use App\Support\PropertyDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Formulas with texts, dates and conditions, and columns with a button.
 */
class FormulaAndButtonTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Collection $collection;

    /** @var array<string, CollectionProperty> */
    private array $columns = [];

    private Item $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-10 10:00:00');
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
        $this->collection = Collection::factory()->for($this->household)->create(['name' => 'Geräte']);

        foreach ([['Preis', 'number', null], ['Menge', 'number', null], ['Gekauft', 'date', null], ['Fällig', 'date', null], ['Bezahlt', 'checkbox', null], ['Wer', 'person', null], ['Ort', 'text', null], ['Status', 'select', [['id' => 'o', 'name' => 'Offen', 'color' => 'red'], ['id' => 'f', 'name' => 'Fertig', 'color' => 'green']]], ['Formel', 'formula', null], ['Knopf', 'button', null]] as $at => [$name, $type, $options]) {
            $this->columns[$name] = CollectionProperty::create(['collection_id' => $this->collection->id, 'name' => $name, 'type' => $type, 'options' => $options, 'position' => $at + 1]);
        }

        $this->entry = new Item(['household_id' => $this->household->id, 'created_by' => $this->user->id, 'collection_id' => $this->collection->id, 'type' => Item::TYPE_ENTRY, 'title' => 'Bohrer', 'visibility' => 'shared']);

        foreach (['Preis' => 12.5, 'Menge' => 4, 'Gekauft' => '2026-01-31', 'Bezahlt' => true, 'Ort' => 'Keller', 'Status' => 'o'] as $name => $value) {
            $this->entry->setPropertyValue($this->columns[$name], $value);
        }

        $this->entry->save();
        $this->entry = $this->entry->fresh('collection.properties');
    }

    #[DataProvider('formulas')]
    public function test_a_formula_works_out(string $formula, ?string $expected): void
    {
        $this->columns['Formel']->update(['options' => ['formula' => $formula]]);
        $this->entry->load('collection.properties');

        $this->assertSame($expected, PropertyDisplay::format($this->columns['Formel']->fresh(), $this->entry)['text'] ?? null);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function formulas(): iterable
    {
        yield 'numbers' => ['{Preis} * {Menge}', '50'];
        yield 'condition' => ['WENN({Menge} >= 4; "viel"; "wenig")', 'viel'];
        yield 'English names' => ['if({Menge} < 4, "many", "few")', 'few'];
        yield 'only the branch that counts' => ['WENN({Fehlt} = 0; 0; 10 / {Fehlt})', '0'];
        yield 'several conditions' => ['WENN(UND({Bezahlt}; {Status} = "offen"); "bezahlt, offen"; "-")', 'bezahlt, offen'];
        yield 'truth' => ['ODER(LEER({Fällig}); 1 = 2)', 'Ja'];
        yield 'texts' => ['{Titel} & ", " & {Ort}', 'Bohrer, Keller'];
        yield 'texts with plus' => ['{Ort} + " " + {Menge}', 'Keller 4'];
        yield 'days since' => ['HEUTE() - {Gekauft}', '130'];
        yield 'date plus days' => ['{Gekauft} + 14', '14.02.2026'];
        yield 'end of the month' => ['PLUSMONATE({Gekauft}; 1)', '28.02.2026'];
        yield 'dates compared' => ['WENN({Gekauft} < DATUM("01.02.2026"); "alt"; "neu")', 'alt'];
        yield 'an empty date stays empty' => ['{Fällig} + 7', null];
        yield 'an empty date in a condition' => ['WENN({Fällig} < HEUTE(); "überfällig"; "gut")', 'gut'];
        yield 'year' => ['JAHR({Gekauft})', '2.026'];
        yield 'rounding' => ['RUNDEN({Preis} / 3; 2)', '4,17'];
        yield 'searching' => ['ENTHÄLT({Ort}; "kell")', 'Ja'];
        yield 'wrong' => ['WENN({Menge}', null];
        yield 'impossible' => ['{Ort} * 2', null];
        yield 'itself' => ['{Formel} + 1', '1'];
    }

    public function test_what_is_wrong_is_said_in_words(): void
    {
        $columns = $this->collection->fresh('properties')->properties;
        $problem = fn (string $formula): ?string => FormulaEvaluator::problem($formula, $columns, 'Titel');

        $this->assertNull($problem('WENN({Menge} > 1; {titel}; "")'));
        $this->assertSame('Es gibt keine Spalte „Gewicht“, mit der sich rechnen lässt.', $problem('{Gewicht} * 2'));
        $this->assertSame('Es fehlt eine „)“.', $problem('(1 + 2'));
        $this->assertStringContainsString('SUMMEWENN', (string) $problem('SUMMEWENN(1)'));
        $this->assertStringContainsString('andere Zahl', (string) $problem('WENN(1)'));

        Volt::test('collections.show', ['collection' => $this->collection->id])
            ->call('setPropertyFormula', $this->columns['Formel']->id, '{Preis} * ')->call('openColumn', (string) $this->columns['Formel']->id)->assertSee('Am Ende fehlt noch etwas.')
            ->call('setPropertyFormula', $this->columns['Formel']->id, '{Preis} * 2')->assertSee('Bohrer:')->assertDontSee('Am Ende fehlt');
    }

    public function test_results_can_be_filtered(): void
    {
        $this->columns['Formel']->update(['options' => ['formula' => 'WENN({Menge} > 3; "viel"; "wenig")']]);
        $properties = $this->collection->fresh('properties')->properties;
        $find = fn (string $word): int => EntryFilters::apply(collect([$this->entry]), EntryFilters::sanitize([['property' => (string) $this->columns['Formel']->id, 'operator' => 'contains', 'value' => $word]], $properties), $properties, $this->user->id)->count();

        $this->assertSame([1, 0], [$find('viel'), $find('wenig')]);
    }

    public function test_a_button_changes_the_entry_and_adds_a_task(): void
    {
        $button = $this->columns['Knopf'];
        $show = Volt::test('collections.show', ['collection' => $this->collection->id])->set('viewMode', 'table')
            ->call('setButton', $button->id, 'label', 'Erledigt')
            ->call('setButton', $button->id, 'steps', [['property' => $this->columns['Status']->id, 'value' => 'f'], ['property' => $this->columns['Fällig']->id, 'value' => 'today+7'], ['property' => $this->columns['Wer']->id, 'value' => 'me'], ['property' => $this->columns['Menge']->id, 'value' => '-1'], ['property' => $this->columns['Bezahlt']->id, 'value' => 'toggle']])
            ->call('setButton', $button->id, 'task', '{Titel} prüfen morgen')
            ->assertSee('Erledigt')
            ->call('pressButton', $this->entry->id, $button->id);

        $entry = $this->entry->fresh();
        $this->assertSame(['f', '2026-06-17', $this->user->id, 3, null], array_map(fn (string $name): mixed => $entry->propertyValue($this->columns[$name]), ['Status', 'Fällig', 'Wer', 'Menge', 'Bezahlt']));
        $this->assertSame('shared', Item::where('type', Item::TYPE_TODO)->where('title', 'Bohrer prüfen')->firstOrFail()->visibility);

        // A value that does not fit is not kept.
        $show->call('setButton', $button->id, 'steps', [['property' => $this->columns['Status']->id, 'value' => 'weg']])->assertDispatched('toast');
        $this->assertCount(5, $button->fresh()->options['steps']);
        $show->call('setButton', $button->id, 'steps', [['property' => $this->columns['Formel']->id, 'value' => '1']]);
        $this->assertCount(5, $button->fresh()->options['steps']);
    }

    public function test_the_task_of_a_private_entry_stays_private(): void
    {
        $this->entry->update(['visibility' => 'private']);
        $this->columns['Knopf']->update(['options' => ['task' => '{Titel} holen']]);
        Volt::test('collections.show', ['collection' => $this->collection->id])->call('pressButton', $this->entry->id, $this->columns['Knopf']->id);

        $this->assertSame('private', Item::where('title', 'Bohrer holen')->firstOrFail()->visibility);
    }

    public function test_the_app_sets_up_and_presses_a_button(): void
    {
        $partner = $this->addMemberTo($this->household);
        $this->app['auth']->forgetGuards();
        $path = [$this->collection->id, $this->columns['Knopf']->id];

        $this->withToken(ApiToken::issue($this->user, 'iPhone'))->putJson(route('api.v1.collections.properties.update', $path), ['button' => ['label' => 'Fertig', 'steps' => [['property' => $this->columns['Status']->id, 'value' => 'f']]]])->assertOk();
        $this->getJson(route('api.v1.collections.show', $this->collection->id))->assertJsonFragment(['label' => 'Fertig', 'task' => '', 'confirm' => false]);
        $this->postJson(route('api.v1.collections.properties.press', [...$path, $this->entry->id]))->assertOk();
        $this->assertSame('f', $this->entry->fresh()->propertyValue($this->columns['Status']));
        $this->putJson(route('api.v1.collections.properties.update', $path), ['button' => ['steps' => [['property' => $this->columns['Status']->id, 'value' => 'weg']]]])->assertStatus(422);

        // Nobody presses a button for an entry they cannot see.
        $this->entry->update(['visibility' => 'private']);
        $this->app['auth']->forgetGuards();
        $this->withToken(ApiToken::issue($partner, 'iPhone'))->postJson(route('api.v1.collections.properties.press', [...$path, $this->entry->id]))->assertNotFound();
    }
}
