<?php

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\Collection;
use App\Models\Contact;
use App\Models\Household;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\RealEstate;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\Tag;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\RealEstate\Units;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Two people work on the same thing at the same time: nobody's changes disappear.
 */
class EditingTogetherTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /**
     * @return array{User, User, Household}
     */
    private function two(): array
    {
        [$anna, $household] = $this->memberWithHousehold();

        return [$anna, $this->addMemberTo($household), $household];
    }

    private function page(User $user, Household $household): Item
    {
        return Item::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'type' => Item::TYPE_NOTE, 'visibility' => Item::VISIBILITY_SHARED, 'title' => 'Plan', 'content' => ['body' => "Eins\n\nZwei\n\nDrei", 'wide' => '1']]);
    }

    public function test_two_people_write_on_the_same_page(): void
    {
        [$anna, $ben, $household] = $this->two();
        $page = $this->page($anna, $household);

        $first = Volt::actingAs($anna)->test('pages.index', ['item' => $page->id])->call('write');
        $second = Volt::actingAs($ben)->test('pages.index', ['item' => $page->id])->call('write');

        Volt::actingAs($anna);
        $first->call('autosave', 'Plan', "Eins von Anna\n\nZwei\n\nDrei");
        $this->actingAs($ben);
        $second->call('autosave', 'Plan für Mai', "Eins\n\nZwei\n\nDrei von Ben");
        $this->assertEquals(['body' => "Eins von Anna\n\nZwei\n\nDrei von Ben", 'wide' => '1'], $page->refresh()->content);

        // Anna's browser still shows her own text and goes on writing in it.
        $this->actingAs($anna);
        $first->call('autosave', 'Plan', "Eins von Anna!\n\nZwei\n\nDrei");
        $this->assertSame("Eins von Anna!\n\nZwei\n\nDrei von Ben", $page->refresh()->body());
        $this->assertSame('Plan für Mai', $page->title);

        // A quiet moment brings Ben's words to her, and they know of each other.
        $this->actingAs($ben);
        $second->call('together', 'Plan für Mai', "Eins\n\nZwei\n\nDrei von Ben");
        $this->actingAs($anna);
        $first->call('together', 'Plan', "Eins von Anna!\n\nZwei\n\nDrei")->assertReturned(fn (array $now): bool => $now['body'] === "Eins von Anna!\n\nZwei\n\nDrei von Ben" && $now['title'] === 'Plan für Mai' && $now['names'] === [$ben->name]);
        $first->call('shown', 'Plan für Mai', "Eins von Anna!\n\nZwei\n\nDrei von Ben")->call('finishWriting', 'Plan für Mai', "Eins von Anna!\n\nDrei von Ben");
        $this->assertSame("Eins von Anna!\n\nDrei von Ben", $page->refresh()->body());
    }

    public function test_a_form_keeps_what_the_other_one_changed_and_asks_only_for_the_same_field(): void
    {
        [$anna, $ben, $household] = $this->two();
        $person = Contact::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'visibility' => 'shared', 'name' => 'Oma', 'phone' => '1', 'address' => 'Alt', 'notes' => "Mag Tee\nMag Blumen"]);
        $component = Volt::actingAs($anna)->test('people.index')->call('edit', $person->id)->set('contact.phone', '2')->set('contact.notes', "Mag grünen Tee\nMag Blumen");

        $person->fresh()?->update(['address' => 'Neu', 'notes' => "Mag Tee\nMag Rosen"]);
        $component->call('save')->assertHasNoErrors();
        $person->refresh();
        $this->assertSame(['2', 'Neu', "Mag grünen Tee\nMag Rosen"], [$person->phone, $person->address, $person->notes]);

        $component->call('edit', $person->id)->set('contact.phone', '3');
        $person->fresh()?->update(['phone' => '4']);
        $component->call('save')->assertDispatched('toast', fn (string $name, array $params): bool => str_contains($params['message'], '„4“'));
        $this->assertSame('4', $person->refresh()->phone);
        $component->call('save');
        $this->assertSame('3', $person->refresh()->phone);
    }

    public function test_an_open_recipe_form_does_not_undo_other_changes(): void
    {
        [$anna, , $household] = $this->two();
        $household->setAddon('recipes', true);
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'title' => 'Brot', 'servings' => 2, 'ingredients' => [['amount' => '1', 'unit' => 'kg', 'name' => 'Mehl']], 'instructions' => [['text' => 'Backen']]]);
        $form = Volt::actingAs($anna)->test('recipes.form', ['recipe' => $recipe->id])->set('title', 'Bauernbrot');

        $recipe->fresh()?->update(['ingredients' => [['amount' => '1', 'unit' => 'kg', 'name' => 'Mehl'], ['amount' => '20', 'unit' => 'g', 'name' => 'Salz']]]);
        $form->call('save')->assertHasNoErrors();

        $this->assertSame('Bauernbrot', $recipe->refresh()->title);
        $this->assertCount(2, $recipe->ingredients);
    }

    public function test_the_app_joins_texts_and_reports_the_same_field(): void
    {
        [$anna, , $household] = $this->two();
        $page = $this->page($anna, $household);
        $person = Contact::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'name' => 'Oma', 'phone' => '1', 'address' => 'Alt', 'birthday' => '1950-01-02']);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $anna->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));

        $page->update(['content' => ['body' => "Eins neu\n\nZwei\n\nDrei"]]);
        $this->putJson("/api/v1/pages/{$page->id}", ['body' => "Eins\n\nZwei\n\nDrei neu", 'known_body' => "Eins\n\nZwei\n\nDrei"])->assertOk()->assertJsonPath('data.body', "Eins neu\n\nZwei\n\nDrei neu");

        $known = ['name' => 'Oma', 'phone' => '1', 'address' => 'Alt', 'birthday' => '1950-01-02'];
        $person->update(['address' => 'Neu', 'birthday' => '1951-01-02']);
        $this->putJson("/api/v1/people/{$person->id}", ['phone' => '2'] + $known + ['_known' => $known])->assertOk();
        $person->refresh();
        $this->assertSame(['2', 'Neu', '1951-01-02'], [$person->phone, $person->address, $person->birthday?->toDateString()]);

        $change = ['name' => 'Oma', 'phone' => '9', '_known' => $known];
        $this->putJson("/api/v1/people/{$person->id}", $change)->assertConflict();
        $this->assertSame('2', $person->refresh()->phone);
        $this->putJson("/api/v1/people/{$person->id}", array_diff_key($change, ['_known' => 1]))->assertOk();
        $this->assertSame('9', $person->refresh()->phone);
    }

    public function test_saving_again_after_the_question_overwrites_only_the_field_it_was_about(): void
    {
        [$anna, , $household] = $this->two();
        $person = Contact::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'visibility' => 'shared', 'name' => 'Oma', 'phone' => '1', 'address' => 'Alt']);
        $form = Volt::actingAs($anna)->test('people.index')->call('edit', $person->id)->set('contact.phone', '2');
        $person->fresh()?->update(['phone' => '3', 'address' => 'Neu']);

        $form->call('save');
        $form->call('save')->assertHasNoErrors();
        $person->refresh();
        $this->assertSame(['2', 'Neu'], [$person->phone, $person->address]);
    }

    public function test_tags_and_categories_of_two_people_are_joined(): void
    {
        [$anna, , $household] = $this->two();
        $household->setAddon('recipes', true);
        $names = fn (Item|Recipe $record): array => $record->tags()->orderBy('name')->pluck('name')->all();

        // Straight in the open task: the browser says which tags it showed.
        $task = Item::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'type' => Item::TYPE_TODO, 'collection_id' => Collection::tasksFor($household->id)->id, 'visibility' => Item::VISIBILITY_SHARED, 'content' => ['body' => "Eins\nZwei"]]);
        $task->syncTagNames(['garten', 'eilig', 'ben']);
        Volt::actingAs($anna)->test('tasks.index')->call('updateTags', $task->id, 'garten, haus', 'garten, eilig')->call('saveNotes', $task->id, "Eins neu\nZwei", "Eins\nZwei");
        $this->assertSame(['ben', 'garten', 'haus'], $names($task));
        $task->refresh()->update(['content' => ['body' => "Eins neu\nZwei von Ben"]]);
        Volt::actingAs($anna)->test('tasks.index')->call('saveNotes', $task->id, "Eins ganz neu\nZwei", "Eins neu\nZwei");
        $this->assertSame("Eins ganz neu\nZwei von Ben", $task->refresh()->body());

        // In the recipe form.
        [$cake, $quick, $summer] = array_map(fn (string $name): RecipeCategory => RecipeCategory::factory()->create(['household_id' => $household->id, 'name' => $name]), ['Kuchen', 'Schnell', 'Sommer']);
        $recipe = Recipe::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);
        $recipe->syncTagNames(['alt']);
        $recipe->categories()->sync([$cake->id]);
        $form = Volt::actingAs($anna)->test('recipes.form', ['recipe' => $recipe->id])->set('tagsInput', 'alt, anna')->set('categoryIds', [$cake->id, $quick->id]);
        $recipe->tags()->attach(Tag::firstOrCreate(['household_id' => $household->id, 'name' => 'ben']));
        $recipe->categories()->sync([$summer->id]);
        $form->call('save')->assertHasNoErrors();
        $this->assertSame(['alt', 'anna', 'ben'], $names($recipe));
        $this->assertEqualsCanonicalizing([$quick->id, $summer->id], $recipe->categories()->pluck('recipe_categories.id')->all());

        // In a page.
        $page = $this->page($anna, $household);
        $page->syncTagNames(['reise']);
        $form = Volt::actingAs($anna)->test('pages.index')->call('edit', $page->id)->set('tagsInput', 'reise, anna');
        $page->tags()->attach(Tag::firstOrCreate(['household_id' => $household->id, 'name' => 'ben']));
        $form->call('save')->assertHasNoErrors();
        $this->assertSame(['anna', 'ben', 'reise'], $names($page));
    }

    public function test_the_app_joins_tags(): void
    {
        [$anna, , $household] = $this->two();
        $task = Item::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id, 'type' => Item::TYPE_TODO, 'collection_id' => Collection::tasksFor($household->id)->id, 'visibility' => Item::VISIBILITY_SHARED]);
        $task->syncTagNames(['garten', 'ben']);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => $anna->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token'));

        $this->putJson("/api/v1/tasks/{$task->id}/details", ['tags' => ['garten', 'anna'], '_known' => ['tags' => ['garten']]])->assertOk();
        $this->assertSame(['anna', 'ben', 'garten'], $task->tags()->orderBy('name')->pluck('name')->all());
        $this->putJson("/api/v1/items/{$task->id}/extras", ['tags' => ['garten'], '_known' => ['tags' => ['garten', 'anna']]])->assertOk();
        $this->assertSame(['ben', 'garten'], $task->tags()->orderBy('name')->pluck('name')->all());
        $task->refresh()->update(['content' => ['body' => "Eins\nZwei von Ben"]]);
        $this->putJson("/api/v1/items/{$task->id}/extras", ['body' => "Eins von Anna\nZwei", 'known_body' => "Eins\nZwei"])->assertOk();
        $this->assertSame("Eins von Anna\nZwei von Ben", $task->refresh()->body());
        $this->putJson("/api/v1/tasks/{$task->id}/details", ['tags' => ['nur']])->assertOk();
        $this->assertSame(['nur'], $task->tags()->pluck('name')->all());
    }

    public function test_invoice_lines_and_co_owners_are_not_overwritten_unasked(): void
    {
        [$anna, , $household] = $this->two();
        BusinessProfile::factory()->create(['user_id' => $anna->id, 'household_id' => $household->id]);
        $line = fn (string $text): array => ['position' => 1, 'description' => $text, 'quantity' => 1, 'unit' => 'h', 'unit_price' => 90, 'discount_percent' => 0, 'vat_rate' => 0];
        $invoice = Invoice::factory()->create(['user_id' => $anna->id, 'household_id' => $household->id, 'status' => Invoice::DRAFT, 'subject' => 'Alt']);
        $invoice->items()->delete();
        $invoice->items()->create($line('Beratung'));
        $lines = fn (): array => $invoice->items()->orderBy('position')->pluck('description')->all();
        $change = function (string $text) use ($invoice, $line): void {
            $invoice->items()->delete();
            $invoice->items()->create($line($text));
        };

        // Only the other window changed the lines: they stay, and the new subject is saved.
        $form = Volt::actingAs($anna)->test('business.invoice-form', ['invoice' => $invoice->fresh()])->set('subject', 'Neu');
        $change('Planung');
        $form->call('save')->assertHasNoErrors();
        $this->assertSame([['Planung'], 'Neu'], [$lines(), $invoice->refresh()->subject]);

        // Both did: it asks first.
        $form = Volt::actingAs($anna)->test('business.invoice-form', ['invoice' => $invoice->fresh()])->set('items.0.description', 'Schulung');
        $change('Aufbau');
        $form->call('save')->assertDispatched('toast')->assertNoRedirect();
        $this->assertSame(['Aufbau'], $lines());
        $form->call('save')->assertRedirect();
        $this->assertSame(['Schulung'], $lines());

        $house = RealEstate::factory()->create(['household_id' => $household->id, 'created_by' => $anna->id]);
        Units::saveOwners($house, [['name' => 'Anna', 'share' => 50], ['name' => 'Ben', 'share' => 50]]);
        $form = Volt::actingAs($anna)->test('real-estate.units', ['realEstateId' => $house->id])->call('editOwners')->set('owners.0.name', 'Anna M.');
        Units::saveOwners($house, [['name' => 'Anna', 'share' => 40], ['name' => 'Ben', 'share' => 60]]);
        $form->call('saveOwners')->assertDispatched('toast');
        $this->assertSame('Anna', $house->owners()->firstOrFail()->name);
        $form->call('saveOwners')->assertHasNoErrors();
        $this->assertSame('Anna M.', $house->owners()->firstOrFail()->name);
    }

    public function test_forms_that_are_filled_with_the_page_keep_other_changes(): void
    {
        [$anna, , $household] = $this->two();
        $own = ['household_id' => $household->id, 'created_by' => $anna->id];

        $house = RealEstate::factory()->create($own + ['visibility' => 'shared', 'city' => 'Alt', 'notes' => null, 'liquid_funds' => 10]);
        $details = Volt::actingAs($anna)->test('real-estate.show', ['realEstate' => $house->id])->set('details.street', 'Annaweg 1');
        $landlord = Volt::actingAs($anna)->test('real-estate.rental', ['realEstateId' => $house->id])->set('landlord.landlord_name', 'Anna');
        $house->fresh()?->update(['city' => 'Neu', 'landlord_address' => 'Benweg 2']);
        $details->call('saveDetails')->assertHasNoErrors();
        $landlord->call('saveLandlord')->assertHasNoErrors();
        $house->refresh();
        $this->assertSame(['Annaweg 1', 'Neu', 'Anna', 'Benweg 2'], [$house->street, $house->city, $house->landlord_name, $house->landlord_address]);

        // The form shows Ben's city now, so nobody is asked about it when it is saved once more.
        $details->assertSet('details.city', 'Neu')->set('details.notes', 'x')->call('saveDetails')->assertHasNoErrors();
        $this->assertSame(['Neu', 'x'], [$house->refresh()->city, $house->notes]);

        $trip = Trip::factory()->create($own + ['visibility' => 'shared', 'title' => 'Rom', 'destination' => null, 'budget' => null]);
        $form = Volt::actingAs($anna)->test('trips.show', ['trip' => $trip->id])->set('details.title', 'Rom im Mai');
        $trip->fresh()?->update(['budget' => 900]);
        $form->call('saveDetails')->assertHasNoErrors();
        $this->assertSame(['Rom im Mai', 900.0], [$trip->refresh()->title, (float) $trip->budget]);

        $car = Vehicle::factory()->create($own + ['visibility' => 'shared', 'name' => 'Auto', 'plate' => 'A']);
        $form = Volt::actingAs($anna)->test('vehicles.show', ['vehicle' => $car->id])->set('details.name', 'Kombi');
        $car->fresh()?->update(['plate' => 'B']);
        $form->call('saveDetails')->assertHasNoErrors();
        $this->assertSame(['Kombi', 'B'], [$car->refresh()->name, $car->plate]);
    }
}
