<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\Security\LoginLock;
use App\Support\Security\Vault;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LoginLockTest extends TestCase
{
    use RefreshDatabase;

    private function appLogin(string $email, string $password): int
    {
        RateLimiter::clear(md5('api-loginlogin|'.mb_strtolower($email)));

        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])->getStatusCode();
    }

    private function failFiveTimes(string $email): void
    {
        foreach (range(1, LoginLock::MAX_FAILURES) as $try) {
            LoginLock::fail($email);
        }
    }

    public function test_five_wrong_passwords_block_app_and_website_for_15_minutes(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $try) {
            $this->assertSame(422, $this->appLogin($user->email, 'wrong'));
        }

        $this->assertSame(429, $this->appLogin($user->email, 'password'));
        Volt::test('pages.auth.login')->set('form.email', $user->email)->set('form.password', 'password')->call('login')->assertHasErrors('form.email');
        $this->assertGuest();
        $this->assertSame(1, SecurityEvent::where('user_id', $user->id)->where('event', 'lockout')->count());

        $this->travel(16)->minutes();
        $this->assertSame(200, $this->appLogin($user->email, 'password'));
    }

    public function test_the_block_grows_and_a_right_password_starts_anew(): void
    {
        $user = User::factory()->create();

        foreach ([15, 30, 60, 60] as $minutes) {
            $this->failFiveTimes($user->email);
            $this->assertSame($minutes, LoginLock::minutesLeft($user->email));
            $this->travel($minutes + 1)->minutes();
        }

        $this->assertSame(200, $this->appLogin($user->email, 'password'));
        $this->failFiveTimes($user->email);
        $this->assertSame(15, LoginLock::minutesLeft($user->email));
    }

    public function test_an_address_without_an_account_is_blocked_alike(): void
    {
        $this->failFiveTimes('nobody@example.com');

        $this->assertSame(429, $this->appLogin('nobody@example.com', 'x'));
    }

    public function test_an_approved_browser_is_not_locked_out_by_a_stranger_but_counts_itself(): void
    {
        $user = User::factory()->create(['vault_enabled_at' => now()]);
        TrustedDevice::create(['user_id' => $user->id, 'name' => 'Mac', 'token' => hash('sha256', 'secret'), 'approved_at' => now()]);
        $this->failFiveTimes($user->email);

        request()->cookies->set(Vault::cookieName(), 'secret');
        $this->assertSame(0, LoginLock::minutesLeft($user->email));
        $this->failFiveTimes($user->email);
        $this->assertSame(15, LoginLock::minutesLeft($user->email));

        event(new PasswordReset($user));
        $this->assertSame(0, LoginLock::minutesLeft($user->email));
        $this->assertSame(0, LoginLock::minutesLeftFor($user));
    }

    public function test_administrators_see_all_sign_ins_and_lift_a_block(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create(['name' => 'Berta Beispiel']);
        $this->appLogin($user->email, 'password');
        $this->appLogin($user->email, 'wrong');
        $this->failFiveTimes($user->email);

        $this->actingAs($user)->get(route('admin.logins'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.logins'))->assertOk()->assertSee('Berta Beispiel')->assertSee('App angemeldet');
        Livewire::actingAs($admin);
        Volt::test('admin.logins')->set('view', 'ok')->assertSee('App angemeldet')->assertDontSee('Falsches Passwort')
            ->set('view', 'failed')->assertSee('Falsches Passwort')->assertDontSee('App angemeldet')
            ->assertSee('Jetzt entsperren')->call('unlock', $user->id)->assertDontSee('Jetzt entsperren');
        $this->assertSame(0, LoginLock::minutesLeftFor($user));
        $this->assertDatabaseHas('security_events', ['user_id' => $admin->id, 'event' => 'admin_action']);
    }

    public function test_coming_back_with_stay_signed_in_is_listed(): void
    {
        $user = User::factory()->create(['remember_token' => 'remember-me']);
        $name = auth()->guard('web')->getRecallerName();

        $this->withCookie($name, $user->id.'|remember-me|'.$user->password)->get(route('profile'))->assertOk();
        $this->assertDatabaseHas('security_events', ['user_id' => $user->id, 'event' => 'login_remembered']);
    }
}
