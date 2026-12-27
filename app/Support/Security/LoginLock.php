<?php

namespace App\Support\Security;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Blocks signing in with the password for a while after several wrong ones, counted per account over the
 * website and the app together and whatever the address. A browser approved for the protected areas is
 * counted on its own, and passkeys are not affected: so a stranger cannot lock the member out.
 *
 * Addresses without an account are blocked alike, else the block would tell which ones exist.
 */
class LoginLock
{
    public const MAX_FAILURES = 5;

    /** Minutes of the first, second and every further block within a day. */
    private const MINUTES = [15, 30, 60];

    private const FAILURES_COUNT_FOR = 3600;

    private const BLOCKS_COUNT_FOR = 86400;

    public static function minutesLeft(string $email): int
    {
        return self::remaining(self::key($email));
    }

    public static function message(int $minutes): string
    {
        return __('Too many failed sign-ins. Signing in with the password is blocked for :minutes minutes. A passkey still works.', ['minutes' => $minutes]);
    }

    /**
     * Counts a wrong password; the one that starts a block is logged and the member is told.
     */
    public static function fail(string $email): void
    {
        $key = self::key($email);

        if (RateLimiter::hit($key.':failures', self::FAILURES_COUNT_FOR) < self::MAX_FAILURES) {
            return;
        }

        RateLimiter::clear($key.':failures');
        $minutes = self::MINUTES[min(count(self::MINUTES), RateLimiter::hit($key.':blocks', self::BLOCKS_COUNT_FOR)) - 1];
        Cache::put($key.':until', now()->addMinutes($minutes)->getTimestamp(), $minutes * 60);

        if ($user = self::user($email)) {
            SecurityLog::lockout($user, details: $minutes.' min');
        }
    }

    public static function succeed(string $email): void
    {
        self::forget(self::key($email));
    }

    /**
     * How long the account itself is still blocked (0 = not).
     */
    public static function minutesLeftFor(User $user): int
    {
        return self::remaining(self::accountKey($user));
    }

    /**
     * Lifts every block of the account: by an administrator or after setting a new password by mail.
     */
    public static function lift(User $user): void
    {
        self::forget(self::accountKey($user));
        TrustedDevice::where('user_id', $user->id)->get()->each(fn (TrustedDevice $device) => self::forget(self::deviceKey($device)));
    }

    private static function remaining(string $key): int
    {
        return max(0, (int) ceil(((int) Cache::get($key.':until', 0) - now()->getTimestamp()) / 60));
    }

    private static function forget(string $key): void
    {
        RateLimiter::clear($key.':failures');
        RateLimiter::clear($key.':blocks');
        Cache::forget($key.':until');
    }

    /** By the account that is found, as the database also finds other spellings of an address. */
    private static function key(string $email): string
    {
        $user = self::user($email);

        if (! $user) {
            return 'login-lock:mail:'.hash('sha256', mb_strtolower(trim($email)));
        }

        $device = Vault::device($user);

        return $device?->approved_at !== null ? self::deviceKey($device) : self::accountKey($user);
    }

    private static function user(string $email): ?User
    {
        return User::where('email', $email)->first();
    }

    private static function accountKey(User $user): string
    {
        return 'login-lock:user:'.$user->id;
    }

    private static function deviceKey(TrustedDevice $device): string
    {
        return 'login-lock:device:'.$device->id;
    }
}
