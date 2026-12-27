<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Automation;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\Admin\HouseholdAdmin;
use App\Support\Security\Vault;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Gaps found in the attack test on a copy of the app.
 */
class SignInGapsTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    public function test_a_household_waiting_for_approval_gets_in_neither_by_app_nor_by_an_open_session(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $token = ApiToken::issue($user, 'iPhone');
        $household->forceFill(['approved_at' => null])->save();

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden()->assertJsonMissingPath('data.token');
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $household->forceFill(['approved_at' => now()])->save();
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk();
    }

    public function test_wrong_codes_lock_the_second_step_for_app_and_website_together(): void
    {
        [$user] = $this->memberWithHousehold();
        $secret = TwoFactor::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => []])->save();
        $signIn = fn (string $code) => $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'code' => $code]);

        for ($try = 0; $try < 9; $try++) {
            $signIn('abcdef')->assertUnprocessable();
        }
        $this->travel(61)->seconds(); // The limit per minute is over, the lock counts on.
        $signIn('abcdef')->assertUnprocessable();

        $right = TwoFactor::code($secret, intdiv(time(), 30));
        $signIn($right)->assertStatus(429);
        $this->assertTrue(SecurityEvent::where('user_id', $user->id)->where('event', 'lockout')->exists());

        session(['login.id' => $user->id, 'login.expires' => now()->addMinutes(5)->timestamp]);
        Volt::test('pages.auth.two-factor-challenge')->set('code', $right)->call('verify')->assertHasErrors('code');
        $this->assertGuest();

        $this->travel(16)->minutes();
        $signIn($right)->assertOk();
    }

    public function test_whoever_changes_what_an_automation_does_becomes_the_one_it_runs_for(): void
    {
        [$owner, $household] = $this->memberWithHousehold();
        $member = $this->addMemberTo($household);
        $automation = Automation::factory()->create(['household_id' => $household->id, 'user_id' => $owner->id, 'trigger_state' => true]);

        $automation->change(['name' => 'Neuer Name', 'actions' => $automation->actions], $member);
        $this->assertSame($owner->id, $automation->fresh()->user_id);

        $this->actingAs($member);
        Volt::test('automations.index')->call('edit', $automation->id)->set('form.actions.0.body', '{reason}')->call('save')->assertHasNoErrors();
        $this->assertSame([$member->id, true], [$automation->fresh()->user_id, $automation->fresh()->trigger_state]);
    }

    public function test_the_odyssey_plan_of_somebody_else_cannot_be_chosen_from_outside(): void
    {
        [$user] = $this->memberWithHousehold();
        $stranger = User::factory()->create();
        $this->actingAs($user);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Volt::test('odyssey.index')->set('viewing', $stranger->id);
    }

    public function test_every_installation_has_its_own_device_cookie_and_still_reads_the_old_one(): void
    {
        $live = Vault::cookieName();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertNotSame($live, Vault::cookieName());
        $this->assertStringStartsWith('e11_device_', $live);
    }

    public function test_a_household_made_by_an_administrator_is_approved(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        HouseholdAdmin::create($admin, 'Familie Neu', null);

        $this->assertTrue(Household::sole()->isApproved());
        $this->assertSame(0, HouseholdMember::count());
    }
}
