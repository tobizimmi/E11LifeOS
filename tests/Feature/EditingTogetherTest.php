<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\Recipe;
use App\Models\User;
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
}
