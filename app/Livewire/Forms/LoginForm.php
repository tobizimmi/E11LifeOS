<?php

namespace App\Livewire\Forms;

use App\Models\User;
use App\Support\Security\LoginLock;
use App\Support\Security\SecurityLog;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Form;

class LoginForm extends Form
{
    #[Validate('required|string|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    #[Validate('boolean')]
    public bool $remember = false;

    /**
     * Attempt to authenticate the request's credentials. With two-factor authentication the
     * user is not signed in yet: returns false and remembers them for the code challenge.
     *
     * @throws ValidationException
     */
    public function authenticate(): bool
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::validate($this->only(['email', 'password']))) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->ipThrottleKey(), 60);
            SecurityLog::record(User::where('email', $this->email)->first(), 'login_failed');
            LoginLock::fail($this->email);

            throw ValidationException::withMessages([
                'form.email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        LoginLock::succeed($this->email);
        $user = User::where('email', $this->email)->firstOrFail();

        if ($user->hasSecondFactor()) {
            session()->put('login.id', $user->id);
            session()->put('login.remember', $this->remember);
            session()->put('login.expires', now()->addMinutes(10)->timestamp);

            return false;
        }

        Auth::login($user, $this->remember);
        SecurityLog::login($user);

        return true;
    }

    /**
     * Ensure the authentication request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        // Credential stuffing across many different e-mail addresses from the same IP is not
        // caught by the per-email limiter below, so it gets its own, more generous limit.
        if (RateLimiter::tooManyAttempts($this->ipThrottleKey(), 20)) {
            event(new Lockout(request()));

            $seconds = RateLimiter::availableIn($this->ipThrottleKey());

            throw ValidationException::withMessages([
                'form.email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        if ($minutes = LoginLock::minutesLeft($this->email)) {
            throw ValidationException::withMessages(['form.email' => LoginLock::message($minutes)]);
        }

        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout(request()));

        if ($user = User::where('email', $this->email)->first()) {
            SecurityLog::lockout($user);
        }

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'form.email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the authentication rate limiting throttle key.
     */
    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->email).'|'.request()->ip());
    }

    /**
     * Rate limiting key for all login attempts from this IP, regardless of the e-mail tried.
     */
    protected function ipThrottleKey(): string
    {
        return 'login-ip:'.request()->ip();
    }
}
