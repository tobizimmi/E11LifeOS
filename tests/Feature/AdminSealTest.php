<?php

namespace Tests\Feature;

use App\Models\AdminKey;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\AdminCode;
use App\Support\AppSettings;
use App\Support\Security\Passkeys\FindAdminKey;
use App\Support\Security\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Lifting the protection of others: approved device, code from the mail and security key together.
 */
class AdminSealTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'smtp', 'security.require_vault' => true]);
        Notification::fake();
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_admin' => true, 'vault_enabled_at' => now()])->save();
        TrustedDevice::create(['user_id' => $this->admin->id, 'name' => 'Mac', 'token' => hash('sha256', 'secret'), 'public_key' => 'key', 'approved_at' => now()]);
        session(['vault.proven_device' => TrustedDevice::sole()->id]);
        Livewire::withCookie(Vault::cookieName(), 'secret');
        $this->actingAs($this->admin);
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);
    }

    /**
     * A stored key without going through the browser; the check of its answer is replaced.
     */
    private function key(?User $owner = null): AdminKey
    {
        $id = DB::table('admin_keys')->insertGetId(['authenticatable_id' => ($owner ?? $this->admin)->id, 'name' => 'YubiKey', 'credential_id' => 'x', 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        return AdminKey::findOrFail($id);
    }

    private function answersWith(?AdminKey $key): void
    {
        $this->mock(FindAdminKey::class)->shouldReceive('execute')->andReturn($key);
    }

    private function mailedCode(): string
    {
        $code = '';
        Notification::assertSentOnDemand(AdminCode::class, function (AdminCode $notification, array $channels, object $to) use (&$code): bool {
            $code = $notification->code;

            return $to->routes['mail'] === $this->admin->email;
        });

        return $code;
    }

    private function seal(): void
    {
        session(['admin.sealed_at' => now()->getTimestamp()]);
    }

    public function test_mail_code_and_key_together_confirm_for_ten_minutes(): void
    {
        $this->answersWith($this->key());
        $seal = Volt::test('admin.seal')->call('sendCode')->assertHasNoErrors();

        // The key without the code, and a wrong code, do nothing.
        session(['admin.seal_options' => '{}']);
        $seal->call('checkKey', '{}')->assertHasErrors('key')->assertNotDispatched('admin-sealed');
        $seal->set('code', '12')->call('checkCode')->assertHasErrors('code');

        $seal->set('code', $this->mailedCode())->call('checkCode')->assertHasNoErrors();
        session(['admin.seal_options' => '{}']);
        $seal->call('checkKey', '{}')->assertHasNoErrors()->assertDispatched('admin-sealed')->assertSee('Bestätigt.');

        $this->travel(11)->minutes();
        session(['auth.password_confirmed_at' => now()->getTimestamp()]);
        Volt::test('admin.seal')->assertDontSee('Bestätigt.');
    }

    public function test_the_key_of_someone_else_or_an_answer_without_question_counts_for_nothing(): void
    {
        $this->key();
        $this->answersWith($this->key(User::factory()->create()));
        session(['admin.seal_code_at' => now()->getTimestamp()]);

        Volt::test('admin.seal')->call('checkKey', '{}')->assertHasErrors('key');
        session(['admin.seal_options' => '{}']);
        Volt::test('admin.seal')->call('checkKey', '{}')->assertHasErrors('key')->assertNotDispatched('admin-sealed');
    }

    public function test_the_first_key_needs_the_mail_code_and_the_second_needs_the_first(): void
    {
        Volt::test('admin.seal')->set('name', 'YubiKey')->call('prepare')->assertReturned(null);
        session(['admin.seal_code_at' => now()->getTimestamp()]);
        $options = json_decode((string) Volt::test('admin.seal')->set('name', 'YubiKey')->call('prepare')->effects['returns'][0], true);
        $this->assertSame(['cross-platform', 'required', 'discouraged'], [$options['authenticatorSelection']['authenticatorAttachment'], $options['authenticatorSelection']['userVerification'], $options['authenticatorSelection']['residentKey']]);

        $this->key();
        Volt::test('admin.seal')->set('name', 'Ersatz')->call('prepare')->assertReturned(null);
    }

    public function test_codes_and_reset_need_the_seal(): void
    {
        $this->key();
        [$member] = $this->memberWithHousehold();

        Volt::test('admin.users')->call('createSetupCode', $member->id)->assertSet('setupCode', null);
        $member->forceFill(['vault_enabled_at' => now(), 'vault_codes' => ['x']])->save();
        TrustedDevice::create(['user_id' => $member->id, 'name' => 'iPhone', 'token' => 'y', 'approved_at' => now()]);
        Volt::test('admin.users')->call('resetProtection', $member->id);
        $this->assertTrue(Vault::isSetUp($member->fresh() ?? $member));

        $this->seal();
        $page = Volt::test('admin.users')->call('resetProtection', $member->id);
        $this->assertFalse(Vault::isSetUp($member->fresh() ?? $member));
        $this->assertSame(0, TrustedDevice::where('user_id', $member->id)->count());
        $this->assertMatchesRegularExpression('/^\\d{6}$/', (string) $page->call('createSetupCode', $member->id)->get('setupCode'));
    }

    public function test_the_seal_is_worth_nothing_on_a_closed_device_or_without_the_administrator_right(): void
    {
        $this->key();
        $this->seal();
        session()->forget('auth.password_confirmed_at');
        [$member] = $this->memberWithHousehold();
        Volt::test('admin.users')->call('createSetupCode', $member->id)->assertSet('setupCode', null);

        $this->actingAs($member);
        Volt::test('admin.seal')->assertForbidden();
    }

    public function test_once_a_key_exists_new_administrators_and_lifting_the_duty_need_the_seal(): void
    {
        $this->key();
        $user = User::factory()->create();
        $grant = fn () => Volt::test('admin.users')->call('startAdminChange', $user->id)->set('adminPassword', 'password')->call('changeAdmin');

        $grant();
        $this->assertFalse($user->fresh()?->isAdmin());
        Volt::test('admin.settings')->set('form.require_vault', '0')->call('save');
        $this->assertArrayNotHasKey('require_vault', array_filter(AppSettings::stored(), filled(...)));

        $this->seal();
        $grant();
        $this->assertTrue($user->fresh()?->isAdmin());
        Volt::test('admin.settings')->set('form.require_vault', '0')->call('save');
        $this->assertSame('0', AppSettings::stored()['require_vault'] ?? null);
    }
}
