<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\ColumnSummary;
use App\Support\Collections\EntryCompare;
use App\Support\Collections\EntryList;
use App\Support\Collections\FormulaEvaluator;
use App\Support\Collections\TitleColumn;
use App\Support\EntryFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Rounding below a column, the kind of the first column and comparing columns, entries and collections.
 */
class CollectionCompareTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    private function collection(string $name = 'Preise'): Collection
    {
        return Collection::factory()->for($this->household)->create(['name' => $name, 'created_by' => $this->user->id]);
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function entry(Collection $collection, string $title, array $values = []): Item
    {
        return Item::factory()->for($collection)->for($this->household)->create(['type' => Item::TYPE_ENTRY, 'title' => $title, 'properties' => $values, 'created_by' => $this->user->id]);
    }

    #[DataProvider('roundings')]
    public function test_a_number_is_rounded_like_in_a_spreadsheet(float $number, string $mode, int $digits, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, ColumnSummary::round($number, $mode, $digits), 0.0000001);
    }

    /**
     * @return array<string, array{float, string, int, float}>
     */
    public static function roundings(): array
    {
        return [
            'up to whole' => [12.01, 'up', 0, 13.0], 'down to whole' => [12.99, 'down', 0, 12.0], 'nearest' => [12.5, 'near', 0, 13.0],
            'up to tens' => [121.0, 'up', -1, 130.0], 'down to hundreds' => [199.0, 'down', -2, 100.0], 'up to one decimal' => [0.31, 'up', 1, 0.4],
            'no rest from binary numbers' => [0.1 + 0.2, 'up', 1, 0.3], 'below zero goes away from it' => [-12.1, 'up', 0, -13.0], 'below zero towards it' => [-12.9, 'down', 0, -12.0],
        ];
    }

    public function test_the_result_below_a_column_can_be_rounded(): void
    {
        $collection = $this->collection();
        $price = $collection->properties()->create(['name' => 'Preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 0]);
        $note = $collection->properties()->create(['name' => 'Notiz', 'type' => CollectionProperty::TYPE_TEXT, 'position' => 1]);
        $entries = collect([$this->entry($collection, 'A', [$price->id => 10.2]), $this->entry($collection, 'B', [$price->id => 5.25])]);
        $page = Volt::test('collections.show', ['collection' => $collection->id]);

        $page->call('setPropertySummary', $price->id, 'round:up:0')->assertHasNoErrors();
        $this->assertSame('Σ 16 €', ColumnSummary::text($price->fresh(), $entries, $collection->properties));

        $page->call('setPropertySummary', $price->id, 'round:down:1');
        $page->call('setPropertySummary', $price->id, 'avg');
        $this->assertSame('Ø 7,7 €', ColumnSummary::text($price->fresh(), $entries, $collection->properties));

        $page->call('setPropertySummary', $price->id, 'round:');
        $this->assertStringContainsString('7,7', (string) ColumnSummary::text($price->fresh(), $entries, $collection->properties));
        $this->assertNull(ColumnSummary::rounding($price->fresh()));

        $page->call('setPropertySummary', $price->id, 'round:up:9')->assertStatus(422);
        Volt::test('collections.show', ['collection' => $collection->id])->call('setPropertySummary', $note->id, 'round:up:0')->assertStatus(422);
    }

    public function test_formulas_can_round_up_and_down(): void
    {
        $this->assertSame(4.0, FormulaEvaluator::evaluate('AUFRUNDEN(10 / 3)', []));
        $this->assertSame(3.33, FormulaEvaluator::evaluate('ROUNDDOWN(10 / 3; 2)', []));
        $this->assertSame(1300.0, FormulaEvaluator::evaluate('AUFRUNDEN(1234; -2)', []));
    }

    public function test_the_first_column_can_hold_numbers_and_keeps_what_does_not_fit(): void
    {
        $collection = $this->collection();
        $ten = $this->entry($collection, '10');
        $two = $this->entry($collection, '2.5');
        $text = $this->entry($collection, 'Rest');

        $page = Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'table')->call('openColumn', 'title')->call('setTitleType', 'number')->assertDispatched('toast');
        $this->assertSame(['10', '2,5', 'Rest'], [$ten->fresh()->title, $two->fresh()->title, $text->fresh()->title]);

        $entries = Item::where('collection_id', $collection->id)->get()->toBase();
        $this->assertSame(['2,5', '10', 'Rest'], EntryList::sort($entries, $collection->properties->toBase(), [['column' => 'title', 'direction' => 'asc']])->pluck('title')->all());
        $this->assertSame(['10'], EntryFilters::apply($entries, EntryFilters::sanitize([['property' => 'title', 'operator' => 'gt', 'value' => '3']], $collection->properties->toBase()), $collection->properties->toBase(), $this->user->id)->pluck('title')->all());

        $page->call('setTitleSummary', 'sum')->call('setTitleSummary', 'round:up:0')->assertSee('Σ 13');

        // Something else is not accepted, a number is written the usual way.
        $page->set('newTitle', 'viel')->call('addEntry')->assertHasErrors('newTitle');
        $page->set('newTitle', '1.234,50')->call('addEntry')->assertHasNoErrors();
        $this->assertDatabaseHas('items', ['collection_id' => $collection->id, 'title' => '1234,5']);
        $page->call('updateTitle', $ten->id, 'zehn');
        $this->assertSame('10', $ten->fresh()->title);
    }

    public function test_dates_and_addresses_in_the_first_column(): void
    {
        $this->assertSame('28.12.2026', TitleColumn::normalize('date', '2026-12-28'));
        $this->assertSame('01.02.2027', TitleColumn::normalize('date', '1.2.27'));
        $this->assertNull(TitleColumn::normalize('date', '31.02.2026'));
        $this->assertSame('https://example.org', TitleColumn::normalize('url', 'example.org'));
        $this->assertNull(TitleColumn::normalize('url', 'javascript:alert(1)'));

        $collection = $this->collection();
        $entry = $this->entry($collection, '03.01.2027');
        TitleColumn::change($collection, 'date');
        Volt::test('collections.show', ['collection' => $collection->id])->call('editEntry', $entry->id)->assertSet('form.title', '2027-01-03')
            ->set('form.title', '2027-01-04')->call('saveEntryForm')->assertHasNoErrors();
        $this->assertSame('04.01.2027', $entry->fresh()->title);
        $this->assertFalse(TitleColumn::change(Collection::tasksFor($this->household->id), 'date'));
    }

    public function test_two_columns_are_compared_and_the_difference_kept(): void
    {
        $collection = $this->collection();
        $old = $collection->properties()->create(['name' => 'Alt', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 0]);
        $new = $collection->properties()->create(['name' => 'Neu', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 1]);
        $this->entry($collection, 'Strom', [$old->id => 100, $new->id => 120]);
        $this->entry($collection, 'Gas', [$old->id => 50, $new->id => 50]);

        $result = (new EntryCompare($this->user, $this->household->id))->byColumns($collection, (string) $old->id, (string) $new->id);
        $this->assertSame([1, 1], [$result['same'], $result['different']]);
        $this->assertSame(['+20', '+20 %'], [$result['rows'][0]['difference'], $result['rows'][0]['percent']]);
        $this->assertSame('+20', $result['total']['difference']);

        Volt::test('collections.compare', ['collection' => $collection->id])->assertSet('a', (string) $old->id)->assertSee('+20 %')
            ->set('onlyDifferent', true)->assertDontSee('Gas')->call('keepAsColumn');
        $this->assertSame('{Neu} - {Alt}', $collection->properties()->where('type', 'formula')->firstOrFail()->options['formula']);
    }

    public function test_two_collections_are_compared_by_title(): void
    {
        [$first, $second] = [$this->collection('Alt'), $this->collection('Neu')];
        $a = $first->properties()->create(['name' => 'Preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 0]);
        $b = $second->properties()->create(['name' => 'preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 0]);
        $this->entry($first, 'Milch', [$a->id => 1]);
        $this->entry($first, 'Brot', [$a->id => 3]);
        $this->entry($first, 'Eier');
        $this->entry($second, 'milch ', [$b->id => 1.5]);
        $this->entry($second, 'Brot', [$b->id => 3]);
        $this->entry($second, 'Käse');

        $token = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $response = $this->getJson("/api/v1/collections/{$first->id}/compare?mode=collections&with={$second->id}", $token)->assertOk()->json('data');
        $this->assertSame(1, $response['same']);
        $this->assertSame(['Milch'], array_column($response['different'], 'title'));
        $this->assertSame(['Eier'], array_column($response['only_a'], 'title'));
        $this->assertSame(['Käse'], array_column($response['only_b'], 'title'));

        Volt::test('collections.compare', ['collection' => $first->id])->call('setMode', 'collections')->set('other', (string) $second->id)->assertSee('Käse');

        // Another household's collection stays out of reach.
        $foreign = Collection::factory()->create();
        $this->getJson("/api/v1/collections/{$first->id}/compare?mode=collections&with={$foreign->id}", $token)->assertNotFound();
    }

    public function test_entries_stand_side_by_side(): void
    {
        $collection = $this->collection();
        $place = $collection->properties()->create(['name' => 'Ort', 'type' => CollectionProperty::TYPE_TEXT, 'position' => 0]);
        $first = $this->entry($collection, 'Haus A', [$place->id => 'Ulm']);
        $second = $this->entry($collection, 'Haus B', [$place->id => 'Bonn']);

        $this->get(route('collections.compare', ['collection' => $collection->id, 'mode' => 'entries', 'ids' => $first->id.','.$second->id]))->assertOk()->assertSee('Ulm')->assertSee('Bonn');
    }
}
