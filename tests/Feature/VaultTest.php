<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Item;
use App\Models\SmartHomeEntity;
use App\Models\Transaction;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\VaultSetupCode;
use App\Support\AppSettings;
use App\Support\InAppNotifications;
use App\Support\Search\EntrySearch;
use App\Support\Search\SearchTerm;
use App\Support\Security\Vault;
use App\Support\SmartHome\EntityControl;
use App\Support\WebPush;
use App\Support\WeeklyDigest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Mockery\MockInterface;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\Concerns\SignsAsDevice;
use Tests\TestCase;

class VaultTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase, SignsAsDevice;

    /**
     * A member with protected areas; signed in, but on a device nobody approved.
     */
    private function member(): User
    {
        [$user] = $this->memberWithHousehold();
        $user->forceFill(['vault_enabled_at' => now()])->save();
        $this->actingAs($user);

        return $user;
    }

    private function approveThisDevice(User $user): TrustedDevice
    {
        $device = TrustedDevice::create(['user_id' => $user->id, 'name' => 'iPhone', 'token' => hash('sha256', 'secret'), 'public_key' => $this->newDeviceKey(), 'approved_at' => now(), 'last_used_at' => now()]);
        $this->withCredentials()->withCookie(Vault::cookieName(), 'secret');
        $this->provenAs($device);

        return $device;
    }

    private function confirmed(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    }

    public function test_nothing_changes_for_members_who_did_not_switch_it_on(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        $this->get(route('finance.index'))->assertOk();
        $this->get(route('smart-home.index'))->assertOk();
    }

    public function test_an_unknown_device_opens_nothing_even_with_the_password(): void
    {
        $this->member();
        $this->confirmed();

        foreach (['finance.index', 'finance-overview.index', 'portfolio.index', 'health.index', 'emergency.index', 'documents.index', 'drives.index', 'smart-home.index', 'automations.index', 'profile.export'] as $route) {
            $this->get(route($route))->assertRedirect(route('vault.unlock'));
        }

        foreach (['dashboard', 'tasks.index', 'shopping-list.index', 'recipes.index', 'calendar.index', 'profile', 'vault.unlock'] as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    public function test_the_lock_page_brings_the_script_its_buttons_need(): void
    {
        $this->member();

        // No Livewire component on it, so without help Alpine would be missing.
        $this->get(route('vault.unlock'))->assertOk()->assertSee('/livewire/livewire', false);
    }

    public function test_an_approved_device_needs_face_id_every_15_minutes_but_not_for_the_smart_home(): void
    {
        $user = $this->member();
        $this->approveThisDevice($user);

        $this->get(route('smart-home.index'))->assertOk();
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));

        $this->postJson(route('vault.confirm'), ['password' => 'wrong'])->assertStatus(422);
        $this->postJson(route('vault.confirm'), ['password' => 'password'] + $this->proof())->assertOk()->assertJson(['confirmed' => true, 'trusted' => true]);
        $this->assertStringContainsString('no-store', (string) $this->get(route('finance.index'))->assertOk()->headers->get('Cache-Control'));
        $this->get(route('health.index'))->assertOk();

        $this->travel(16)->minutes();
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));
    }

    public function test_the_cookie_of_another_member_or_a_waiting_device_is_worth_nothing(): void
    {
        $user = $this->member();
        $device = $this->approveThisDevice($user);
        $this->confirmed();
        $this->get(route('finance.index'))->assertOk();

        $device->update(['approved_at' => null]);
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));

        $device->update(['approved_at' => now(), 'user_id' => User::factory()->create()->id]);
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));
    }

    public function test_every_page_of_the_areas_is_covered(): void
    {
        $areas = [
            'finance', 'finances', 'financing', 'insurances', 'net-worth', 'contracts', 'cashflow', 'wealth-plan', 'retirement', 'tax-return', 'portfolio', 'health', 'emergency', 'documents',
            'paperless', 'drives', 'smart-home', 'automations', 'provision', 'finance-overview', 'finance-reports', 'budgets', 'transactions', 'banking', 'portfolios', 'portfolio-overview',
            'portfolio-reports', 'portfolio-import', 'portfolio-settings', 'portfolio-instagram', 'positions', 'watchlist', 'recommendations', 'strategy', 'quotes', 'securities', 'savings-plans', 'transactions-portfolio', 'alerts',
        ];
        $open = [];

        foreach (Route::getRoutes() as $route) {
            $isApi = str_starts_with($route->uri(), 'api/v1/');
            $segment = explode('/', Str::after($route->uri(), 'api/v1/'))[0];
            $signedIn = array_intersect(['auth', 'auth.token'], $route->gatherMiddleware()) !== [];

            // "quotes" are share prices in the app and offers of craftsmen in the browser.
            if ($signedIn && in_array($segment, $areas, true) && ! ($segment === 'quotes' && ! $isApi) && Vault::areaOf($route->getName()) === null) {
                $open[] = $route->uri();
            }
        }

        // The bank sends the browser back here; the page only stores the connection and leads on.
        $this->assertSame(['portfolio/banking/link/callback'], $open);
    }

    public function test_a_page_left_open_stops_working_when_the_time_is_up(): void
    {
        $user = $this->member();
        $this->approveThisDevice($user);
        $this->confirmed();
        $html = (string) $this->get(route('net-worth.index'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);
        $snapshot = collect($found[1])->map(fn (string $text): string => html_entity_decode($text))->first(fn (string $text): bool => data_get(json_decode($text, true), 'memo.name') === 'net-worth.index');
        $this->assertNotNull($snapshot);
        $call = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]], '_token' => csrf_token()];

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), $call)->assertOk();
        $this->travel(16)->minutes();
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), $call)->assertStatus(423);
        // Leaving the header out does not help.
        $this->flushHeaders()->postJson(app('livewire')->getUpdateUri(), $call)->assertStatus(423);
    }

    public function test_a_new_device_waits_until_an_approved_one_allows_it(): void
    {
        $user = $this->member();
        $this->postJson(route('vault.device'), ['name' => 'iPad', 'key' => $this->newDeviceKey()])->assertStatus(423);
        $key = $this->newDeviceKey();
        $this->confirmed();
        $response = $this->postJson(route('vault.device'), ['name' => 'iPad', 'key' => $key])->assertOk()->assertJson(['trusted' => false]);
        $device = TrustedDevice::where('user_id', $user->id)->sole();
        $this->assertSame([$device->code, 4], [$response->json('code'), strlen((string) $device->code)]);
        $new = $response->getCookie(Vault::cookieName())?->getValue();
        $this->assertSame(hash('sha256', (string) $new), $device->token);

        // The waiting device cannot allow itself.
        $this->withCredentials()->withCookie(Vault::cookieName(), (string) $new);
        $this->get(route('profile'))->assertOk();
        Livewire::withCookie(Vault::cookieName(), (string) $new);
        Volt::test('profile.vault-form')->call('approve', $device->id);
        $this->assertNull($device->fresh()?->approved_at);

        Vault::approve($user, $device);
        $this->getJson(route('vault.state'))->assertJson(['trusted' => false, 'provable' => true, 'code' => null]);
        $this->postJson(route('vault.prove'), $this->proof())->assertOk()->assertJson(['trusted' => true]);
        $this->get(route('finance.index'))->assertOk();
    }

    public function test_the_phone_in_use_is_first_among_the_sign_ins_of_the_app(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        ApiToken::issue($user, 'Benutztes iPhone');
        ApiToken::issue($user, 'Altes iPhone');
        ApiToken::where('name', 'Benutztes iPhone')->update(['last_used_at' => now()]);
        ApiToken::where('name', 'Altes iPhone')->update(['last_used_at' => now()->subDays(2)]);

        Volt::test('profile.vault-form')->assertSeeInOrder(['Benutztes iPhone', 'Altes iPhone', 'zuletzt genutzt vor 2 Tagen']);
    }

    public function test_a_request_nobody_answers_is_void_after_15_minutes(): void
    {
        $user = $this->member();
        $device = Vault::register($user, 'iPad', approved: false, publicKey: $this->newDeviceKey());
        $this->travel(16)->minutes();

        $this->assertThrows(fn () => Vault::approve($user, $device->fresh() ?? $device));
        $this->assertNull($device->fresh()?->approved_at);
    }

    public function test_an_emergency_code_approves_a_device_once(): void
    {
        $user = $this->member();
        $codes = Vault::newCodes($user);
        $this->assertCount(Vault::CODES, $codes);
        $this->confirmed();

        $this->postJson(route('vault.code'), ['code' => 'AAAAA-AAAAA-AAAAA', 'key' => $this->newDeviceKey()])->assertStatus(422);
        $this->postJson(route('vault.code'), ['code' => $codes[0]])->assertStatus(422);
        $this->postJson(route('vault.code'), ['code' => mb_strtolower($codes[0]), 'key' => $this->newDeviceKey()])->assertOk()->assertJson(['trusted' => true]);
        $this->assertCount(Vault::CODES - 1, $user->fresh()?->vault_codes ?? []);
        $this->assertFalse(Vault::useCode($user, $codes[0]));
    }

    public function test_guessing_emergency_codes_is_blocked(): void
    {
        $user = $this->member();
        $codes = Vault::newCodes($user);
        $this->confirmed();
        foreach (range(1, 5) as $try) {
            RateLimiter::hit('vault-code:'.$user->id, 900);
        }

        $this->postJson(route('vault.code'), ['code' => $codes[0], 'key' => $this->newDeviceKey()])->assertStatus(429);
    }

    public function test_switching_on_needs_the_password_and_stored_codes(): void
    {
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);

        Volt::test('profile.vault-form')->call('setUp')->assertSet('codes', []);
        $this->assertNull($user->fresh()?->vault_codes);

        session(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $form = Volt::test('profile.vault-form')->call('setUp');
        $this->assertCount(Vault::CODES, $form->get('codes'));
        $form->call('activate', $this->newDeviceKey())->assertHasErrors('saved');
        $this->assertFalse(Vault::on($user->fresh()));

        $form->set('saved', true)->call('activate', $this->newDeviceKey())->assertHasNoErrors();
        $this->assertTrue(Vault::on($user->fresh()));
        $this->assertSame(1, TrustedDevice::where('user_id', $user->id)->approved()->count());
    }

    public function test_when_required_nobody_gets_in_before_setting_it_up(): void
    {
        config(['security.require_vault' => true]);
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        $this->confirmed();

        foreach (['finance.index', 'health.index', 'smart-home.index', 'documents.index'] as $route) {
            $this->get(route($route))->assertRedirect(route('vault.unlock'));
        }

        $this->get(route('vault.unlock'))->assertOk()->assertSee('Jetzt einrichten');
        $this->get(route('tasks.index'))->assertOk();
        $this->postJson(route('vault.device'), ['key' => $this->newDeviceKey()])->assertStatus(423);

        $plain = ApiToken::issue($user, 'iPhone');
        ApiToken::where('user_id', $user->id)->update(['trusted_at' => now()]);
        $this->withToken($plain)->getJson('/api/v1/net-worth')->assertStatus(403)->assertJson(['device_not_trusted' => true]);
    }

    public function test_when_required_it_cannot_be_switched_off(): void
    {
        config(['security.require_vault' => true]);
        $user = $this->member();
        TrustedDevice::create(['user_id' => $user->id, 'name' => 'Mac', 'token' => hash('sha256', 'secret'), 'public_key' => $this->newDeviceKey(), 'approved_at' => now()]);
        session(['vault.proven_device' => TrustedDevice::sole()->id]);
        Livewire::withCookie(Vault::cookieName(), 'secret');
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);

        // New codes prove that this device may change things; only the duty stands in the way.
        $form = Volt::test('profile.vault-form')->assertDontSee('Ausschalten')->call('renewCodes');
        $this->assertCount(Vault::CODES, $form->get('codes'));
        $form->call('switchOff');
        $this->assertTrue(Vault::isSetUp($user->fresh() ?? $user));
    }

    public function test_the_first_setup_needs_the_code_from_the_mail(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();
        [$user] = $this->memberWithHousehold();
        $this->actingAs($user);
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);

        $form = Volt::test('profile.vault-form')->call('setUp')->assertSet('codes', []);
        $sent = null;
        Notification::assertSentOnDemand(VaultSetupCode::class, function (VaultSetupCode $notification, array $channels, object $to) use (&$sent, $user): bool {
            $sent = $notification->code;

            return $to->routes['mail'] === $user->email;
        });

        // Not without the code, even when the codes were made some other way.
        Vault::newCodes($user);
        $form->set('saved', true)->call('activate', $this->newDeviceKey());
        $this->assertFalse(Vault::isSetUp($user->fresh() ?? $user));

        $form->set('mailCode', '000000x')->call('checkMailCode')->assertHasErrors('mailCode')->assertSet('codes', []);
        $form->set('mailCode', (string) $sent)->call('checkMailCode')->assertHasNoErrors();
        $this->assertCount(Vault::CODES, $form->get('codes'));
        $form->set('saved', true)->call('activate', $this->newDeviceKey())->assertHasNoErrors();
        $this->assertTrue(Vault::isSetUp($user->fresh() ?? $user));
    }

    public function test_a_code_handed_out_by_an_administrator_works_once_even_after_asking_for_a_mail(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();
        [$member] = $this->memberWithHousehold();
        $code = Vault::newHandCode($member);
        $this->actingAs($member);
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);

        Volt::test('profile.vault-form')->call('setUp')->set('mailCode', $code)->call('checkMailCode')->assertHasNoErrors()->assertCount('codes', Vault::CODES);
        $this->assertFalse(Vault::checkMailCode($member, $code));
    }

    public function test_the_code_goes_to_the_old_address_when_it_was_just_changed(): void
    {
        [$user] = $this->memberWithHousehold();
        $before = $user->email;
        $user->update(['email' => 'thief@example.com']);
        $user->update(['email' => 'thief2@example.com']);

        $this->assertSame($before, Vault::mailAddress($user));
        $this->travel(31)->days();
        $this->assertSame('thief2@example.com', Vault::mailAddress($user));
    }

    public function test_an_administrator_cannot_lift_the_duty_with_the_password_alone(): void
    {
        config(['security.require_vault' => true, 'mail.default' => 'smtp']);
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);

        Volt::test('admin.settings')->set('form.require_vault', '0')->call('save')->assertHasNoErrors();
        $this->assertArrayNotHasKey('require_vault', array_filter(AppSettings::stored()));
        Volt::test('admin.settings')->set('form.mail_host', 'evil.example.com')->call('save');
        $this->assertArrayNotHasKey('mail_host', array_filter(AppSettings::stored()));
        Volt::test('admin.settings')->set('form.log_days', '200')->call('save');
        $this->assertSame('200', AppSettings::stored()['log_days'] ?? null);
    }

    public function test_the_protection_cannot_be_switched_off_from_an_unknown_device(): void
    {
        $user = $this->member();
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);

        Volt::test('profile.vault-form')->call('switchOff')->call('renewCodes')->assertSet('codes', []);
        $this->assertTrue(Vault::on($user->fresh()));
    }

    public function test_search_bell_and_calendar_say_nothing_about_closed_areas(): void
    {
        $user = $this->member();
        $household = $user->currentHousehold();
        Transaction::factory()->create(['user_id' => $user->id, 'household_id' => $household?->id, 'counterparty' => 'Geheimfirma']);
        $note = InAppNotifications::record($user, 'Kontostand 12.345 €', 'Gehalt ist da', route('finance.index'));

        $this->get(route('dashboard'))->assertOk();
        $this->assertSame([], collect((new EntrySearch($user, (int) $household?->id, SearchTerm::parse('Geheimfirma')))->all(5))->flatten(1)->all());
        $this->assertSame(['title' => '🔒 Etwas in deinen Finanzen', 'body' => ''], InAppNotifications::shown($user, $note));
        $this->assertSame('Zahnarzt', Vault::mask($user, [['title' => 'Zahnarzt', 'url' => route('tasks.index')]])[0]['title']);
        $this->assertSame('🔒 Etwas in Gesundheit oder Notfallordner', Vault::mask($user, [['title' => 'Impfung', 'url' => route('health.index')]])[0]['title']);
    }

    public function test_push_and_digest_keep_money_and_health_to_themselves_but_not_alarms_of_the_house(): void
    {
        $user = $this->member();
        $this->assertTrue(Vault::withholds($user, route('health.index')));
        $this->assertTrue(Vault::withholds($user, route('portfolio.index')));
        $this->assertFalse(Vault::withholds($user, route('smart-home.index')));
        $this->assertFalse(Vault::withholds($user, route('tasks.index')));

        app(WebPush::class)->send($user, 'Kontostand 12.345 €', 'Gehalt ist da', route('finance.index'));
        $this->assertSame('Kontostand 12.345 €', $user->notifications()->sole()->data['title']);
        $this->assertNotContains(route('finance.index'), array_column(WeeklyDigest::for($user)['sections'], 'url'));
    }

    public function test_locks_need_face_id_but_lights_do_not(): void
    {
        $user = $this->member();
        $this->approveThisDevice($user);
        $this->get(route('dashboard'))->assertOk();

        $entity = fn (string $id, array $attributes = []): SmartHomeEntity => (new SmartHomeEntity)->forceFill(['entity_id' => $id, 'ha_attributes' => $attributes]);
        $this->assertTrue(EntityControl::guardsHouse($entity('lock.front')));
        $this->assertTrue(EntityControl::guardsHouse($entity('cover.garage', ['device_class' => 'garage'])));
        $this->assertFalse(EntityControl::guardsHouse($entity('cover.blind', ['device_class' => 'blind'])));
        $this->assertFalse(EntityControl::guardsHouse($entity('light.kitchen')));
        $this->assertThrows(fn () => Vault::demand($user));
    }

    public function test_the_app_needs_approval_and_a_confirmation_too(): void
    {
        [$user] = $this->memberWithHousehold();
        $user->forceFill(['vault_enabled_at' => now()])->save();
        $plain = ApiToken::issue($user, 'iPhone');
        $token = ApiToken::where('user_id', $user->id)->sole();
        $this->withToken($plain);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.vault', ['on' => true, 'trusted' => false, 'set_up' => true, 'password' => true]);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $this->getJson('/api/v1/net-worth')->assertStatus(403)->assertJson(['device_not_trusted' => true]);
        $this->getJson('/api/v1/smart-home')->assertStatus(403);
        $this->getJson('/api/v1/tasks')->assertOk();

        $token->forceFill(['trusted_at' => now()])->save();
        $this->getJson('/api/v1/net-worth')->assertOk();
        $key = $this->postJson('/api/v1/auth/unlock-key')->assertCreated()->json('data.key');

        $this->travel(16)->minutes();
        $this->getJson('/api/v1/net-worth')->assertStatus(423)->assertJson(['confirmation_required' => true]);
        $this->getJson('/api/v1/smart-home')->assertOk();
        $this->postJson('/api/v1/auth/unlock', ['key' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/unlock', ['key' => $key])->assertOk();
        $this->getJson('/api/v1/net-worth')->assertOk();
    }

    /**
     * A member on an approved device whose areas open only with a passkey.
     */
    private function memberWithPasskeyOnly(): User
    {
        $user = $this->member();
        $this->approveThisDevice($user);
        Passkey::factory()->create(['authenticatable_id' => $user->id]);
        $user->forceFill(['vault_passkey_only' => true])->save();

        return $user;
    }

    private function openWithPasskey(User $user): void
    {
        $this->mock(FindPasskeyToAuthenticateAction::class, fn (MockInterface $mock) => $mock->shouldReceive('execute')->andReturn($user->passkeys()->first()));
        $this->withSession(['passkey-authentication-options' => '{}'])->postJson(route('vault.confirm'), ['credential' => '{}'] + $this->proof())->assertOk()->assertJson(['confirmed' => true]);
    }

    public function test_with_passkeys_only_the_password_opens_nothing(): void
    {
        $user = $this->memberWithPasskeyOnly();

        $this->postJson(route('vault.confirm'), ['password' => 'password'])->assertStatus(422);
        $this->postJson(route('vault.device'), ['key' => 'any'])->assertStatus(423);
        // The page that asks for the password elsewhere is no way around it either.
        Volt::test('pages.auth.confirm-password')->set('password', 'password')->call('confirmPassword')->assertHasNoErrors();
        $this->confirmed()->get(route('finance.index'))->assertRedirect(route('vault.unlock'));
        $this->get(route('vault.unlock'))->assertOk()->assertDontSee('vault-password', false)->assertSee('vault-rescue-code', false);

        $this->openWithPasskey($user);
        $this->get(route('finance.index'))->assertOk();

        $this->travel(16)->minutes();
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));
    }

    public function test_with_passkeys_only_a_new_passkey_needs_an_old_one_and_the_last_one_stays(): void
    {
        $user = $this->memberWithPasskeyOnly();
        $passkey = $user->passkeys()->sole();

        Volt::test('profile.passkeys-form')->set('name', 'Dieb')->set('password', 'password')->call('prepare')->assertReturned('');
        $this->assertNull(session('passkey-registration-options'));
        session(['passkey-registration-options' => '{}']);
        Volt::test('profile.passkeys-form')->set('name', 'Dieb')->call('store', '{}')->assertHasNoErrors();
        Volt::test('profile.passkeys-form')->call('remove', $passkey->id)->assertHasNoErrors();
        Volt::test('profile.vault-form')->call('togglePasskeyOnly');
        $this->assertSame(1, $user->passkeys()->count());
        $this->assertTrue($user->refresh()->vault_passkey_only);

        Livewire::withCookie(Vault::cookieName(), 'secret');
        Vault::confirm(strong: true);
        Volt::test('profile.passkeys-form')->call('remove', $passkey->id)->assertHasErrors('remove');
        $this->assertSame(1, $user->passkeys()->count());
    }

    public function test_the_password_stops_counting_only_after_the_passkey_worked_here(): void
    {
        $user = $this->member();
        $this->approveThisDevice($user);
        Livewire::withCookie(Vault::cookieName(), 'secret');
        Vault::newCodes($user);

        Vault::confirm(strong: false);
        Volt::test('profile.vault-form')->call('togglePasskeyOnly')->assertHasErrors('passkeyOnly');
        Passkey::factory()->create(['authenticatable_id' => $user->id]);
        Volt::test('profile.vault-form')->call('togglePasskeyOnly')->assertHasErrors('passkeyOnly');
        $this->assertFalse($user->refresh()->vault_passkey_only);
        $this->assertFalse(Vault::confirmed());

        Vault::confirm(strong: true);
        Volt::test('profile.vault-form')->call('togglePasskeyOnly')->assertHasNoErrors();
        $this->assertTrue($user->refresh()->vault_passkey_only);
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'vault_passkey_only_on']);
    }

    public function test_a_lost_passkey_is_replaced_by_password_and_emergency_code_together(): void
    {
        $user = $this->memberWithPasskeyOnly();
        [$code] = Vault::newCodes($user);

        $this->postJson(route('vault.code'), ['code' => $code])->assertStatus(422);
        $this->postJson(route('vault.code'), ['code' => $code, 'password' => 'wrong'])->assertStatus(422);
        $this->postJson(route('vault.code'), ['code' => 'AAAAA-AAAAA-AAAAA', 'password' => 'password'])->assertStatus(422);
        $this->assertCount(Vault::CODES, $user->refresh()->vault_codes);

        $this->postJson(route('vault.code'), ['code' => $code, 'password' => 'password'])->assertOk()->assertJson(['confirmed' => true, 'trusted' => true]);
        $this->assertCount(Vault::CODES - 1, $user->refresh()->vault_codes);
        $this->assertSame(1, TrustedDevice::where('user_id', $user->id)->count());
        $this->get(route('finance.index'))->assertOk();
    }

    public function test_with_passkeys_only_the_app_takes_the_password_once_after_its_approval(): void
    {
        [$user] = $this->memberWithHousehold();
        $user->forceFill(['vault_enabled_at' => now(), 'vault_passkey_only' => true])->save();
        $plain = ApiToken::issue($user, 'iPhone');
        $token = ApiToken::where('user_id', $user->id)->sole();
        $this->withToken($plain);
        $confirm = fn () => $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password']);

        $confirm()->assertStatus(422)->assertJson(['passkey_only' => true]);
        $token->forceFill(['trusted_at' => now()->subMinutes(16)])->save();
        $confirm()->assertStatus(422);

        $token->forceFill(['trusted_at' => now()])->save();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.user.vault.password', true);
        $confirm()->assertOk();
        $key = $this->postJson('/api/v1/auth/unlock-key')->assertCreated()->json('data.key');

        $this->deleteJson('/api/v1/auth/confirm-password')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.user.vault.password', false);
        $confirm()->assertStatus(422);
        $this->getJson('/api/v1/net-worth')->assertStatus(423);
        $this->postJson('/api/v1/auth/unlock', ['key' => $key])->assertOk();
        $this->getJson('/api/v1/net-worth')->assertOk();
    }

    public function test_a_copied_cookie_opens_nothing_without_the_key_of_the_browser(): void
    {
        $user = $this->member();
        $this->approveThisDevice($user);
        $this->withSession(['vault.proven_device' => null]);
        $confirm = fn (array $proof = []) => $this->postJson(route('vault.confirm'), ['password' => 'password'] + $proof)->assertOk()->json('trusted');

        $this->get(route('smart-home.index'))->assertRedirect(route('vault.unlock'));
        $this->assertFalse($confirm());
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));

        $proof = $this->proof();
        $this->assertTrue($confirm($proof));
        $this->get(route('finance.index'))->assertOk();
        // A signature seen once is worth nothing, and every opening needs a new one.
        $this->assertFalse($confirm($proof));
        $this->get(route('finance.index'))->assertRedirect(route('vault.unlock'));

        // Another key, a challenge nobody gave out, one that is too old.
        $right = $this->deviceKey;
        $this->newDeviceKey();
        $this->assertFalse($confirm($this->proof()));
        $this->deviceKey = $right;
        $this->assertFalse($confirm(['challenge' => 'made-up', 'signature' => $this->signature('made-up')]));
        $old = $this->proof();
        $this->travel(3)->minutes();
        $this->assertFalse($confirm($old));
        $this->assertTrue($confirm($this->proof()));
    }

    public function test_an_approval_without_a_key_is_renewed_by_mail_only_for_the_first_device(): void
    {
        Notification::fake();
        config(['mail.default' => 'smtp']);
        $user = $this->member();
        $this->approveThisDevice($user)->update(['public_key' => null]);
        $other = TrustedDevice::create(['user_id' => $user->id, 'name' => 'Altes iPad', 'token' => hash('sha256', 'other'), 'approved_at' => now()]);
        Passkey::factory()->create(['authenticatable_id' => $user->id]);
        $key = $this->newDeviceKey();
        $renew = fn (?string $code) => $this->postJson(route('vault.renew'), ['code' => $code, 'key' => $key]);

        $this->confirmed()->get(route('finance.index'))->assertRedirect(route('vault.unlock'));
        $renew(null)->assertStatus(423);
        $this->getJson(route('vault.state'))->assertJson(['confirmed' => false, 'renewable' => true]);
        $this->postJson(route('vault.confirm'), ['password' => 'password'])->assertStatus(422);

        $this->openWithPasskey($user);
        $renew(null)->assertOk()->assertJson(['mailed' => true]);
        $code = '';
        Notification::assertSentOnDemand(VaultSetupCode::class, function (VaultSetupCode $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });
        $renew('000000')->assertStatus(422);
        $new = $renew($code)->assertOk()->assertJson(['trusted' => true])->getCookie(Vault::cookieName())?->getValue();
        $this->withCookie(Vault::cookieName(), (string) $new)->get(route('finance.index'))->assertOk();

        // The other old approval is gone, and with it the way by mail.
        $this->assertNull($other->fresh());
        $this->withCookie(Vault::cookieName(), 'other');
        $renew(null)->assertStatus(423);
        $this->assertSame(1, TrustedDevice::where('user_id', $user->id)->count());
    }

    public function test_only_a_real_key_is_taken(): void
    {
        $this->member();
        $this->confirmed();

        foreach (['', 'nonsense', base64_encode(random_bytes(91))] as $key) {
            $this->postJson(route('vault.device'), ['key' => $key])->assertStatus(422);
        }

        $this->assertSame(0, TrustedDevice::count());
    }

    public function test_the_approved_app_allows_a_browser_only_with_face_id(): void
    {
        [$user] = $this->memberWithHousehold();
        $user->forceFill(['vault_enabled_at' => now()])->save();
        $device = Vault::register($user, 'Safari', approved: false, publicKey: $this->newDeviceKey());
        $this->withToken(ApiToken::issue($user, 'iPhone'));
        $token = ApiToken::where('user_id', $user->id)->sole();
        $approve = fn (string $key) => $this->postJson('/api/v1/vault/devices/'.$device->id.'/approve', ['key' => $key]);

        $token->forceFill(['unlock_hash' => hash('sha256', 'face')])->save();
        $this->getJson('/api/v1/vault/devices')->assertStatus(403);
        $approve('face')->assertStatus(403);

        $token->forceFill(['trusted_at' => now()])->save();
        $this->getJson('/api/v1/vault/devices')->assertOk()->assertJsonPath('data.requests.0.code', $device->code);
        // An area opened with the password a moment ago is not enough.
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $approve('wrong')->assertStatus(422);
        $this->assertNull($device->fresh()?->approved_at);

        $approve('face')->assertOk();
        $this->assertNotNull($device->fresh()?->approved_at);
        $this->deleteJson('/api/v1/vault/devices/'.$device->id)->assertNotFound();

        $foreign = TrustedDevice::create(['user_id' => User::factory()->create()->id, 'name' => 'Fremd', 'token' => 'z', 'code' => '1234']);
        $this->postJson('/api/v1/vault/devices/'.$foreign->id.'/approve', ['key' => 'face'])->assertNotFound();
    }

    /** Deleting a page brought up the lock: the panel below it belongs to the documents. */
    public function test_the_documents_of_a_page_do_not_refresh_by_themselves(): void
    {
        $user = $this->member();
        $this->confirmed();
        $page = Item::factory()->create(['household_id' => $user->currentHousehold()->id, 'type' => Item::TYPE_NOTE, 'title' => 'Seite', 'created_by' => $user->id]);

        $listens = fn (string $component, array $parameters): bool => str_contains((string) json_encode(Volt::test($component, $parameters)->effects), 'items.updated');
        $this->assertFalse($listens('documents-panel', ['type' => 'item', 'id' => $page->id]));
        $this->assertTrue($listens('links-panel', ['type' => 'item', 'id' => $page->id]));
    }
}
