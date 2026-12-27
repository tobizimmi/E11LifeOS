<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\User;
use App\Support\ProductLookup;
use App\Support\Shopping\ShoppingTrip;
use App\Support\Today\Decisions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class ShoppingTripAndScanTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    private ShoppingList $list;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->user, $this->household] = $this->memberWithHousehold();
        $this->list = ShoppingList::defaultFor($this->household->id);
        $this->actingAs($this->user);
    }

    private function fill(int $items): void
    {
        foreach (range(1, $items) as $number) {
            $this->list->entries()->create(['household_id' => $this->household->id, 'label' => 'Artikel '.$number]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decision(string $prefix, ?User $user = null): ?array
    {
        return collect(Decisions::for($user ?? $this->user, $this->household->id)['entries'])->first(fn (array $entry): bool => str_starts_with($entry['key'], $prefix));
    }

    public function test_a_full_list_is_suggested_for_a_day_and_becomes_one_task(): void
    {
        $this->travelTo('2027-01-05 10:00'); // a Tuesday
        $this->fill(7);
        $this->assertNull($this->decision('shopping:'));

        $this->fill(1);
        $this->assertSame(['today', 'tomorrow', 'saturday', 'later'], array_column($this->decision('shopping:')['actions'] ?? [], 'do'));

        Volt::test('dashboard')->call('loadWidgets')->assertSee('Einkaufen einplanen?')->call('decide', 'shopping:'.$this->list->id, 'today');
        $trip = ShoppingTrip::for($this->list);
        $this->assertSame(['2027-01-05', ShoppingTrip::MINUTES], [$trip?->dueDate(), $trip?->estimate_minutes]);
        $this->assertNull($this->decision('shopping:'));
        $this->assertStringContainsString('8 Artikel', (string) ($this->decision('task:')['hint'] ?? ''));

        Decisions::decide($this->user, $this->household->id, 'shopping:'.$this->list->id, 'saturday');
        $this->assertSame('2027-01-09', ShoppingTrip::for($this->list)?->dueDate());
        $this->assertSame(1, Item::whereNotNull('shopping_list_id')->count());
    }

    public function test_the_member_chooses_from_how_many_items_on_or_never(): void
    {
        $this->fill(5);
        ShoppingTrip::saveThreshold($this->user, 5);
        $this->assertNotNull($this->decision('shopping:'));

        ShoppingTrip::saveThreshold($this->user, 0);
        $this->assertNull($this->decision('shopping:'));
        $this->assertThrows(fn () => ShoppingTrip::saveThreshold($this->user, 3));
    }

    public function test_only_who_planned_it_has_it_in_the_day_and_nobody_is_asked_again(): void
    {
        $partner = User::factory()->create();
        HouseholdMember::create(['household_id' => $this->household->id, 'user_id' => $partner->id, 'role' => 'member', 'joined_at' => now()]);
        $this->fill(9);
        ShoppingTrip::plan($this->user, $this->list, today()->toDateString());

        $this->assertNotNull($this->decision('task:'));
        $this->assertNull($this->decision('task:', $partner));
        $this->assertNull($this->decision('shopping:', $partner));
    }

    public function test_the_task_ticks_itself_off_with_the_last_item_and_a_slip_takes_it_back(): void
    {
        $this->fill(2);
        $trip = ShoppingTrip::plan($this->user, $this->list, today()->toDateString());
        [$first, $last] = $this->list->entries()->get();

        $first->update(['checked' => true]);
        $this->assertFalse($trip->refresh()->done);
        $last->update(['checked' => true]);
        $this->assertTrue($trip->refresh()->done);

        $last->update(['checked' => false]);
        $this->assertFalse($trip->refresh()->done);
        $last->update(['checked' => true]);

        // Everything back on the list for next week is no slip.
        Volt::test('shopping-list.index')->call('uncheckAll');
        $this->assertTrue($trip->refresh()->done);
        $this->assertSame(2, $this->list->entries()->where('checked', false)->count());
    }

    public function test_scanning_counts_pieces_and_minus_takes_them_back(): void
    {
        Http::fake(['world.openfoodfacts.org/*' => Http::response(['product' => ['product_name' => 'Spaghetti', 'brands' => 'Barilla', 'quantity' => '500 g']])]);
        $page = Volt::test('shopping-list.scan')->call('scan', '8076800195057');
        $entry = ShoppingListEntry::sole();
        $this->assertSame(['Barilla Spaghetti', '500 g'], [$entry->label, $entry->quantity]);

        // The same product as a QR code with its number inside.
        $page->call('scan', 'https://id.example.com/01/08076800195057/21/ABC');
        $this->assertSame('2 × 500 g', $entry->refresh()->quantity);
        Http::assertSentCount(1);

        $page->call('more', $entry->id)->assertSee('3 × 500 g')->call('less', $entry->id)->call('less', $entry->id)->assertSee('500 g');
        $page->call('less', $entry->id);
        $this->assertSame(0, ShoppingListEntry::count());
    }

    public function test_an_unknown_product_is_named_once_for_the_household(): void
    {
        Http::fake(['world.openfoodfacts.org/*' => Http::response([], 404)]);
        Volt::test('shopping-list.scan')->call('scan', '4012345678901')->assertSee('Diesen Artikel kennen wir noch nicht')
            ->call('saveName')->assertHasErrors('name')
            ->set('name', 'Bauernbrot')->call('saveName')->assertSet('unknownCode', '')->assertSee('Bauernbrot');
        Volt::test('shopping-list.scan')->call('scan', '4012345678901')->assertSet('unknownCode', '');
        $this->assertSame('2', ShoppingListEntry::where('label', 'Bauernbrot')->sole()->quantity);

        $this->assertNull(app(ProductLookup::class)->byBarcode('4012345678901', Household::factory()->create()->id));
    }

    public function test_entries_of_other_households_stay_out_of_reach(): void
    {
        [, $other] = $this->memberWithHousehold();
        $foreignList = ShoppingList::defaultFor($other->id);
        $foreign = $foreignList->entries()->create(['household_id' => $other->id, 'label' => 'Fremd']);

        Volt::test('shopping-list.scan')->call('less', $foreign->id)->assertNotFound();
        $this->assertNull(Decisions::decide($this->user, $this->household->id, 'shopping:'.$foreignList->id, 'today'));
        $this->assertSame(0, Item::whereNotNull('shopping_list_id')->count());
    }

    public function test_the_app_scans_plans_and_changes_pieces(): void
    {
        Http::fake(['world.openfoodfacts.org/*' => Http::response([], 404)]);
        $this->withToken(ApiToken::issue($this->user, 'iPhone'));
        $url = '/api/v1/shopping/lists/'.$this->list->id;

        $this->postJson($url.'/scan', ['code' => 'WLAN'])->assertOk()->assertJsonPath('data.status', 'invalid');
        $this->postJson($url.'/scan', ['code' => '4012345678901'])->assertOk()->assertJsonPath('data.status', 'unknown');
        $id = $this->postJson($url.'/scan', ['code' => '4012345678901', 'name' => 'Brot'])->assertOk()->assertJsonPath('data.entry.label', 'Brot')->json('data.entry.id');
        $this->postJson('/api/v1/shopping/entries/'.$id.'/pieces', ['by' => 1])->assertOk()->assertJsonPath('data.entry.quantity', '2');
        $this->postJson('/api/v1/shopping/entries/'.$id.'/pieces', ['by' => -1])->assertOk()->assertJsonPath('data.entry.quantity', null);

        $this->postJson($url.'/plan', ['date' => today()->subDay()->toDateString()])->assertStatus(422);
        $this->postJson($url.'/plan', ['date' => today()->toDateString()])->assertOk()->assertJsonPath('data.trip.date', today()->toDateString());
        $this->getJson($url)->assertOk()->assertJsonPath('data.trip.date', today()->toDateString());
        $this->putJson('/api/v1/shopping/ask', ['from' => 12])->assertOk();
        $this->getJson('/api/v1/shopping/lists')->assertOk()->assertJsonPath('data.ask.from', 12);
    }
}
