<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\EntryChart;
use App\Support\NoteMarkdown;
use App\Support\PageTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Entries of a collection as a chart and as a gallery of pictures.
 */
class CollectionChartTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, Household, Collection, array<string, CollectionProperty>}
     */
    private function spending(): array
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        $collection = Collection::factory()->for($household)->create(['name' => 'Ausgaben']);
        $add = fn (string $name, string $type, int $position, ?array $options = null): CollectionProperty => CollectionProperty::create(['collection_id' => $collection->id, 'name' => $name, 'type' => $type, 'position' => $position, 'options' => $options]);
        $columns = [
            'kind' => $add('Art', 'select', 1, [['id' => 'a', 'name' => 'Garten', 'color' => 'green'], ['id' => 'b', 'name' => 'Bad', 'color' => 'blue'], ['id' => 'c', 'name' => 'Leer', 'color' => 'red']]),
            'price' => $add('Preis', 'number', 2),
            'day' => $add('Tag', 'date', 3),
        ];

        foreach ([['Rasen', 'a', 100, '2026-01-10'], ['Erde', 'a', 50, '2026-01-20'], ['Fliesen', 'b', 300, '2026-04-02'], ['Sonstiges', null, null, null]] as [$title, $kind, $price, $day]) {
            $entry = new Item(['household_id' => $household->id, 'created_by' => $user->id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'title' => $title, 'visibility' => 'shared']);
            $entry->setPropertyValue($columns['kind'], $kind);
            $entry->setPropertyValue($columns['price'], $price);
            $entry->setPropertyValue($columns['day'], $day);
            $entry->save();
        }

        return [$user, $household, $collection, $columns];
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, float>
     */
    private function bars(Collection $collection, array $settings): array
    {
        $collection = $collection->fresh('properties');
        $entries = Item::where('collection_id', $collection->id)->orderBy('id')->get()->toBase();

        return array_column(EntryChart::of($entries, $collection->properties->toBase(), $settings)['bars'], 'value', 'label');
    }

    public function test_entries_are_counted_added_up_and_followed_over_time(): void
    {
        [, , $collection, $columns] = $this->spending();
        $by = fn (string $column, array $more = []): array => $this->bars($collection, ['by' => (string) $columns[$column]->id] + $more);

        $this->assertSame(['Garten' => 2.0, 'Bad' => 1.0, 'Kein(e) Art' => 1.0], array_combine(['Garten', 'Bad', 'Kein(e) Art'], array_values($by('kind'))));
        $this->assertSame([150.0, 300.0, 0.0], array_values($by('kind', ['measure' => (string) $columns['price']->id])));
        // Without a number there is no average, not a zero.
        $this->assertSame([75.0, 300.0], array_values($by('kind', ['measure' => (string) $columns['price']->id, 'calc' => 'avg'])));
        // Months without entries stay visible.
        $this->assertSame([2.0, 0.0, 0.0, 1.0], array_values($by('day')));
        $this->assertSame([2.0, 1.0], array_values($by('day', ['step' => 'quarter'])));
        $this->assertSame(['Bad' => 300.0, 'Garten' => 150.0], $by('kind', ['type' => 'share', 'measure' => (string) $columns['price']->id, 'calc' => 'avg']));
    }

    public function test_settings_that_do_not_fit_fall_back(): void
    {
        [, , $collection, $columns] = $this->spending();
        $properties = $collection->fresh('properties')->properties->toBase();

        $this->assertSame(['type' => 'bar', 'by' => (string) $columns['kind']->id, 'measure' => '', 'calc' => 'sum', 'step' => 'month'], EntryChart::sanitize(['type' => 'line', 'by' => '999', 'measure' => (string) $columns['kind']->id, 'calc' => 'x', 'step' => ['y']], $properties));
    }

    public function test_the_collection_remembers_its_chart_and_a_saved_view_its_own(): void
    {
        [, , $collection, $columns] = $this->spending();

        $show = Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'chart')->assertSee('Garten')->assertSee('Anzahl Einträge')
            ->call('setChart', 'measure', (string) $columns['price']->id)->assertSee('150,00 €')
            ->call('openChart', 'a')->assertSee('Rasen')->assertDontSee('Fliesen');
        $this->assertSame((string) $columns['price']->id, $collection->fresh()->chart['measure']);

        $show->call('saveView', 'Monate')->call('setChart', 'by', (string) $columns['day']->id)->call('setChart', 'type', 'line')->assertSee('Jan 2026')->call('updateView');
        $this->assertSame((string) $columns['kind']->id, $collection->fresh()->chart['by']);
        $this->assertSame('line', $collection->views()->firstOrFail()->settings['chart']['type']);
        $show->call('setChart', 'colour', 'red')->assertStatus(422);
    }

    public function test_the_gallery_shows_pictures_of_the_entries_only(): void
    {
        [$user, $household, $collection] = $this->spending();
        $image = CollectionProperty::create(['collection_id' => $collection->id, 'name' => 'Bild', 'type' => 'image', 'position' => 9]);
        $entry = Item::where('title', 'Rasen')->firstOrFail();
        $picture = fn (Item $item, string $name): Attachment => Attachment::create(['household_id' => $household->id, 'item_id' => $item->id, 'created_by' => $user->id, 'path' => 'x/'.$name, 'original_name' => $name, 'mime_type' => 'image/png', 'size' => 10]);
        $picture($entry, 'erstes.png');
        $chosen = $picture($entry, 'zweites.png');
        $foreign = $picture(Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'visibility' => 'private']), 'fremd.png');
        $entry->setPropertyValue($image, [$foreign->id, $chosen->id]);
        $entry->save();

        Volt::test('collections.show', ['collection' => $collection->id])->set('viewMode', 'gallery')
            ->assertSee($chosen->url(), false)->assertDontSee('erstes')->assertDontSee('fremd')->assertSee('Fliesen');
    }

    public function test_the_app_reads_and_changes_the_chart(): void
    {
        [$user, , $collection, $columns] = $this->spending();
        $this->app['auth']->forgetGuards();

        $this->withToken(ApiToken::issue($user, 'iPhone'))->getJson(route('api.v1.collections.show', $collection->id))->assertOk()->assertJsonPath('data.chart.by', (string) $columns['kind']->id);
        $this->putJson(route('api.v1.collections.update', $collection->id), ['chart' => ['by' => (string) $columns['day']->id, 'type' => 'line']])->assertOk()->assertJsonPath('data.chart.type', 'line');
        $this->postJson(route('api.v1.collections.views.store', $collection->id), ['name' => 'Anteile', 'settings' => ['viewMode' => 'chart', 'chart' => ['type' => 'share', 'by' => 'weg']]])->assertSuccessful();
        $this->assertSame((string) $columns['kind']->id, $collection->views()->firstOrFail()->settings['chart']['by']);
    }

    public function test_the_start_page_has_working_lists_side_by_side(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $page = Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'title' => 'Start', 'visibility' => 'shared', 'content' => ['body' => PageTemplates::fill(PageTemplates::builtIn()['overview']['body'])]]);
        $parts = NoteMarkdown::parts($page, $user);

        $this->assertSame(['today', 'upcoming'], array_column(array_filter($parts, fn (string|array $part): bool => is_array($part) && $part['type'] === 'tasks'), 'scope'));
        $this->assertStringContainsString('page-columns', (string) $parts[0]);
    }
}
