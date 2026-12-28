<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Models\User;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\PropertyFormat;
use App\Support\PropertyDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class CollectionColumnsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Collection $books;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->books = Collection::factory()->for($this->household)->create(['name' => 'Bücher']);
    }

    /**
     * @param  array<int|string, mixed>|null  $options
     */
    private function column(string $name, string $type, ?array $options = null): CollectionProperty
    {
        return $this->books->properties()->create(['name' => $name, 'type' => $type, 'options' => $options, 'position' => $this->books->properties()->count() + 1]);
    }

    private function entry(CollectionProperty $column, mixed $value, string $title = 'Eintrag'): Item
    {
        $item = Item::factory()->for($this->books)->for($this->household)->create(['type' => Item::TYPE_ENTRY, 'title' => $title]);
        $item->setPropertyValue($column, $value);
        $item->save();

        return $item;
    }

    private function page(): Testable
    {
        return Volt::actingAs($this->user)->test('collections.show', ['collection' => $this->books->id])->set('viewMode', 'table');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: float, 2: string}>
     */
    public static function numberFormats(): array
    {
        return [
            'nothing chosen' => [[], 1234.5, '1.234,50'],
            'whole number' => [[], 1234, '1.234'],
            'year-like' => [['format' => 'plain'], 2026, '2026'],
            'euro' => [['format' => 'eur'], 1234.5, '1.234,50 €'],
            'francs, no decimals' => [['format' => 'chf', 'decimals' => 0], 1234.4, '1.234 CHF'],
            'percent' => [['format' => 'percent'], 19, '19 %'],
            'own unit' => [['format' => 'unit', 'unit' => 'kg', 'decimals' => 1], 12, '12,0 kg'],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('numberFormats')]
    public function test_numbers_are_shown_the_way_the_column_says(array $options, float $value, string $expected): void
    {
        $this->assertSame($expected, PropertyFormat::number($this->column('Wert', CollectionProperty::TYPE_NUMBER, $options), $value));
    }

    public function test_the_table_shows_the_format_and_the_sum_uses_it_too(): void
    {
        $weight = $this->column('Gewicht', CollectionProperty::TYPE_NUMBER);
        $this->entry($weight, 1200);
        $this->entry($weight, 300);

        $this->page()
            ->call('openColumn', (string) $weight->id)->assertSee('Spalte bearbeiten')
            ->call('setPropertyFormat', $weight->id, 'format', 'unit')
            ->call('setPropertyFormat', $weight->id, 'unit', 'kg')
            ->assertSee('1.200 kg')->assertSee('Σ 1.500 kg')
            ->call('setPropertyFormat', $weight->id, 'date_format', 'year')->assertStatus(422);
    }

    public function test_dates_show_as_year_month_or_with_a_time(): void
    {
        $read = $this->column('Gelesen', CollectionProperty::TYPE_DATE);
        $entry = $this->entry($read, '2026-12-28');

        $this->page()
            ->call('setPropertyFormat', $read->id, 'date_format', 'year')
            ->call('updateProperty', $entry->id, $read->id, '2024');
        $this->assertSame('2024-01-01', $entry->fresh()->propertyValue($read));
        $display = PropertyDisplay::format($read->fresh(), $entry->fresh());
        $this->assertSame(['2024', null], [$display['text'], $display['hint']]);

        $this->page()
            ->call('setPropertyFormat', $read->id, 'date_format', 'short')
            ->call('setPropertyFormat', $read->id, 'time', true)
            ->call('updateProperty', $entry->id, $read->id, '2026-12-28T14:30');
        $entry->refresh();
        $read->refresh();
        $this->assertSame('2026-12-28', $entry->propertyValue($read), 'everything that reads the date keeps finding a plain date');
        $this->assertSame('28.12.2026, 14:30', PropertyDisplay::format($read, $entry)['text']);

        // Moving it in the calendar keeps the time; clearing the time keeps the date.
        $this->page()->call('moveToDate', $entry->id, '2026-12-30');
        $this->assertSame('2026-12-30T14:30', $entry->fresh()->propertyMoment($read));
        $this->page()->call('updateProperty', $entry->id, $read->id, '2026-12-30T');
        $this->assertSame('2026-12-30', $entry->fresh()->propertyMoment($read));
        $this->page()->call('updateProperty', $entry->id, $read->id, '2026-12-30T25:99');
        $this->assertSame([], $entry->fresh()->properties);
    }

    public function test_the_form_keeps_the_time_and_does_not_shorten_untouched_dates(): void
    {
        $read = $this->column('Gelesen', CollectionProperty::TYPE_DATE, ['time' => true]);
        $year = $this->column('Erschienen', CollectionProperty::TYPE_DATE, ['date_format' => 'year']);
        $entry = $this->entry($read, '2026-12-28T14:30');
        $entry->setPropertyValue($year, '1999-05-17');
        $entry->save();

        $this->page()->call('editEntry', $entry->id)
            ->assertSet('form.values.'.$read->id, '2026-12-28T14:30')
            ->set('form.title', 'Neu')->call('saveEntryForm')->assertHasNoErrors();

        $this->assertSame('2026-12-28T14:30', $entry->fresh()->propertyMoment($read));
        $this->assertSame('1999-05-17', $entry->fresh()->propertyValue($year));
    }

    public function test_the_title_column_and_the_collection_are_renamed_in_place(): void
    {
        $this->page()->call('openColumn', 'title')->call('renameTitleColumn', 'Buch')->call('renameCollection', 'Meine Bücher')->assertSee('Buch');
        $this->assertSame(['Buch', 'Meine Bücher'], [$this->books->fresh()->titleName(), $this->books->fresh()->name]);

        $this->page()->call('renameTitleColumn', ' ');
        $this->assertSame('Titel', $this->books->fresh()->titleName());
    }

    public function test_a_new_column_opens_its_settings_and_needs_no_name(): void
    {
        $page = $this->page()->call('openColumn', 'new')->assertSee('Was kommt hier rein?')->set('newPropertyType', CollectionProperty::TYPE_DATE)->call('addProperty')->assertHasNoErrors();
        $column = $this->books->properties()->sole();

        $this->assertSame('Datum', $column->name);
        $page->assertSet('column', (string) $column->id)->assertSee('Nur Jahr')->call('deleteProperty', $column->id)->assertSet('column', '');
    }

    public function test_renaming_a_column_keeps_formulas_and_the_euro_sign(): void
    {
        $price = $this->column('Preis', CollectionProperty::TYPE_NUMBER);
        $this->column('Menge', CollectionProperty::TYPE_NUMBER);
        $formula = $this->column('Summe', CollectionProperty::TYPE_FORMULA, ['formula' => '{preis} * {Menge}']);

        $this->page()->call('renameProperty', $price->id, 'Wert');

        $this->assertSame('{Wert} * {Menge}', $formula->fresh()->formulaExpression());
        $this->assertSame('12,00 €', PropertyFormat::number($price->fresh(), 12));
    }

    public function test_changing_the_kind_takes_the_values_along(): void
    {
        $price = $this->column('Wert', CollectionProperty::TYPE_TEXT);
        $first = $this->entry($price, '1.234,50 €');
        $second = $this->entry($price, '3');

        $this->page()->call('changePropertyType', $price->id, CollectionProperty::TYPE_NUMBER)->assertSet('typeChange', null);
        $this->assertSame(['format' => 'eur'], $price->refresh()->options);
        $this->assertSame([1234.5, 3], [$first->fresh()->propertyValue($price), $second->fresh()->propertyValue($price)]);

        $genre = $this->column('Genre', CollectionProperty::TYPE_TEXT);
        $crime = $this->entry($genre, 'Krimi');
        $also = $this->entry($genre, 'krimi');
        $this->page()->call('changePropertyType', $genre->id, CollectionProperty::TYPE_SELECT);
        $this->assertCount(1, $genre->refresh()->selectOptions());
        $this->assertSame($crime->fresh()->propertyValue($genre), $also->fresh()->propertyValue($genre));

        $year = $this->column('Jahr', CollectionProperty::TYPE_NUMBER);
        $old = $this->entry($year, 1999);
        $this->page()->call('changePropertyType', $year->id, CollectionProperty::TYPE_DATE);
        $this->assertSame(['1999-01-01', 'year'], [$old->fresh()->propertyValue($year), PropertyFormat::dateFormat($year->refresh())]);
    }

    public function test_values_that_do_not_fit_are_only_removed_after_a_yes(): void
    {
        $column = $this->column('Seiten', CollectionProperty::TYPE_TEXT);
        $good = $this->entry($column, '300');
        $bad = $this->entry($column, 'viele');

        $page = $this->page()->call('openColumn', (string) $column->id)->call('changePropertyType', $column->id, CollectionProperty::TYPE_NUMBER)
            ->assertSet('typeChange.lost', 1)->assertSee('viele');
        $this->assertSame([CollectionProperty::TYPE_TEXT, 'viele'], [$column->fresh()->type, $bad->fresh()->propertyValue($column)]);

        $page->call('changePropertyType', $column->id, CollectionProperty::TYPE_NUMBER, true)->assertSet('typeChange', null);
        $this->assertSame([CollectionProperty::TYPE_NUMBER, 300, null], [$column->fresh()->type, $good->fresh()->propertyValue($column), $bad->fresh()->propertyValue($column)]);
    }

    public function test_built_in_and_calculated_columns_keep_their_kind(): void
    {
        $formula = $this->column('Summe', CollectionProperty::TYPE_FORMULA, ['formula' => '1']);
        $this->page()->call('changePropertyType', $formula->id, CollectionProperty::TYPE_TEXT)->assertStatus(422);

        $tasks = Collection::tasksFor($this->household->id);
        $due = $tasks->systemProperty('due');
        Volt::actingAs($this->user)->test('collections.show', ['collection' => $tasks->id])
            ->call('changePropertyType', $due->id, CollectionProperty::TYPE_TEXT)->assertStatus(422);
    }

    public function test_the_app_reads_and_changes_the_same_settings(): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $read = $this->column('Gelesen', CollectionProperty::TYPE_DATE);
        $entry = $this->entry($read, '2026-12-28');
        $base = '/api/v1/collections/'.$this->books->id;

        $this->putJson($base, ['title_name' => 'Buch'])->assertOk()->assertJsonPath('data.title_name', 'Buch');
        $this->putJson($base.'/properties/'.$read->id, ['time' => true, 'date_format' => 'short'])->assertOk()->assertJsonPath('data.properties.0.options.time', true);
        $this->putJson('/api/v1/items/'.$entry->id, ['properties' => [$read->id => '2026-12-28T09:15', $read->id.':time' => '10:00']])->assertOk()->assertJsonPath('data.properties.'.$read->id.':time', '09:15');
        $this->putJson('/api/v1/items/'.$entry->id, ['properties' => [$read->id => '2026-12-29', $read->id.':time' => '10:00']])->assertOk()->assertJsonPath('data.properties.'.$read->id.':time', '10:00');
        $this->putJson('/api/v1/items/'.$entry->id, ['properties' => [$read->id => '2026-12-29', $read->id.':time' => null]])->assertOk()->assertJsonMissingPath('data.properties.'.$read->id.':time');
        $this->putJson($base.'/properties/'.$read->id, ['format' => 'eur'])->assertStatus(422);

        $text = $this->column('Seiten', CollectionProperty::TYPE_TEXT);
        $this->entry($text, 'viele');
        $this->postJson($base.'/properties/'.$text->id.'/type', ['type' => 'number'])->assertOk()->assertJsonPath('data.changed', false)->assertJsonPath('data.lost', 1)->assertJsonPath('data.examples', ['viele']);
        $this->postJson($base.'/properties/'.$text->id.'/type', ['type' => 'number', 'confirm' => true])->assertOk()->assertJsonPath('data.changed', true)->assertJsonPath('data.setup.properties.1.type', 'number');
    }

    public function test_a_page_is_renamed_and_put_into_a_space_where_it_stands(): void
    {
        $space = Space::create(['household_id' => $this->household->id, 'icon' => '🏠', 'color' => 'blue', 'name' => 'Haus', 'visibility' => Item::VISIBILITY_SHARED]);
        $other = User::factory()->create();
        $foreign = Space::create(['household_id' => $this->household->id, 'icon' => '🏠', 'color' => 'blue', 'name' => 'Geheim', 'visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => $other->id]);
        $page = Item::factory()->for($this->household)->create(['type' => Item::TYPE_NOTE, 'title' => 'Alt', 'created_by' => $this->user->id]);

        Volt::actingAs($this->user)->test('pages.index', ['item' => $page->id])
            ->assertSee('Space dieser Seite')->assertDontSee('Geheim')
            ->call('renamePage', $page->id, 'Neu')->call('movePageToSpace', $page->id, (string) $space->id);
        $this->assertSame(['Neu', $space->id], [$page->fresh()->title, $page->fresh()->space_id]);

        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $this->putJson('/api/v1/pages/'.$page->id, ['space_id' => null])->assertOk()->assertJsonPath('data.space_id', null);
        $this->putJson('/api/v1/pages/'.$page->id, ['space_id' => $foreign->id])->assertNotFound();
        $this->putJson('/api/v1/pages/'.$page->id, ['space_id' => $space->id])->assertOk()->assertJsonPath('data.space_id', $space->id);
        $this->getJson('/api/v1/pages/'.$page->id.'/state')->assertOk()->assertJsonPath('data.space_id', $space->id)->assertJsonPath('data.spaces', [['id' => $space->id, 'name' => 'Haus', 'icon' => '🏠']]);
        $this->postJson('/api/v1/pages', ['title' => 'Zweite', 'space_id' => $space->id])->assertCreated()->assertJsonPath('data.space_id', $space->id);
    }

    public function test_phone_and_email_are_checked_and_lead_to_a_call_or_mail(): void
    {
        $phone = $this->column('Telefon', CollectionProperty::TYPE_PHONE);
        $mail = $this->column('Mail', CollectionProperty::TYPE_EMAIL);
        $entry = $this->entry($phone, null);

        $this->page()->call('updateProperty', $entry->id, $phone->id, '+49 (170) 123-45 67')->call('updateProperty', $entry->id, $mail->id, 'anna@example.test')
            ->assertSee('tel:+491701234567', false)->assertSee('mailto:anna@example.test', false);
        $this->page()->call('updateProperty', $entry->id, $phone->id, 'javascript:alert(1)')->call('updateProperty', $entry->id, $mail->id, 'keine Adresse');
        $this->assertSame([], $entry->fresh()->properties);
    }

    public function test_a_date_can_be_a_period(): void
    {
        $trip = $this->column('Reise', CollectionProperty::TYPE_DATE, ['date_format' => 'short']);
        $entry = $this->entry($trip, '2026-12-28');

        $this->page()->call('setPropertyFormat', $trip->id, 'range', true)->call('updateProperty', $entry->id, $trip->id, '2026-12-28/2027-01-02');
        $trip->refresh();
        $this->assertSame(['2026-12-28', '2027-01-02'], [$entry->fresh()->propertyValue($trip), $entry->fresh()->propertyEnd($trip)]);
        $this->assertSame('28.12.2026 – 02.01.2027', PropertyDisplay::format($trip, $entry->fresh())['text']);

        // The calendar shows it on each day, and moving it moves both ends.
        $page = $this->page()->set('viewMode', 'calendar')->set('month', '2026-12');
        $days = collect($page->viewData('calendar')['weeks'])->flatten(1)->filter(fn (array $day) => $day['entries'] !== [])->pluck('date')->all();
        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], $days);
        $page->call('moveToDate', $entry->id, '2027-02-01');
        $this->assertSame('2027-02-01/2027-02-06', $entry->fresh()->propertySpan($trip));

        // An end before the start is no end, and with times the same day needs no second date.
        $this->page()->call('updateProperty', $entry->id, $trip->id, '2027-02-01/2027-01-01');
        $this->assertNull($entry->fresh()->propertyEnd($trip));
        $this->page()->call('setPropertyFormat', $trip->id, 'time', true)->call('updateProperty', $entry->id, $trip->id, '2027-02-01T10:00/2027-02-01T12:30');
        $this->assertSame('01.02.2027, 10:00 – 12:30', PropertyDisplay::format($trip->refresh(), $entry->fresh())['text']);
    }

    public function test_running_numbers_are_given_once(): void
    {
        $title = $this->column('Text', CollectionProperty::TYPE_TEXT);
        $first = $this->entry($title, 'a');
        $second = $this->entry($title, 'b');
        $this->page()->call('openColumn', 'new')->set('newPropertyName', 'Nr.')->set('newPropertyType', CollectionProperty::TYPE_AUTO_NUMBER)->call('addProperty');
        $number = $this->books->properties()->where('type', CollectionProperty::TYPE_AUTO_NUMBER)->sole();
        $this->page()->call('setPropertyFormat', $number->id, 'prefix', 'RE-');
        $this->assertSame([1, 2], [$first->fresh()->propertyValue($number), $second->fresh()->propertyValue($number)]);

        $third = $this->entry($title, 'c');
        $third->delete();
        $copy = EntryCopies::duplicate($second->fresh(), $this->user);
        $this->assertSame('RE-4', PropertyDisplay::format($number->fresh(), $copy->fresh())['text'], 'the number of a deleted entry does not come back, and a copy gets its own');

        $this->page()->call('updateProperty', $copy->id, $number->id, 99);
        $this->assertNotSame(99, $copy->fresh()->propertyValue($number));
    }

    public function test_the_app_notes_when_and_by_whom_an_entry_was_made(): void
    {
        $at = $this->column('Angelegt am', CollectionProperty::TYPE_CREATED_AT, ['date_format' => 'short', 'time' => true]);
        $by = $this->column('Angelegt von', CollectionProperty::TYPE_CREATED_BY);
        $entry = Item::factory()->for($this->books)->for($this->household)->create(['type' => Item::TYPE_ENTRY, 'title' => 'E', 'created_by' => $this->user->id, 'created_at' => '2026-11-05 08:30:00']);

        $this->assertSame('05.11.2026, 08:30', PropertyDisplay::format($at, $entry->fresh())['text']);
        $this->page()->assertSee('05.11.2026, 08:30')->assertSee($this->user->name)
            ->set('filters', [['property' => (string) $by->id, 'operator' => 'me', 'value' => '']])->assertSee('05.11.2026, 08:30')
            ->call('newEntry')->set('form.title', 'Neu')->call('saveEntryForm')->assertHasNoErrors();
    }

    public function test_width_line_breaks_and_colours(): void
    {
        $pages = $this->column('Seiten', CollectionProperty::TYPE_NUMBER);
        $long = $this->entry($pages, 900, 'Dick');
        $this->entry($pages, 90, 'Dünn');

        $page = $this->page()->call('setColumnWidth', $pages->id, '5000')->call('setColumnWrap', $pages->id, true)->assertSee('max-width: 800px', false);
        $this->assertEquals(['width' => 800, 'wrap' => true], $pages->fresh()->layout); // MySQL orders the keys itself
        $page->call('setColumnWidth', $pages->id, '')->call('setColumnWrap', $pages->id, false);
        $this->assertNull($pages->fresh()->layout);

        $page->call('addColorRule')->call('setColorRule', 0, 'property', (string) $pages->id)->call('setColorRule', 0, 'operator', 'gt');
        $this->assertSame([], $page->viewData('entryColors'), 'a rule without its value colours nothing');
        $page->call('setColorRule', 0, 'value', '500')->call('setColorRule', 0, 'color', 'green');
        $this->assertSame([$long->id => 'green'], $page->viewData('entryColors'));
        $page->assertSee('e11-tint-green', false)->call('removeColorRule', 0);
        $this->assertNull($this->books->fresh()->color_rules);
    }

    public function test_the_app_gets_periods_layout_and_colours(): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $trip = $this->column('Reise', CollectionProperty::TYPE_DATE);
        $entry = $this->entry($trip, '2026-12-28');
        $base = '/api/v1/collections/'.$this->books->id;

        $this->putJson($base.'/properties/'.$trip->id, ['range' => true, 'width' => 200, 'wrap' => true])->assertOk()->assertJsonPath('data.properties.0.layout.width', 200);
        $this->putJson('/api/v1/items/'.$entry->id, ['properties' => [$trip->id => '2026-12-28', $trip->id.':end' => '2026-12-30']])->assertOk()->assertJsonPath('data.properties.'.$trip->id.':end', '2026-12-30');
        $this->putJson('/api/v1/items/'.$entry->id, ['properties' => [$trip->id => '2026-12-28', $trip->id.':end' => null]])->assertOk()->assertJsonMissingPath('data.properties.'.$trip->id.':end');
        $this->putJson($base, ['color_rules' => [['property' => (string) $trip->id, 'operator' => 'overdue', 'value' => '', 'color' => 'red'], ['property' => '999', 'operator' => 'x']]])->assertOk()->assertJsonCount(1, 'data.color_rules');
        $this->postJson($base.'/properties', ['name' => 'Nr.', 'type' => 'auto_number'])->assertCreated();
        $by = $this->column('Von', CollectionProperty::TYPE_CREATED_BY);
        $entry->forceFill(['created_by' => $this->user->id])->saveQuietly();
        $this->getJson($base.'/facts')->assertOk()->assertJsonPath('data.0.values.'.$by->id, $this->user->name);
        $this->assertSame(1, $entry->fresh()->propertyValue($this->books->properties()->where('type', 'auto_number')->sole()));
    }
}
