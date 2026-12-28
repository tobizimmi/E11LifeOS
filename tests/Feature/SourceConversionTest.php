<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\AiException;
use App\Support\SourceAi;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * A photo, PDF or text becomes a table or a page after the member has checked it.
 */
class SourceConversionTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private const RECEIPT = [
        'kind' => 'table', 'title' => 'Einkauf Rewe', 'icon' => '🛒', 'body' => 'Rewe, 28.12.2026, Summe 4,48',
        'columns' => [['name' => 'Artikel', 'type' => 'text'], ['name' => 'Menge', 'type' => 'number'], ['name' => 'Preis', 'type' => 'number'], ['name' => 'Haltbar bis', 'type' => 'date']],
        'rows' => [['Milch', '2', '1,29', '05.01.2027'], ['Brot', '1', '1,90', ''], ['', '', '', '']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'test']);
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function answerWith(array $answer): void
    {
        $this->mock(SourceAi::class, fn (MockInterface $ai) => $ai->shouldReceive('read')->once()->andReturn(SourceAi::clean($answer)));
    }

    public function test_a_receipt_becomes_a_table_after_it_was_checked(): void
    {
        $this->answerWith(self::RECEIPT);
        $page = Volt::test('brain.convert')->set('files', [UploadedFile::fake()->image('bon.jpg', 900, 1600)])->call('read')->assertHasNoErrors()->assertSee('Haltbar bis')->assertSee('Summe 4,48');
        $this->assertSame(0, Collection::whereNull('system_key')->count());

        $page->set('proposal.rows.1.2', '2,10')->call('save');
        $table = Collection::where('name', 'Einkauf Rewe')->firstOrFail();
        $this->assertSame('Artikel', $table->title_name);
        $this->assertSame(['number', 'number', 'date'], $table->properties->pluck('type')->all());
        $milk = Item::where('collection_id', $table->id)->where('title', 'Milch')->firstOrFail();
        $this->assertEquals([2, 1.29, '2027-01-05'], array_values($milk->properties));
        $this->assertEquals(2.1, Item::where('collection_id', $table->id)->where('title', 'Brot')->firstOrFail()->propertyValue($table->properties[1]));
        $this->assertSame(2, $table->items()->count());
    }

    public function test_the_lines_can_be_added_to_a_table(): void
    {
        $this->answerWith(self::RECEIPT);
        $table = Collection::factory()->for($this->household)->create(['name' => 'Preise', 'created_by' => $this->user->id]);
        $price = $table->properties()->create(['name' => 'preis', 'type' => CollectionProperty::TYPE_NUMBER, 'position' => 0]);

        Volt::test('brain.convert')->set('text', 'Milch 1,29')->call('read')->call('removeColumn', 1)->set('collectionId', (string) $table->id)->call('save');
        $this->assertEquals(1.29, Item::where('title', 'Milch')->firstOrFail()->propertyValue($price));
        $this->assertSame(['preis', 'Haltbar bis'], $table->fresh()->properties->pluck('name')->all());

        // Somebody else's table is no choice.
        $this->answerWith(self::RECEIPT);
        $foreign = Collection::factory()->create();
        $page = Volt::test('brain.convert')->set('text', 'Milch')->call('read')->set('collectionId', (string) $foreign->id);
        $this->assertThrows(fn () => $page->call('save'), ModelNotFoundException::class);
        $this->assertSame(0, $foreign->items()->count());
    }

    public function test_an_article_becomes_a_private_page_in_the_app(): void
    {
        $token = ['Authorization' => 'Bearer '.$this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token')];
        $this->answerWith(['kind' => 'page', 'title' => 'Rosen schneiden', 'icon' => '🌹', 'columns' => [], 'rows' => [], 'body' => "## Wann?\n\nIm März."]);

        $proposal = $this->postJson('/api/v1/brain/convert', ['text' => 'Rosen schneidet man im März …'], $token)->assertOk()->json('data');
        $saved = $this->postJson('/api/v1/brain/convert/save', ['proposal' => $proposal, 'private' => true], $token)->assertCreated()->json('data');
        $page = Item::findOrFail($saved['id']);
        $this->assertSame(['page', 'Rosen schneiden', "## Wann?\n\nIm März.", true], [$saved['type'], $page->title, $page->body(), $page->isPrivate()]);
    }

    public function test_problems_are_said_and_nothing_is_saved(): void
    {
        Volt::test('brain.convert')->call('read')->assertSee('Wähle ein Foto oder PDF');
        Volt::test('brain.convert')->set('link', 'javascript:alert(1)')->call('read')->assertHasErrors('link');
        Volt::test('brain.convert')->set('files', [UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')])->call('read')->assertHasErrors('files.0');

        $this->mock(SourceAi::class, fn (MockInterface $ai) => $ai->shouldReceive('read')->andThrow(new AiException('KI nicht erreichbar')));
        Volt::test('brain.convert')->set('text', 'Milch')->call('read')->assertSee('KI nicht erreichbar')->assertSet('proposal', null);
    }

    public function test_only_what_fits_a_table_is_kept(): void
    {
        $clean = SourceAi::clean(['kind' => 'table', 'title' => '', 'columns' => [['name' => 'A', 'type' => 'formula'], 'x'], 'rows' => [['1', ['x'], '3'], 'y']]);
        $this->assertSame(['text', 'text'], array_column($clean['columns'], 'type'));
        $this->assertSame([['1', '']], $clean['rows']);
        $this->assertSame('page', SourceAi::clean(['kind' => 'table', 'columns' => []])['kind']);
    }
}
