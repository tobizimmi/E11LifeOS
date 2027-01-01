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
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeDashboard;
use App\Models\SmartHomeEntity;
use App\Models\Trip;
use App\Models\User;
use App\Support\Kiosk\FamilyScreen;
use App\Support\Kiosk\KioskLock;
use App\Support\Weather;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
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

        Volt::test('kiosk.index')->assertDontSee('Oma');
        Volt::test('kiosk.setup')->assertSet('settings.panels', ['weather', 'upcoming'])->assertSet('order', ['home', 'week', 'shopping', 'calm'])
            ->set('settings.panels', ['birthdays', 'trip', 'note'])->set('settings.note', 'Müll raus!')->set('settings.seconds', '30')
            ->call('move', 'shopping', -1)->assertSet('order', ['home', 'shopping', 'week', 'calm'])->set('chosen', ['home', 'shopping'])->set('stays.shopping', '120')
            ->set('settings.effect', 'slide')->set('settings.from', '7')->set('settings.until', '')->call('save')->assertHasNoErrors()->assertDispatched('kiosk-set-up')
            ->set('settings.effect', 'explode')->call('save')->assertHasErrors('settings.effect')->set('settings.effect', 'fade')
            ->set('stays.shopping', 7)->call('save')->assertHasErrors('settings.stays');

        Volt::test('kiosk.index')->assertSee('Oma')->assertSee('wird 77')->assertSee('Noch 10 Tage bis Rom')->assertSee('Müll raus!')->assertDontSee('Geheim')
            ->assertSeeHtml('data-turns="'.e('[{"key":"home","seconds":60},{"key":"shopping","seconds":120}]').'"')->assertSeeHtml('data-effect="slide"')->assertSeeHtml('data-hours="[7,null]"');

        // A dashboard that is not there does not take a turn; switched off, nothing does.
        FamilyScreen::save($household, ['rotation' => ['board-999', 'week']]);
        $this->assertSame([['key' => 'week', 'seconds' => 60]], FamilyScreen::turns(FamilyScreen::settings($household->refresh()), FamilyScreen::views(collect())));
        Volt::test('kiosk.setup')->set('turns', false)->call('save')->assertHasNoErrors();
        $this->assertSame([], FamilyScreen::turns(FamilyScreen::settings($household->refresh()), FamilyScreen::views(collect())));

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
        $this->putJson('/api/v1/kiosk/settings', ['stays' => ['home' => 15], 'rotation' => ['week', 'home']], $headers)->assertOk()->assertJsonPath('data.stays.home', 15)->assertJsonPath('data.note', 'Hallo');
        $this->putJson('/api/v1/kiosk/settings', ['stays' => ['admin' => 15]], $headers)->assertStatus(422);
        $this->putJson('/api/v1/kiosk/settings', ['panels' => ['passwords']], $headers)->assertStatus(422);
    }

    public function test_the_weather_outside_moves_the_screen_and_an_old_one_is_forgotten(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 12:00'));
        Http::fake(['api.open-meteo.com/*' => Http::sequence()
            ->push(['current' => ['weather_code' => 63, 'temperature_2m' => 4.4, 'is_day' => 1]])->push(['current' => ['weather_code' => 0, 'temperature_2m' => -3, 'is_day' => 0]])->whenEmpty(Http::response('', 503))]);
        [$user, $household] = $this->memberWithHousehold();
        $this->assertNull(FamilyScreen::sky($user));
        Http::assertNothingSent();

        $user->forceFill(['weather_latitude' => 48.1, 'weather_longitude' => 11.5])->save();
        FamilyScreen::save($household, ['panels' => []]);
        FamilyScreen::sky($user);
        $sky = FamilyScreen::sky($user);
        $this->assertSame(['rain', 4], [$sky['kind'], $sky['temperature']]);
        Http::assertSentCount(1);

        $this->actingAs($user);
        Volt::test('kiosk.index')->assertSeeHtml('data-sky="'.e('["rain",1]').'"')->set('view', 'calm')->assertSee('4°');
        FamilyScreen::save($household, ['sky' => false]);
        Volt::test('kiosk.index')->assertSeeHtml('data-sky=""');

        $this->travel(20)->minutes();
        FamilyScreen::sky($user);
        $this->assertSame('stars', FamilyScreen::sky($user)['kind']);
        // The service is away: after two hours nobody knows any more what it is like outside.
        $this->travel(3)->hours();
        $this->assertNull(FamilyScreen::sky($user));
    }

    public function test_the_dark_hours_are_planned_by_day_or_for_several_at_once(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $this->actingAs($user);
        Volt::test('kiosk.index')->assertSeeHtml('data-night=""');

        Volt::test('kiosk.setup')->set('settings.night', 'weekend')->assertSee('Montag bis Freitag')
            ->set('nights.1', ['from' => '21:30', 'until' => '06:15'])->set('nights.6', ['from' => '23:45', 'until' => '09:00'])->call('save')->assertHasNoErrors();
        $nights = FamilyScreen::settings($household->refresh())['nights'];
        $this->assertSame(['21:30', '21:30', '23:45', '09:00'], [$nights[1]['from'], $nights[5]['from'], $nights[7]['from'], $nights[7]['until']]);
        Volt::test('kiosk.index')->assertSeeHtml('data-night="'.e(json_encode($nights)).'"');

        Volt::test('kiosk.setup')->set('settings.night', 'daily')->assertSee('Mittwoch')->set('nights.3.from', '20:00')->call('save')->assertHasNoErrors();
        $this->assertSame(['21:30', '20:00'], [FamilyScreen::settings($household->refresh())['nights'][2]['from'], FamilyScreen::settings($household)['nights'][3]['from']]);
        Volt::test('kiosk.setup')->set('nights.3.from', '')->call('save')->assertHasErrors('settings.nights');
    }

    public function test_every_weather_code_has_its_scene(): void
    {
        $kinds = fn (array $codes): array => array_values(array_unique(array_map(fn (int $code): string => Weather::scene($code, true)['kind'], $codes)));

        $this->assertSame(['sun'], $kinds([0, 1]));
        $this->assertSame(['clouds'], $kinds([2, 3]));
        $this->assertSame(['fog'], $kinds([45, 48]));
        $this->assertSame(['rain'], $kinds([51, 57, 61, 65, 67, 80, 82]));
        $this->assertSame(['snow'], $kinds([71, 73, 75, 77, 85, 86]));
        $this->assertSame(['storm'], $kinds([95, 96, 99]));
    }

    public function test_a_locked_screen_shows_everything_and_lets_nobody_out_without_the_code(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        ShoppingListEntry::create(['household_id' => $household->id, 'label' => 'Milch', 'checked' => false]);
        $this->actingAs($user);
        Volt::test('kiosk.setup')->set('code', '12')->call('save')->assertHasErrors('code')->set('code', '2468')->call('save')->assertHasNoErrors();
        // Other settings keep the code, and it is never given out.
        FamilyScreen::save($household, ['note' => 'Hallo']);
        $this->assertTrue(KioskLock::takesCode($household->refresh(), '2468'));
        $this->assertArrayNotHasKey('code', FamilyScreen::settings($household));

        $this->get(route('kiosk.index'))->assertOk()->assertSee('data-locked="0"', false);
        $this->postJson(route('kiosk.lock'))->assertOk()->assertCookie(KioskLock::cookieName(), (string) $user->id);
        $this->withCredentials()->withCookie(KioskLock::cookieName(), (string) $user->id);

        $page = $this->get(route('kiosk.index'))->assertOk()->assertSee('data-locked="1"', false)->assertSee('Milch')->getContent();
        foreach (['dashboard', 'profile', 'notes.index'] as $name) {
            if (Route::has($name)) {
                $this->get(route($name))->assertRedirect(route('kiosk.index'));
            }
        }
        $this->post(route('vault.lock'))->assertStatus(423);
        $this->assertAuthenticated();

        preg_match('/wire:snapshot="([^"]+)"[^>]*wire:poll/', $page, $found) || preg_match('/wire:snapshot="([^"]+)"/', $page, $found);
        $send = fn (array $updates, array $calls) => $this->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), ['components' => [['snapshot' => html_entity_decode($found[1], ENT_QUOTES), 'updates' => $updates, 'calls' => $calls]]]);
        $send(['view' => 'week'], [])->assertOk();
        $send(['showSettings' => true], [])->assertStatus(423);
        $send([], [['method' => 'addShopping', 'params' => ['Bier'], 'path' => '']])->assertStatus(423);
        $this->assertSame(1, ShoppingListEntry::count());

        $this->postJson(route('kiosk.unlock'), [])->assertStatus(422);
        foreach (range(1, 5) as $attempt) {
            $this->postJson(route('kiosk.unlock'), ['code' => '0000'])->assertStatus(422);
        }
        // Children tried too often; the password is counted apart.
        $this->postJson(route('kiosk.unlock'), ['code' => '2468'])->assertStatus(429);
        $this->postJson(route('kiosk.unlock'), ['password' => 'password'])->assertOk()->assertCookieExpired(KioskLock::cookieName());
        $this->travel(6)->minutes();
        $this->postJson(route('kiosk.unlock'), ['code' => '2468'])->assertOk();

        // The lock of one member does not hold another who signs in here.
        [$other] = $this->memberWithHousehold();
        $this->actingAs($other)->get(route('dashboard'))->assertOk();
    }

    public function test_the_smart_home_tells_whether_somebody_is_there(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 12:00'));
        [$user, $household] = $this->memberWithHousehold();
        [, $foreign] = $this->memberWithHousehold();
        $this->actingAs($user);
        $connect = fn ($home) => SmartHomeConnection::create(['household_id' => $home->id, 'type' => 'homeassistant', 'name' => 'Zuhause', 'url' => 'http://ha.test', 'token' => 'x', 'last_contact_at' => now()]);
        $connection = $connect($household);
        $make = fn (SmartHomeConnection $at, string $id, string $state, ?string $class = null) => SmartHomeEntity::create(['household_id' => $at->household_id, 'smart_home_connection_id' => $at->id, 'entity_id' => $id, 'name' => $id, 'state' => $state, 'ha_attributes' => ['device_class' => $class], 'state_changed_at' => now()->subHour()]);
        $motion = $make($connection, 'binary_sensor.flur', 'off', 'motion');
        $door = $make($connection, 'lock.haustuer', 'locked');
        $make($connection, 'light.kueche', 'on');
        $stranger = $make($connect($foreign), 'lock.fremd', 'unlocked');
        $there = fn (): bool => $this->getJson(route('kiosk.presence'))->assertOk()->json('there');

        $this->assertTrue($there());
        // A choice from before there were groups stays as it was: one of them is enough.
        $household->update(['kiosk' => ['wake' => [$motion->id, $door->id, $stranger->id], 'hold' => 5]]);
        Volt::test('kiosk.setup')->assertSee('lock.haustuer')->assertSee('light.kueche')->assertDontSee('lock.fremd')->assertCount('groups', 3)
            ->set('settings.awake', '7')->call('save')->assertHasErrors('settings.awake')->set('settings.awake', '20')->call('save')->assertHasNoErrors();
        // The unlocked door of another household says nothing.
        $this->assertFalse($there());

        $door->update(['state' => 'unlocked']);
        $this->assertTrue($there());
        $door->update(['state' => 'locked', 'state_changed_at' => now()]);
        $this->assertTrue($there());
        $this->travel(6)->minutes();
        $this->assertFalse($there());

        // A lock that comes as a plain binary sensor and says "on" when it is locked; a row without a device is left out.
        $plain = $make($connection, 'binary_sensor.schloss', 'on');
        $light = SmartHomeEntity::where('entity_id', 'light.kueche')->sole();
        Volt::test('kiosk.setup')->set('groups', [])->call('addGroup')->set('groups.0.0', ['id' => (string) $plain->id, 'on' => 'off'])->call('addRule', 0)->call('addGroup')->call('save')->assertHasNoErrors();
        $this->assertSame([[['id' => $plain->id, 'on' => false]]], FamilyScreen::settings($household->refresh())['wake_groups']);
        $this->assertFalse($there());
        $plain->update(['state' => 'off']);
        $this->assertTrue($there());

        // All of a group, and one group is enough.
        $rules = fn (array ...$groups) => FamilyScreen::save($household->refresh(), ['wake_groups' => array_map(fn (array $group): array => array_map(fn (SmartHomeEntity $entity): array => ['id' => $entity->id, 'on' => true], $group), $groups)]);
        $rules([$light, $door]);
        $this->assertFalse($there());
        $rules([$light, $door], [$light]);
        $this->assertTrue($there());
        $rules([$light, $door]);
        $door->update(['state' => 'unlocked']);
        $this->assertTrue($there());
        // The light went off two minutes ago, the door was opened only after that: never both together.
        $light->update(['state' => 'off', 'state_changed_at' => now()->subMinutes(2)]);
        $this->assertTrue($there());
        $door->update(['state_changed_at' => now()->subMinute()]);
        $this->assertFalse($there());
        $door->update(['state' => 'locked', 'state_changed_at' => now()->subHour()]);
        $rules([$motion], [$door]);

        // Nothing known: better on than dark for ever.
        $motion->update(['state' => 'unavailable']);
        $door->update(['state' => 'unavailable']);
        $this->assertTrue($there());
        $motion->update(['state' => 'off']);
        $this->assertFalse($there());
        $this->travel(40)->minutes();
        $this->assertTrue($there());
    }

    public function test_the_app_asks_who_is_there_and_opens_its_lock(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $connection = SmartHomeConnection::create(['household_id' => $household->id, 'type' => 'homeassistant', 'name' => 'Zuhause', 'url' => 'http://ha.test', 'token' => 'x', 'last_contact_at' => now()]);
        $door = SmartHomeEntity::create(['household_id' => $household->id, 'smart_home_connection_id' => $connection->id, 'entity_id' => 'lock.haustuer', 'name' => 'Haustür', 'state' => 'locked', 'state_changed_at' => now()->subHour()]);
        $headers = $this->headersFor($user);

        $this->getJson('/api/v1/kiosk', $headers)->assertOk()->assertJsonPath('data.presence', ['steered' => false, 'there' => true])->assertJsonPath('data.has_code', false)->assertJsonPath('data.choices.devices.0.devices.0.id', $door->id);
        $this->putJson('/api/v1/kiosk/settings', ['wake_groups' => [[['id' => $door->id, 'on' => true]]]], $headers)->assertOk();
        $this->getJson('/api/v1/kiosk/presence', $headers)->assertOk()->assertJsonPath('data', ['steered' => true, 'there' => false]);
        $door->update(['state' => 'unlocked']);
        $this->getJson('/api/v1/kiosk/presence', $headers)->assertJsonPath('data.there', true);

        $this->putJson('/api/v1/kiosk/code', ['code' => '12'], $headers)->assertStatus(422);
        $this->putJson('/api/v1/kiosk/code', ['code' => '2468'], $headers)->assertOk();
        $this->assertStringNotContainsString('2468', $this->getJson('/api/v1/kiosk', $headers)->assertJsonPath('data.has_code', true)->getContent());
        $this->postJson('/api/v1/kiosk/unlock', ['code' => '1111'], $headers)->assertStatus(422);
        $this->postJson('/api/v1/kiosk/unlock', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/kiosk/unlock', ['code' => '2468'], $headers)->assertOk();
        $this->postJson('/api/v1/kiosk/unlock', ['password' => 'password'], $headers)->assertOk();
        foreach (range(1, 5) as $ignored) {
            $this->postJson('/api/v1/kiosk/unlock', ['code' => '1111'], $headers)->assertStatus(422);
        }
        $this->postJson('/api/v1/kiosk/unlock', ['code' => '2468'], $headers)->assertStatus(429);
        $this->putJson('/api/v1/kiosk/code', ['code' => null], $headers)->assertOk()->assertJsonPath('data.has_code', false);
    }
}
