<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\ColumnSummary;
use App\Support\Collections\EntryCopies;
use App\Support\Collections\EntryExport;
use App\Support\Collections\EntryList;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class CollectionEntriesTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private Collection $projects;

    private CollectionProperty $status;

    private CollectionProperty $cost;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->projects = Collection::factory()->for($this->household)->create(['name' => 'Projekte']);
        $this->status = $this->projects->properties()->create(['name' => 'Stand', 'type' => CollectionProperty::TYPE_SELECT, 'position' => 1, 'options' => [['id' => 'open', 'name' => 'Offen', 'color' => 'blue'], ['id' => 'done', 'name' => 'Fertig', 'color' => 'green']]]);
        $this->cost = $this->projects->properties()->create(['name' => 'Kosten', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 2]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(string $title, ?string $status = null, int|float|null $cost = null, array $attributes = []): Item
    {
        $item = Item::factory()->for($this->projects)->for($this->household)->create(['type' => Item::TYPE_ENTRY, 'title' => $title, 'created_by' => $this->user->id, ...$attributes]);
        $item->setPropertyValue($this->status, $status);
        $item->setPropertyValue($this->cost, $cost);
        $item->save();

        return $item;
    }

    private function page(): Testable
    {
        return Volt::actingAs($this->user)->test('collections.show', ['collection' => $this->projects->id])->set('viewMode', 'table');
    }

    public function test_entries_stand_below_the_one_they_belong_to(): void
    {
        $kitchen = $this->entry('Küche');
        $garden = $this->entry('Garten');
        $this->page()->call('openEntry', $kitchen->id)->call('addChild', $kitchen->id, 'Fliesen')->assertHasNoErrors();
        $tiles = Item::where('title', 'Fliesen')->sole();
        $this->assertSame($kitchen->id, $tiles->parent_id);

        $tree = EntryList::tree(Item::where('collection_id', $this->projects->id)->orderBy('id')->get());
        $this->assertSame([['Küche', 0], ['Fliesen', 1], ['Garten', 0]], array_map(fn (array $row) => [$row['entry']->title, $row['depth']], $tree));

        // Not below itself or its own children, and not below entries of other collections.
        $this->page()->call('setEntryParent', $kitchen->id, (string) $tiles->id)->assertStatus(422);
        $this->page()->call('setEntryParent', $kitchen->id, (string) $kitchen->id)->assertStatus(422);
        $foreign = Item::factory()->for($this->household)->for(Collection::factory()->for($this->household))->create(['type' => Item::TYPE_ENTRY]);
        try {
            $this->page()->call('setEntryParent', $kitchen->id, (string) $foreign->id);
            $this->fail('An entry of another collection was accepted.');
        } catch (ModelNotFoundException) {
        }

        $this->page()->call('setEntryParent', $tiles->id, (string) $garden->id)->call('deleteEntry', $garden->id);
        $this->assertNull($tiles->fresh()->parent_id, 'what was below moves up instead of disappearing');
    }

    public function test_a_copy_brings_fields_notes_and_the_entries_below(): void
    {
        $kitchen = $this->entry('Küche', 'open', 1200, ['content' => ['body' => '- [x] messen']]);
        $kitchen->syncTagNames(['haus']);
        $this->entry('Fliesen', null, 80, ['parent_id' => $kitchen->id]);
        $this->entry('Geheim', null, 1, ['parent_id' => $kitchen->id, 'visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => User::factory()->create()->id]);

        $this->page()->call('duplicateEntry', $kitchen->id);
        $copy = Item::where('title', 'Küche (Kopie)')->sole();

        $this->assertSame(['open', 1200, '- [x] messen', ['haus']], [$copy->propertyValue($this->status), $copy->propertyValue($this->cost), $copy->body(), $copy->tags->pluck('name')->all()]);
        $this->assertSame(['Fliesen'], Item::where('parent_id', $copy->id)->pluck('title')->all(), 'private entries of others stay out of the copy');
    }

    public function test_new_entries_start_from_a_template(): void
    {
        $kitchen = $this->entry('Umbau', 'open', 500, ['content' => ['body' => "Plan\n- [x] messen"]]);
        $page = $this->page()->call('saveEntryTemplate', $kitchen->id, 'Umbau-Projekt')->assertSee('Umbau-Projekt');
        $template = EntryCopies::templates($this->projects->fresh())[0];

        $page->call('newFromTemplate', $template['id'])
            ->assertSet('form.title', 'Umbau')->assertSet('form.values.'.$this->status->id, 'open')->assertSet('form.body', "Plan\n- [ ] messen")
            ->set('form.title', 'Bad')->call('saveEntryForm')->assertHasNoErrors();
        $this->assertSame(500, Item::where('title', 'Bad')->sole()->propertyValue($this->cost));

        $page->call('deleteEntryTemplate', $template['id']);
        $this->assertSame([], EntryCopies::templates($this->projects->fresh()));
    }

    public function test_several_entries_are_changed_copied_and_deleted_together(): void
    {
        $a = $this->entry('A', 'open');
        $b = $this->entry('B', 'open', null, ['parent_id' => $a->id]);
        $c = $this->entry('C', 'open');
        $page = $this->page()->call('toggleSelecting')->set('selected', [$a->id, $b->id])->set('bulkProperty', (string) $this->status->id)->set('bulkValue', 'done')->call('applyBulk')->assertHasNoErrors();
        $this->assertSame(['done', 'done', 'open'], array_map(fn (Item $item) => $item->fresh()->propertyValue($this->status), [$a, $b, $c]));

        $page->set('bulkProperty', (string) $this->cost->id)->set('bulkValue', 'viel')->call('applyBulk')->assertHasErrors('bulkValue');

        $token = null;
        $page->call('deleteSelected')->assertDispatched('toast', function (string $event, array $params) use (&$token): bool {
            $token = $params['action']['params']['token'] ?? null;

            return $token !== null;
        });
        $this->assertSame(['C'], Item::where('collection_id', $this->projects->id)->pluck('title')->all());

        Volt::actingAs($this->user)->test('layout.undo')->call('restore', $token);
        $this->assertSame($a->id, $b->fresh()->parent_id, 'both are back, still one below the other');
    }

    public function test_entries_of_others_are_never_changed_along(): void
    {
        $secret = $this->entry('Geheim', 'open', null, ['visibility' => Item::VISIBILITY_PRIVATE, 'created_by' => User::factory()->create()->id]);
        $mine = $this->entry('Meins', 'open');

        $this->page()->set('selected', [$secret->id, $mine->id])->set('bulkProperty', (string) $this->status->id)->set('bulkValue', 'done')->call('applyBulk')->call('deleteSelected');

        $this->assertSame('open', $secret->fresh()->propertyValue($this->status));
        $this->assertNull($mine->fresh());
    }

    public function test_sorting_goes_on_to_the_next_column_and_is_kept_in_views(): void
    {
        $this->entry('Zebra', 'open', 5);
        $this->entry('Äpfel', 'open', 9);
        $this->entry('Kapitel 10', 'done', 1);
        $this->entry('Kapitel 2', 'done');

        $page = $this->page()->call('addSortStep')->call('setSortStep', 0, (string) $this->status->id, 'desc')->call('addSortStep')->assertSet('moreSorts', [['column' => 'title', 'direction' => 'asc']]);
        $this->assertSame(['Kapitel 2', 'Kapitel 10', 'Äpfel', 'Zebra'], $page->viewData('entries')->pluck('title')->all());

        $page->call('saveView', 'Sortiert')->call('clearView')->assertSet('moreSorts', []);
        $page->call('applyView', $this->projects->views()->sole()->id)->assertSet('moreSorts', [['column' => 'title', 'direction' => 'asc']]);
        $page->call('removeSortStep', 0)->assertSet('sort', 'title')->assertSet('moreSorts', []);
    }

    public function test_the_search_looks_into_all_fields(): void
    {
        $this->entry('Küche', 'done', 1200);
        $this->entry('Garten', 'open', 40, ['content' => ['body' => 'Hecke schneiden']]);

        $this->assertSame(['Küche'], $this->page()->set('search', 'fertig 1.200')->viewData('entries')->pluck('title')->all());
        $this->assertSame(['Garten'], $this->page()->set('search', 'hecke')->viewData('entries')->pluck('title')->all());
    }

    public function test_the_table_is_grouped_by_dates_and_persons_too(): void
    {
        $due = $this->projects->properties()->create(['name' => 'Bis', 'type' => CollectionProperty::TYPE_DATE, 'position' => 3]);

        foreach (['2027-02-10', '2027-01-05', '2027-01-20', null] as $i => $date) {
            $entry = $this->entry('E'.$i);
            $entry->setPropertyValue($due, $date);
            $entry->save();
        }

        $groups = EntryList::groups(Item::where('collection_id', $this->projects->id)->orderBy('id')->get(), $due);
        $this->assertSame([['Januar 2027', 2], ['Februar 2027', 1], ['Ohne Bis', 1]], array_map(fn (array $group) => [$group['label'], $group['entries']->count()], $groups));
        $this->page()->set('groupBy', (string) $due->id)->assertSee('Januar 2027');
    }

    public function test_the_export_opens_in_excel_and_runs_no_formulas(): void
    {
        $this->entry('=1+1', 'open', -12.5);
        $csv = EntryExport::csv($this->projects, Item::where('collection_id', $this->projects->id)->with('tags')->get(), $this->projects->properties);

        $this->assertStringStartsWith("\u{FEFF}", $csv);
        $this->assertStringContainsString('Titel;Stand;"Kosten (€)";', $csv);
        $this->assertStringContainsString("'=1+1;Offen;-12,5;", $csv);
        $this->page()->call('downloadCsv')->assertFileDownloaded('projekte.csv');
    }

    public function test_the_app_does_the_same(): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $kitchen = $this->entry('Küche', 'open');
        $base = '/api/v1/collections/'.$this->projects->id;

        $child = $this->postJson($base.'/items', ['title' => 'Fliesen', 'parent_id' => $kitchen->id, 'tags' => ['bad'], 'content' => ['body' => 'Plan']])->assertCreated()->assertJsonPath('data.parent_id', $kitchen->id)->json('data.id');
        $this->assertSame(['bad'], Item::find($child)->tags->pluck('name')->all());
        $this->putJson('/api/v1/items/'.$kitchen->id, ['parent_id' => $child])->assertStatus(422);
        $this->putJson('/api/v1/items/'.$child, ['title' => 'Boden'])->assertOk()->assertJsonPath('data.parent_id', $kitchen->id);
        $this->putJson('/api/v1/items/'.$child, ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
        $this->postJson('/api/v1/items/'.$kitchen->id.'/duplicate')->assertCreated()->assertJsonPath('data.title', 'Küche (Kopie)');

        $template = $this->postJson($base.'/entry-templates', ['item' => $kitchen->id, 'name' => 'Raum'])->assertCreated()->assertJsonPath('data.entry_templates.0.values.'.$this->status->id, 'open')->json('data.entry_templates.0.id');
        $this->deleteJson($base.'/entry-templates/'.$template)->assertOk()->assertJsonPath('data.entry_templates', []);
    }

    public function test_filters_in_groups_are_read_as_one(): void
    {
        $this->entry('A', 'open', 10);
        $this->entry('B', 'open', 900);
        $this->entry('C', 'open', 300);
        $this->entry('D', 'done', 900);

        // Open AND (under 50 OR over 500)
        $filters = [
            ['property' => (string) $this->status->id, 'operator' => 'is', 'value' => 'open'],
            ['property' => (string) $this->cost->id, 'operator' => 'lt', 'value' => '50', 'group' => 'g1'],
            ['property' => (string) $this->cost->id, 'operator' => 'gt', 'value' => '500', 'group' => 'g1'],
        ];
        $page = $this->page()->set('filters', $filters)->set('filterGroups', ['g1' => 'any']);
        $this->assertSame(['A', 'B'], $page->viewData('entries')->pluck('title')->all());

        // Done OR (over 50 AND under 500)
        $filters[0]['value'] = 'done';
        $filters[1]['operator'] = 'gt';
        $filters[2]['operator'] = 'lt';
        $page->set('filters', $filters)->set('filterGroups', ['g1' => 'all'])->set('filterMatch', 'any');
        $this->assertSame(['C', 'D'], $page->viewData('entries')->pluck('title')->all());

        // Views keep the groups, and the last filter of a group takes it along.
        $page->call('saveView', 'Gruppen')->call('clearView')->assertSet('filterGroups', []);
        $page->call('applyView', $this->projects->views()->sole()->id)->assertSet('filterGroups', ['g1' => 'all'])->assertSee('eines davon');
        $page->call('removeFilter', 2)->call('removeFilter', 1)->assertSet('filterGroups', []);
        $page->call('addFilterGroup')->assertCount('filters', 3);
    }

    public function test_every_column_can_be_summed_up(): void
    {
        $due = $this->projects->properties()->create(['name' => 'Bis', 'type' => CollectionProperty::TYPE_DATE, 'position' => 3, 'options' => ['date_format' => 'short', 'range' => true]]);
        $double = $this->projects->properties()->create(['name' => 'Doppelt', 'type' => CollectionProperty::TYPE_FORMULA, 'position' => 4, 'options' => ['formula' => '{Kosten} * 2']]);

        foreach ([[10, '2027-01-05'], [20, '2027-03-01/2027-03-20'], [90, null]] as $i => [$cost, $date]) {
            $entry = $this->entry('E'.$i, $i === 0 ? 'open' : null, $cost);
            $entry->setPropertyValue($due, $date);
            $entry->save();
        }

        $entries = Item::where('collection_id', $this->projects->id)->get()->toBase();
        $columns = CollectionProperty::where('collection_id', $this->projects->id)->get()->toBase();
        $text = function (CollectionProperty $property, string $key) use ($entries, $columns): ?string {
            $this->assertTrue(ColumnSummary::choose($property, $key));

            return ColumnSummary::text($property->fresh(), $entries, $columns);
        };

        $this->assertSame('Σ 120,00 €', $text($this->cost, 'sum'));
        $this->assertSame('Median 20,00 €', $text($this->cost, 'median'));
        $this->assertSame('Σ 240', $text($double, 'sum'));
        $this->assertSame('ab 05.01.2027', $text($due, 'earliest'));
        $this->assertSame('bis 20.03.2027', $text($due, 'latest'), 'a period counts with its end');
        $this->assertSame('1 leer', $text($due, 'empty'));
        $this->assertSame('33 % ausgefüllt', $text($this->status, 'percent'));
        $this->assertNull($text($this->status, 'none'));
        $this->assertFalse(ColumnSummary::choose($this->status, 'sum'));

        $this->page()->call('setPropertySummary', $this->status->id, 'count')->assertSee('1 ausgefüllt')
            ->call('setColumnWidth', $this->status->id, '110')->assertSee('1 ausgefüllt')
            ->set('groupBy', (string) $this->status->id)->assertSee('Kosten Median 10,00 €');
    }

    public function test_the_app_keeps_groups_sorting_steps_and_summaries(): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));
        $base = '/api/v1/collections/'.$this->projects->id;

        $this->postJson($base.'/views', ['name' => 'App', 'settings' => ['sort' => 'title', 'moreSorts' => [['column' => (string) $this->cost->id, 'direction' => 'desc']], 'filters' => [['property' => 'title', 'operator' => 'contains', 'value' => 'x', 'group' => 'g1']], 'filterGroups' => ['g1' => 'all', 'BAD!' => 'any']]])->assertSuccessful();
        $settings = $this->projects->views()->sole()->settings;
        $this->assertSame([(string) $this->cost->id, 'g1', ['g1' => 'all']], [$settings['moreSorts'][0]['column'], $settings['filters'][0]['group'], $settings['filterGroups']]);

        $this->putJson($base.'/properties/'.$this->status->id, ['summary' => 'unique'])->assertOk()->assertJsonPath('data.properties.0.summary', 'unique');
        $this->putJson($base.'/properties/'.$this->status->id, ['summary' => 'sum'])->assertStatus(422);
    }
}
