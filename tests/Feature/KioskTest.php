<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Contact;
use App\Models\Household;
use App\Models\Item;
use App\Models\Kid;
use App\Models\KioskImage;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\SmartHomeDashboard;
use App\Models\Trip;
use App\Models\User;
use App\Support\Kiosk\FamilyScreen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

class KioskTest extends TestCase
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

    public function test_the_kiosk_shows_open_shopping_items(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00'));
        [$user, $household] = $this->memberWithHousehold();
        ShoppingListEntry::create(['household_id' => $household->id, 'label' => 'Milch', 'checked' => false]);
        ShoppingListEntry::create(['household_id' => $household->id, 'label' => 'Erledigt', 'checked' => true]);
        $this->actingAs($user);

        Volt::test('kiosk.index')
            ->assertSee(__('Today'))
            ->assertSee('Milch')
            ->assertDontSee('Erledigt');
    }

    public function test_the_kiosk_route_requires_login(): void
    {
        $this->get(route('kiosk.index'))->assertRedirect(route('login'));
    }

    public function test_a_spoken_appointment_is_shown_first_and_then_added(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 09:00'));
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);

        $heard = FamilyScreen::hear($user, $household->id, 'Zahnarzt am Donnerstag um halb elf');
        $this->assertSame(['Zahnarzt', '2027-01-07', '10:30'], [$heard['title'], $heard['date'], $heard['time']]);
        $this->assertSame(0, Item::where('household_id', $household->id)->where('title', 'Zahnarzt')->count());

        $page = Volt::test('kiosk.index')->call('addEvent', 'Zahnarzt am Donnerstag um halb elf');
        $task = Item::where('household_id', $household->id)->where('title', 'Zahnarzt')->sole();
        $this->assertSame('2027-01-07', $task->propertyValue(Collection::tasksFor($household->id)->systemProperty('due')));
        $this->assertSame('10:30', $task->due_time);
        $page->set('view', 'week')->assertSeeInOrder(['Donnerstag', '10:30', 'Zahnarzt']);

        // Without a day nothing is guessed; the chosen one counts.
        $this->assertNull(FamilyScreen::addEvent($user, $household->id, 'Schuhe abholen'));
        $this->assertNotNull(FamilyScreen::addEvent($user, $household->id, 'Schuhe abholen', '2027-01-09'));

        $page->call('takeBack', ['kind' => 'item', 'ids' => [$task->id]]);
        $this->assertNull(Item::find($task->id));
        $page->call('takeBack', ['kind' => 'expense', 'ids' => [1]])->assertStatus(422);
    }

    public function test_spoken_shopping_goes_on_the_list_and_can_be_undone_and_ticked_off(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [$stranger] = $this->memberWithHousehold();
        $this->actingAs($user);
        ShoppingListEntry::create(['household_id' => $household->id, 'label' => 'Brot', 'checked' => false, 'shopping_list_id' => ShoppingList::defaultFor($household->id)->id]);

        $added = FamilyScreen::addShopping($user, $household->id, 'zwei Liter Milch Brot und Eier');
        $this->assertSame(['Brot', 'Eier', 'Milch'], ShoppingListEntry::orderBy('label')->pluck('label')->all());
        $this->assertSame('2 Liter', ShoppingListEntry::where('label', 'Milch')->sole()->quantity);

        // What was there before stays.
        $page = Volt::test('kiosk.index')->set('view', 'shopping')->assertSee('Milch')->call('takeBack', $added['undo']);
        $this->assertSame(['Brot'], ShoppingListEntry::pluck('label')->all());
        $id = ShoppingListEntry::sole()->id;
        $page->assertSeeHtml('Brot abhaken')->call('tick', $id)->assertDontSeeHtml('Brot abhaken');
        $this->assertTrue(ShoppingListEntry::sole()->checked);

        $this->actingAs($stranger);
        Volt::test('kiosk.index')->call('tick', $id)->assertNotFound();
    }

    public function test_chosen_information_appears_and_private_things_do_not(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 09:00'));
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        Contact::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'name' => 'Oma', 'birthday' => '1950-01-20', 'visibility' => Item::VISIBILITY_SHARED]);
        Contact::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'name' => 'Geheim', 'birthday' => '1980-01-21', 'visibility' => Item::VISIBILITY_PRIVATE]);
        Trip::factory()->create(['household_id' => $household->id, 'title' => 'Rom', 'starts_on' => '2027-01-14', 'ends_on' => '2027-01-20', 'visibility' => Item::VISIBILITY_SHARED]);

        Volt::test('kiosk.index')->assertDontSee('Oma')
            ->call('openSettings')->assertSet('settings.panels', ['weather', 'upcoming'])
            ->set('settings.panels', ['birthdays', 'trip', 'note'])->set('settings.note', 'Müll raus!')->set('settings.seconds', '30')->call('saveSettings')->assertHasNoErrors()
            ->assertSet('showSettings', false)->assertSee('Oma')->assertSee('wird 77')->assertSee('Noch 10 Tage bis Rom')->assertSee('Müll raus!')->assertDontSee('Geheim')
            ->assertSeeHtml('data-rotate="60"')
            ->set('settings.rotate', '15')->set('settings.rotation', ['home', 'shopping', 'board-999'])->call('saveSettings')->assertHasNoErrors()
            // A dashboard that is not there does not take a turn.
            ->assertSeeHtml('data-rotation="[&quot;home&quot;,&quot;shopping&quot;]"')->assertSeeHtml('data-rotate="15"')
            ->set('settings.rotation', ['../admin'])->call('saveSettings')->assertHasErrors('settings.rotation.0')->set('settings.rotation', ['home'])
            ->set('settings.seconds', 7)->call('saveSettings')->assertHasErrors('settings.seconds');

        $this->assertSame(30, FamilyScreen::settings(Household::find($household->id))['seconds']);
    }

    public function test_the_turn_of_the_year_and_birthdays_are_celebrated(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        Contact::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'name' => 'Anna Berg', 'birthday' => '1990-01-05', 'visibility' => Item::VISIBILITY_SHARED]);
        Contact::factory()->create(['household_id' => $household->id, 'created_by' => $user->id, 'name' => 'Geheim', 'birthday' => '1990-01-06', 'visibility' => Item::VISIBILITY_PRIVATE]);
        Kid::create(['household_id' => $household->id, 'name' => 'Mia', 'birth_date' => '2020-01-05']);

        foreach (['2026-12-31' => 'fireworks', '2027-01-01' => 'fireworks', '2027-01-02' => '', '2027-01-05' => 'birthday', '2027-01-06' => ''] as $day => $kind) {
            $this->travelTo(Carbon::parse($day.' 12:00'));
            Volt::test('kiosk.index')->assertSeeHtml('data-party="'.$kind.'"');
            $this->assertSame($kind, FamilyScreen::celebration($user, $household)['kind'] ?? '');
        }

        $this->travelTo(Carbon::parse('2027-01-05 12:00'));
        Volt::test('kiosk.index')->assertSee('Alles Gute zum Geburtstag, Anna Berg und Mia!');
        FamilyScreen::save($household, ['party' => false]);
        $this->assertNull(FamilyScreen::celebration($user, $household));
    }

    public function test_smart_home_dashboards_are_views_of_their_own_household(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        [, $otherHousehold] = $this->memberWithHousehold();
        $this->actingAs($user);
        $board = SmartHomeDashboard::factory()->create(['household_id' => $household->id, 'name' => 'Wohnzimmer', 'personal' => false]);
        $foreign = SmartHomeDashboard::factory()->create(['household_id' => $otherHousehold->id, 'name' => 'Fremd', 'personal' => false]);

        Volt::test('kiosk.index')->assertSee('Wohnzimmer')->assertDontSee('Fremd')
            ->set('view', 'board-'.$board->id)->assertSet('view', 'board-'.$board->id)
            ->set('view', 'board-'.$foreign->id)->assertSet('view', 'home');
    }

    public function test_photos_belong_to_the_household(): void
    {
        Storage::fake(KioskImage::DISK);
        [$user, $household] = $this->memberWithHousehold();
        [$stranger] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $id = $this->post('/api/v1/kiosk/images', ['file' => UploadedFile::fake()->image('meer.jpg', 3000, 1000)], $headers)->assertCreated()->json('data.id');
        $path = KioskImage::sole()->path;
        Storage::disk(KioskImage::DISK)->assertExists($path);
        $this->getJson('/api/v1/kiosk', $headers)->assertOk()->assertJsonPath('data.images', [$id]);
        $this->get("/api/v1/kiosk/images/{$id}", $headers)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->post('/api/v1/kiosk/images', ['file' => UploadedFile::fake()->create('text.pdf', 10)], $headers + ['Accept' => 'application/json'])->assertStatus(422);

        $strangerHeaders = $this->headersFor($stranger);
        $this->getJson("/api/v1/kiosk/images/{$id}", $strangerHeaders)->assertNotFound();
        $this->deleteJson("/api/v1/kiosk/images/{$id}", [], $strangerHeaders)->assertNotFound();
        $this->actingAs($stranger)->get(route('kiosk.image', $id))->assertNotFound();

        $this->deleteJson("/api/v1/kiosk/images/{$id}", [], $this->headersFor($user))->assertOk();
        Storage::disk(KioskImage::DISK)->assertMissing($path);
        $this->assertNotNull($household);
    }

    public function test_the_app_hears_adds_and_sets_up(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 09:00'));
        [$user] = $this->memberWithHousehold();
        $headers = $this->headersFor($user);

        $this->postJson('/api/v1/kiosk/hear', ['text' => 'Friseur morgen um 14 Uhr'], $headers)->assertOk()->assertJsonPath('data.title', 'Friseur')->assertJsonPath('data.date', '2027-01-05');
        $this->postJson('/api/v1/kiosk/events', ['text' => 'Friseur'], $headers)->assertStatus(422);
        $undo = $this->postJson('/api/v1/kiosk/events', ['text' => 'Friseur morgen um 14 Uhr'], $headers)->assertCreated()->json('data.undo');
        $this->getJson('/api/v1/kiosk', $headers)->assertOk()->assertJsonPath('data.week.0.title', 'Friseur')->assertJsonPath('data.week.0.day', 'Morgen')->assertJsonPath('data.extras.upcoming.0.time', '14:00');
        $this->postJson('/api/v1/kiosk/undo', $undo, $headers)->assertOk();
        $this->getJson('/api/v1/kiosk', $headers)->assertJsonPath('data.week', []);
        $this->postJson('/api/v1/kiosk/shopping', ['text' => 'Milch und Brot'], $headers)->assertCreated();
        $this->putJson('/api/v1/kiosk/settings', ['note' => 'Hallo', 'panels' => ['note']], $headers)->assertOk()->assertJsonPath('data.note', 'Hallo')->assertJsonPath('data.photos', true);
        $this->putJson('/api/v1/kiosk/settings', ['panels' => ['passwords']], $headers)->assertStatus(422);
    }
}
