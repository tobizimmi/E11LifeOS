<?php

namespace Tests\Feature;

use App\Mail\BusinessDocumentMail;
use App\Models\BankAccount;
use App\Models\BusinessProfile;
use App\Models\Collection;
use App\Models\Household;
use App\Models\Item;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Mobile API for what until now only the web version could do: several shopping lists, undo,
 * and the actions of recipes, pages, collections and business documents.
 */
class ApiParityTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    private function page(User $user, Household $household, string $title, string $body = '', string $visibility = Item::VISIBILITY_SHARED): Item
    {
        return Item::create(['household_id' => $household->id, 'type' => Item::TYPE_NOTE, 'visibility' => $visibility, 'title' => $title, 'created_by' => $user->id, 'content' => ['body' => $body]]);
    }

    public function test_shopping_lists_are_created_filled_shared_and_deleted_with_undo(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $first = $this->getJson('/api/v1/shopping/lists', $headers)->assertOk()->assertJsonCount(1, 'data.lists')->json('data.lists.0.id');
        $this->deleteJson("/api/v1/shopping/lists/{$first}", [], $headers)->assertStatus(422);

        $list = $this->postJson('/api/v1/shopping/lists', ['name' => 'Drogerie', 'icon' => '🧴'], $headers)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/shopping/lists/{$list}/entries", ['text' => '2 Seife, Zahnpasta'], $headers)->assertCreated()->assertJsonCount(2, 'data');
        $entry = ShoppingListEntry::where('label', 'Zahnpasta')->firstOrFail();

        $this->putJson("/api/v1/shopping/entries/{$entry->id}", ['quantity' => '3', 'note' => 'mild', 'list_id' => $first], $headers)->assertOk()->assertJsonPath('data.list_id', $first)->assertJsonPath('data.note', 'mild');
        $undo = $this->deleteJson("/api/v1/shopping/entries/{$entry->id}", [], $headers)->assertOk()->json('data.undo');
        $this->assertModelMissing($entry);
        $this->postJson('/api/v1/undo', ['token' => $undo], $headers)->assertOk();
        $this->assertSame('mild', $entry->fresh()?->note);
        $this->postJson('/api/v1/undo', ['token' => $undo], $headers)->assertStatus(410);

        $url = $this->postJson("/api/v1/shopping/lists/{$list}/share", ['days' => 7], $headers)->assertOk()->json('data.share_url');
        $this->get($url)->assertOk()->assertSee('Seife');
        $this->deleteJson("/api/v1/shopping/lists/{$list}/share", [], $headers)->assertOk()->assertJsonPath('data.share_url', null);

        $undo = $this->deleteJson("/api/v1/shopping/lists/{$list}", [], $headers)->assertOk()->json('data.undo');
        $this->postJson('/api/v1/undo', ['token' => $undo], $headers)->assertOk();
        $this->getJson("/api/v1/shopping/lists/{$list}", $headers)->assertOk()->assertJsonPath('data.items.0.label', 'Seife');
    }

    public function test_after_shopping_the_list_is_cleared_or_started_again(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $list = ShoppingList::defaultFor($household->id);

        foreach (['Milch', 'Brot'] as $label) {
            ShoppingListEntry::create(['household_id' => $household->id, 'shopping_list_id' => $list->id, 'label' => $label, 'checked' => true]);
        }

        $this->postJson("/api/v1/shopping/lists/{$list->id}/finish", ['action' => 'uncheck'], $headers)->assertOk()->assertJsonPath('data.count', 2);
        $this->assertSame(2, $list->entries()->where('checked', false)->count());
        $list->entries()->where('label', 'Milch')->first()?->update(['checked' => true]);
        $this->postJson("/api/v1/shopping/lists/{$list->id}/finish", ['action' => 'clear'], $headers)->assertOk()->assertJsonPath('data.count', 1);
        $this->assertSame(['Brot'], $list->entries()->pluck('label')->all());
    }

    public function test_a_barcode_becomes_a_product_name(): void
    {
        Http::fake(['world.openfoodfacts.org/*' => Http::response(['product' => ['product_name_de' => 'Haferdrink', 'brands' => 'Beispiel', 'quantity' => '1 l']])]);
        [$user] = $this->memberWithHousehold();

        $this->getJson('/api/v1/shopping/barcode/4006381333931', $this->headersFor($user))->assertOk()->assertJsonPath('data.name', 'Beispiel Haferdrink')->assertJsonPath('data.quantity', '1 l');
    }

    public function test_lists_undo_and_records_of_others_are_out_of_reach(): void
    {
        [$user] = $this->memberWithHousehold();
        [$other, $foreign] = $this->memberWithHousehold();
        $list = ShoppingList::defaultFor($foreign->id);
        $entry = ShoppingListEntry::create(['household_id' => $foreign->id, 'shopping_list_id' => $list->id, 'label' => 'Milch']);
        $page = $this->page($other, $foreign, 'Fremd');
        $collection = Collection::create(['household_id' => $foreign->id, 'name' => 'Fremd', 'created_by' => $other->id]);
        $recipe = Recipe::factory()->create(['household_id' => $foreign->id, 'created_by' => $other->id]);
        $undo = $this->deleteJson("/api/v1/shopping/entries/{$entry->id}", [], $this->headersFor($other))->json('data.undo');
        $headers = $this->headersFor($user);

        $this->getJson("/api/v1/shopping/lists/{$list->id}", $headers)->assertNotFound();
        $this->postJson('/api/v1/undo', ['token' => $undo], $headers)->assertStatus(410);
        $this->postJson("/api/v1/pages/{$page->id}/share", ['days' => null], $headers)->assertNotFound();
        $this->getJson("/api/v1/pages/{$page->id}/revisions", $headers)->assertNotFound();
        $this->putJson("/api/v1/collections/{$collection->id}", ['name' => 'x'], $headers)->assertNotFound();
        $this->postJson("/api/v1/recipes/{$recipe->id}/share", ['days' => null], $headers)->assertNotFound();
        $this->postJson('/api/v1/pages', ['title' => 'Kind', 'parent_id' => $page->id], $headers)->assertNotFound();
    }

    public function test_recipe_favorite_rating_cooking_sharing_copy_and_archive(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'title' => 'Suppe', 'servings' => 2, 'ingredients' => [['name' => 'Linsen', 'amount' => '100', 'unit' => 'g'], ['name' => 'Karotte', 'amount' => '1', 'unit' => '']]]);
        $path = "/api/v1/recipes/{$recipe->id}";

        $this->postJson($path.'/favorite', [], $headers)->assertOk()->assertJsonPath('data.favorite', true);
        $this->putJson($path.'/rating', ['rating' => 4, 'comment' => 'Mehr Salz'], $headers)->assertOk()->assertJsonPath('data.my_rating', 4);
        $this->getJson('/api/v1/recipes', $headers)->assertOk()->assertJsonPath('data.0.favorite', true)->assertJsonPath('data.0.average', 4);
        $this->putJson($path.'/rating', ['rating' => null], $headers)->assertOk()->assertJsonPath('data.my_rating', null);
        $this->postJson($path.'/cooked', ['servings' => 4], $headers)->assertOk()->assertJsonPath('data.cooked_count', (int) $recipe->cooked_count + 1)->assertJsonPath('data.pantry', []);

        $this->getJson($path.'/ingredients?servings=4', $headers)->assertOk()->assertJsonPath('data.items.0.amount', '200 g');
        $this->postJson($path.'/shopping', ['servings' => 4, 'indexes' => [0]], $headers)->assertOk()->assertJsonPath('data.added', 1);
        $this->assertDatabaseHas('shopping_list_entries', ['label' => 'Linsen', 'quantity' => '200 g', 'note' => 'Suppe']);

        $url = $this->postJson($path.'/share', ['days' => null], $headers)->assertOk()->json('data.share_url');
        $this->get($url)->assertOk()->assertSee('Suppe');
        $this->deleteJson($path.'/share', [], $headers)->assertOk();
        $this->get($url)->assertNotFound();

        $copy = $this->postJson($path.'/duplicate', [], $headers)->assertCreated()->json('data.id');
        $this->assertNotSame($recipe->id, $copy);
        $this->postJson($path.'/archive', [], $headers)->assertOk()->assertJsonPath('data.archived', true);
        $this->getJson('/api/v1/recipes/archived', $headers)->assertOk()->assertJsonPath('data.0.id', $recipe->id);
    }

    public function test_a_cookbook_is_planned(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $recipes = Recipe::factory()->count(2)->create(['household_id' => $household->id, 'created_by' => $user->id]);

        $book = $this->postJson('/api/v1/cookbooks', ['title' => 'Für Lena'], $headers)->assertCreated()->assertJsonPath('data.count', 2)->json('data.id');
        $path = "/api/v1/cookbooks/{$book}";
        $chapter = $this->postJson($path.'/chapters', ['name' => 'Klassiker'], $headers)->assertOk()->json('data.chapters.0.key');
        $this->assertStringStartsWith('own:', $chapter);
        $this->putJson($path.'/recipes/'.$recipes[0]->id, ['chapter' => $chapter], $headers)->assertOk()->assertJsonPath('data.chapters.0.recipes.0.id', $recipes[0]->id);
        $this->putJson($path.'/chapters/'.$chapter, ['name' => 'Von Oma', 'move' => 'down'], $headers)->assertOk()->assertJsonPath('data.chapters.1.title', 'Von Oma');
        $this->putJson($path.'/recipes/'.$recipes[1]->id, ['hidden' => true], $headers)->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.hidden.0.id', $recipes[1]->id);
        $this->putJson($path, ['title' => 'Buch', 'group' => 'none', 'photos' => false], $headers)->assertOk()->assertJsonPath('data.settings.photos', false)->assertJsonPath('data.title', 'Buch');
        $this->deleteJson($path.'/chapters/'.$chapter, [], $headers)->assertOk();
        $undo = $this->deleteJson($path, [], $headers)->assertOk()->json('data.undo');
        $this->postJson('/api/v1/undo', ['token' => $undo], $headers)->assertOk();

        [$other] = $this->memberWithHousehold();
        $this->getJson($path, $this->headersFor($other))->assertNotFound();
    }

    public function test_page_favorite_link_versions_subpages_and_tasks(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);
        $page = $this->page($user, $household, 'Umzug', "- [ ] Kartons\n- [ ] Milch", Item::VISIBILITY_PRIVATE);
        $path = "/api/v1/pages/{$page->id}";

        $this->postJson($path.'/favorite', [], $headers)->assertOk()->assertJsonPath('data.favorite', true);
        $this->getJson('/api/v1/pages', $headers)->assertOk()->assertJsonPath('data.0.favorite', true);
        $this->getJson('/api/v1/pages/bookmarks', $headers)->assertOk()->assertJsonPath('data.favorites.0', $page->id);

        $this->putJson($path, ['body' => 'Neu'], $headers)->assertOk();
        $revision = $this->getJson($path.'/revisions', $headers)->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->postJson($path.'/revisions/'.$revision.'/restore', [], $headers)->assertOk()->assertJsonPath('data.body', "- [ ] Kartons\n- [ ] Milch");

        $this->postJson($path.'/checklist', ['index' => 0, 'to' => 'task'], $headers)->assertOk()->assertJsonPath('data.tasks.0.title', 'Kartons');
        $this->postJson($path.'/checklist', ['index' => 0, 'to' => 'task'], $headers)->assertStatus(422);
        $this->postJson($path.'/checklist', ['index' => 1, 'to' => 'shopping'], $headers)->assertOk();
        $this->assertDatabaseHas('shopping_list_entries', ['label' => 'Milch']);
        $this->assertStringContainsString('- [x] Milch', (string) $page->fresh()?->body());

        $child = $this->postJson('/api/v1/pages', ['title' => 'Kisten', 'parent_id' => $page->id], $headers)->assertCreated()->json('data.id');
        $this->assertTrue((bool) Item::find($child)?->isPrivate());
        $this->postJson($path.'/task', [], $headers)->assertStatus(422);
        $this->postJson("/api/v1/pages/{$child}/task", [], $headers)->assertOk();
        $this->assertSame(Item::TYPE_TODO, Item::find($child)?->type);

        $url = $this->postJson($path.'/share', ['days' => 30], $headers)->assertOk()->json('data.share_url');
        $this->get($url)->assertOk()->assertSee('Umzug');
        $this->deleteJson($path.'/share', [], $headers)->assertOk();
        $this->get($url)->assertNotFound();
    }

    public function test_a_collection_is_set_up(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $this->getJson('/api/v1/collections/templates', $headers)->assertOk()->assertJsonPath('data.0.key', 'blank');
        $id = $this->postJson('/api/v1/collections', ['name' => 'Werkzeug', 'template' => 'blank', 'icon' => '🔧'], $headers)->assertCreated()->json('data.id');
        $path = "/api/v1/collections/{$id}";
        $properties = $this->postJson($path.'/properties', ['name' => 'Ort', 'type' => 'select', 'options' => ['Keller', 'Garage']], $headers)->assertCreated()->json('data.properties');
        $field = $properties[0]['id'];
        $option = $properties[0]['options'][0]['id'];
        $this->postJson($path.'/properties', ['name' => 'Summe', 'type' => 'formula'], $headers)->assertStatus(422);
        $second = $this->postJson($path.'/properties', ['name' => 'Preis', 'type' => 'number'], $headers)->assertCreated()->json('data.properties.1.id');
        $this->putJson($path.'/properties/'.$second, ['move' => 'up', 'name' => 'Kosten'], $headers)->assertOk()->assertJsonPath('data.properties.0.name', 'Kosten');

        $item = $this->postJson($path.'/items', ['title' => 'Bohrer', 'properties' => [$field => $option, $second => 'keine Zahl']], $headers)->assertCreated()->assertJsonPath("data.properties.{$field}", $option)->json('data.id');
        $this->assertArrayNotHasKey($second, (array) Item::find($item)?->properties);
        $this->deleteJson($path.'/properties/'.$field.'/options/'.$option, [], $headers)->assertOk();
        $this->assertArrayNotHasKey($field, (array) Item::find($item)?->properties);
        $this->deleteJson($path.'/properties/'.$field, [], $headers)->assertOk()->assertJsonCount(1, 'data.properties');

        $this->postJson($path.'/template', ['name' => 'Werkstatt'], $headers)->assertCreated();
        $this->assertStringStartsWith('custom:', collect($this->getJson('/api/v1/collections/templates', $headers)->json('data'))->firstWhere('label', 'Werkstatt')['key']);
        $this->get($this->postJson($path.'/share', ['days' => null], $headers)->assertOk()->json('data.share_url'))->assertOk()->assertSee('Bohrer');

        $this->postJson("/api/v1/items/{$item}/shopping", [], $headers)->assertOk();
        $this->postJson("/api/v1/items/{$item}/task", [], $headers)->assertOk();
        $this->assertSame(Item::TYPE_TODO, Item::find($item)?->type);
        $this->deleteJson($path, [], $headers)->assertOk();
        $this->assertNull(Collection::find($id));
        $this->deleteJson('/api/v1/collections/'.Collection::tasksFor($household->id)->id, [], $headers)->assertForbidden();
    }

    public function test_business_documents_are_sent_matched_cancelled_and_converted(): void
    {
        Mail::fake();
        [$user, $household] = $this->memberWithHousehold();
        BusinessProfile::create(['user_id' => $user->id, 'household_id' => $household->id, 'company_name' => 'Muster', 'street' => 'Weg 1', 'postal_code' => '50667', 'city' => 'Köln', 'tax_number' => '123/456/789', 'small_business' => true]);
        $headers = $this->headersFor($user);
        $new = fn (string $type): int => $this->postJson('/api/v1/business/invoices', ['type' => $type, 'recipient' => 'Kunde', 'service_period' => 'Mai', 'issue' => true, 'items' => [['description' => 'Beratung', 'quantity' => 1, 'unit_price' => 100]]], $headers)->assertCreated()->json('data.id');

        $invoice = $new('invoice');
        $path = "/api/v1/business/invoices/{$invoice}";
        $mail = $this->getJson($path.'/mail', $headers)->assertOk()->json('data');
        $this->postJson($path.'/mail', ['to' => 'kunde@example.com', 'subject' => $mail['subject'], 'body' => $mail['body']], $headers)->assertOk();
        Mail::assertSent(BusinessDocumentMail::class);
        $this->get($this->postJson($path.'/link', [], $headers)->assertOk()->json('data.url'))->assertOk();

        $account = BankAccount::create(['user_id' => $user->id, 'household_id' => $household->id, 'name' => 'Giro']);
        $transaction = Transaction::create(['household_id' => $household->id, 'user_id' => $user->id, 'bank_account_id' => $account->id, 'booked_on' => today(), 'amount' => 100, 'counterparty' => 'Kunde', 'purpose' => 'Rechnung', 'category' => 'other_income', 'import_hash' => 'x']);
        $this->getJson($path.'/matches', $headers)->assertOk()->assertJsonPath('data.0.id', $transaction->id);
        $payment = $this->postJson($path.'/match', ['transaction_id' => $transaction->id], $headers)->assertOk()->assertJsonPath('data.status', 'paid')->json('data.payments.0.id');
        $this->deleteJson($path.'/payments/'.$payment, [], $headers)->assertOk()->assertJsonPath('data.status', 'open');

        $this->postJson($path.'/cancel', [], $headers)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($path.'/credit', [], $headers)->assertStatus(422);
        $draft = $this->postJson($path.'/duplicate', [], $headers)->assertCreated()->assertJsonPath('data.draft', true)->json('data.id');
        $change = ['recipient' => 'Andere Firma', 'service_period' => 'Juni', 'items' => [['description' => 'Workshop', 'quantity' => 2, 'unit_price' => 50]]];
        $this->putJson("/api/v1/business/invoices/{$draft}", $change, $headers)->assertOk()->assertJsonPath('data.recipient', 'Andere Firma')->assertJsonCount(1, 'data.items')->assertJsonPath('data.net_total', 100);
        $this->putJson($path, $change, $headers)->assertStatus(422);

        $quote = $new('quote');
        $this->postJson("/api/v1/business/invoices/{$quote}/decide", ['status' => 'accepted'], $headers)->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->postJson("/api/v1/business/invoices/{$quote}/convert", [], $headers)->assertCreated()->assertJsonPath('data.type', 'invoice');

        [$other] = $this->memberWithHousehold();
        $this->postJson($path.'/link', [], $this->headersFor($other))->assertNotFound();
    }
}
