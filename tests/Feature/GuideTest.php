<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MealPlan;
use App\Models\PracticeRecord;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use App\Support\Guide;
use App\Support\Modules\ModuleCatalog;
use App\Support\Navigation;
use App\Support\Onboarding;
use App\Support\PracticeData;
use App\Support\QuickCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class GuideTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $user;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->household] = $this->memberWithHousehold();
    }

    public function test_every_area_of_the_menu_has_a_complete_card(): void
    {
        $source = Guide::source();
        // Also the areas this member may not use, as another one can.
        preg_match_all("/^            '([a-z_]+)' => (?:\\$|\\[)/m", (string) file_get_contents(app_path('Support/Navigation.php')), $found);
        $areas = array_values(array_diff(array_unique($found[1]), ['pinned', 'hidden'], array_keys(Navigation::groups()), array_keys(Navigation::presets())));
        $areas = array_values(array_unique([...$areas, ...array_keys(Navigation::modules($this->user))]));
        $this->assertGreaterThan(50, count($areas));
        $this->assertSame([], array_values(array_diff($areas, array_keys($source))), 'Areas without a card in resources/guide/de.php');

        foreach ($source as $key => $card) {
            $this->assertNotSame('', $card['why'], $key);
            $this->assertNotSame('', $card['example'], $key);
            $this->assertNotSame('', $card['words'], $key);
            $this->assertContains(count($card['steps']), [1, 2, 3], $key);
            $this->assertNotSame([], $card['tips'], $key);
            $this->assertSame([], array_values(array_diff($card['with'], array_keys($source))), "Unknown related area on the card of {$key}");

            foreach ($card['steps'] as $step) {
                $this->assertTrue(! isset($step[1]) || (Route::has($step[1]) && filled($step[2] ?? null)), "Step without a valid link on the card of {$key}");
            }
        }
    }

    public function test_a_question_leads_to_its_answer(): void
    {
        $this->assertSame(['shopping', 'Wie teile ich eine Liste?'], array_values(array_intersect_key(Guide::search($this->user, 'Wie teile ich eine Liste?')[0], ['key' => 1, 'title' => 1])));
        $this->assertSame('mail', Guide::search($this->user, 'archivierte Mails')[0]['key']);
        $this->assertSame('vehicles', Guide::search($this->user, 'TÜV')[0]['key']);
        $this->assertSame([], Guide::search($this->user, 'Quantenphysik'));
        $this->assertSame([], Guide::search($this->user, 'wie ist das'));

        $this->actingAs($this->user);
        Volt::test('search-palette')->set('query', 'Liste teilen')->assertSee('Wie teile ich eine Liste?');
    }

    public function test_the_page_opens_cards_searches_and_offers_pdfs(): void
    {
        $this->actingAs($this->user);

        $this->get(route('guide.index', ['area' => 'tasks']))->assertOk()->assertSee('Müll rausbringen jeden Dienstag');
        Volt::test('guide.index')->assertDontSee('Müll rausbringen jeden Dienstag')->call('show', 'tasks')->assertSee('Müll rausbringen jeden Dienstag')
            ->set('search', 'geburtstag')->assertSee('Menschen')->set('search', 'xyzabc')->assertSee('Nichts gefunden')
            ->set('search', '')->set('short', true)->assertSee('Anmelden und auf den Startbildschirm legen');

        foreach ([[], ['short' => 1]] as $query) {
            $this->assertStringStartsWith('%PDF', (string) $this->get(route('guide.pdf', $query))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        }
    }

    public function test_the_question_mark_belongs_to_the_open_area_and_new_members_get_a_hint(): void
    {
        $this->actingAs($this->user);
        $this->get(route('shopping-list.index'))->assertOk()->assertSee('Hilfe zu diesem Bereich')->assertSee('Neu für dich: Einkaufsliste');
        $this->get(route('changelog'))->assertOk()->assertDontSee('Hilfe zu diesem Bereich');

        Guide::markSeen($this->user, 'shopping');
        $this->get(route('shopping-list.index'))->assertDontSee('Neu für dich');
        $this->get(route('pantry.index'))->assertSee('Neu für dich');

        // Who has been here for a long time is not greeted on every page.
        $this->user->forceFill(['created_at' => now()->subYear(), 'nav_preferences' => null])->save();
        $this->get(route('pantry.index'))->assertDontSee('Neu für dich');
    }

    public function test_the_card_opens_from_the_page_and_leads_to_related_areas(): void
    {
        $this->actingAs($this->user);
        Volt::test('guide.panel')->call('show')->assertSet('open', null)->call('show', 'mail')->assertSee('Wo sind archivierte Mails?')
            ->call('show', 'gibtsnicht')->assertSet('open', 'mail')->call('close')->assertDontSee('Wo sind archivierte Mails?')
            ->call('noHints');
        $this->assertFalse(Guide::hintsFor($this->user->refresh(), 'pantry'));
    }

    public function test_three_questions_put_the_menu_together(): void
    {
        $this->actingAs($this->user);
        Volt::test('guide.start')->call('choose', 'family')->call('toggleGoal', 'money')->call('toggleGoal', 'house')->call('toggleGoal', 'everyday')->assertSet('goals', ['house', 'everyday'])
            ->call('go', 3)->call('toggleService', 'mail')->call('go', 4)->assertSee('Wochenplan')->call('finish')->assertSet('step', 5)->assertSee('Postfach verbinden');

        $user = $this->user->refresh();
        $visible = array_values(array_diff(array_keys(Navigation::modules($user)), Navigation::preferences($user)['hidden']));
        $this->assertEqualsCanonicalizing(['dashboard', 'tasks', 'calendar', 'shopping', 'household', 'meal_plan', 'recipes', 'house', 'vehicles', 'mail'], $visible);
        $this->assertSame(['tasks', 'shopping'], Navigation::tabs($user));

        $steps = collect(Onboarding::steps($user))->keyBy('key');
        $this->assertTrue($steps['menu']['done']);
        $this->assertFalse($steps['mail']['done']);
        $this->assertArrayNotHasKey('bank', $steps->all());
        MailAccount::factory()->create(['user_id' => $user->id, 'household_id' => $this->household->id]);
        $this->assertTrue(collect(Onboarding::steps($user))->firstWhere('key', 'mail')['done']);

        // The menu can be opened up again; nothing was lost.
        Volt::test('guide.start')->assertSet('who', 'family')->call('showEverything');
        $this->assertSame([], Navigation::preferences($user->refresh())['hidden']);
    }

    public function test_examples_are_private_and_only_they_are_removed(): void
    {
        [$other] = [User::factory()->create()];
        $this->household->members()->create(['user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        $own = QuickCapture::task($this->user, $this->household->id, 'Eigene Aufgabe');
        $this->actingAs($this->user);

        $page = Volt::test('guide.index')->call('practise')->call('practise')->assertSee('Beispiele entfernen');
        $this->assertSame(1, Recipe::count());
        $this->assertSame(0, Item::query()->visibleTo($other)->where('title', 'like', 'Beispiel%')->count());
        $this->assertSame(0, Recipe::query()->visibleTo($other, $this->household->id)->count());
        $this->assertSame(0, MealPlan::query()->visibleTo($other, $this->household->id)->count());
        $this->assertNotSame('Beispielliste', ShoppingList::defaultFor($this->household->id)->name);

        // Somebody deleted one of them already.
        Recipe::sole()->delete();
        $page->call('endPractice')->assertSee('Beispiele anlegen');
        $this->assertSame([0, 0, 0], [PracticeRecord::count(), MealPlan::count(), ShoppingList::where('name', 'Beispielliste')->count()]);
        $this->assertSame(['Eigene Aufgabe'], Item::pluck('title')->all());
        $this->assertModelExists($own);
        $this->assertFalse(PracticeData::exists($this->user));
    }

    public function test_the_guide_in_the_app(): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['username' => $this->user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
        $this->getJson('/api/v1/guide', ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('data.cards.0.key', 'dashboard')->assertJsonCount(6, 'data.short');
        $this->assertTrue(ModuleCatalog::exists('mail'));
    }
}
