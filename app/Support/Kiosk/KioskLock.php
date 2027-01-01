<?php

namespace App\Support\Kiosk;

use App\Models\Household;
use App\Models\User;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Locks the family screen on one device, so that guests can look at it but not use it: this browser then shows
 * nothing else of the app (App\Http\Middleware\KeepKioskLocked) until somebody gives the code of the household,
 * a passkey (Face ID) or the password.
 *
 * It lives in a cookie of its own and not in the session: a tablet that slept over night is still locked.
 */
class KioskLock
{
    /** Four to eight digits. */
    public const CODE = '/^\d{4,8}$/';

    /** Seconds without a touch after which an unlocked screen locks again by itself; 0: never. */
    public const RELOCKS = [0, 60, 300, 900];

    public static function cookieName(): string
    {
        // Live and staging can share a domain.
        return 'e11_kiosk_'.substr(hash('sha256', 'kiosk-lock|'.config('app.key')), 0, 8);
    }

    public static function isLocked(?User $user): bool
    {
        return $user !== null && request()->cookie(self::cookieName()) === (string) $user->id;
    }

    public static function lock(User $user): void
    {
        Cookie::queue(Cookie::make(self::cookieName(), (string) $user->id, 60 * 24 * 395, httpOnly: true, sameSite: 'lax'));
    }

    public static function unlock(): void
    {
        Cookie::queue(Cookie::forget(self::cookieName()));
    }

    public static function hasCode(?Household $household): bool
    {
        return is_string($household?->kiosk['code'] ?? null);
    }

    /**
     * Only its hash is kept; null removes it.
     */
    public static function setCode(Household $household, ?string $code): void
    {
        $kiosk = (array) $household->refresh()->kiosk;
        unset($kiosk['code']);
        $household->update(['kiosk' => $kiosk + ($code === null ? [] : ['code' => Hash::make($code)])]);
    }

    /**
     * Checks the code of the household or the password of the member; null when it is right, otherwise what to answer.
     * Codes and passwords are counted apart: children who try codes do not lock the members out.
     *
     * @return array{message: string, status: int}|null
     */
    public static function refuses(User $user, ?string $code, ?string $password): ?array
    {
        $byCode = filled($code);
        $key = ($byCode ? 'kiosk-code:' : 'confirm-password:').$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return ['message' => __('Too many attempts. Please wait a moment.'), 'status' => 429];
        }

        if (! ($byCode ? self::takesCode($user->currentHousehold(), $code) : Hash::check((string) $password, $user->password))) {
            RateLimiter::hit($key, 300);

            return ['message' => $byCode ? __('The code is not right.') : __('The password is incorrect.'), 'status' => 422];
        }

        RateLimiter::clear($key);

        return null;
    }

    public static function takesCode(?Household $household, string $code): bool
    {
        return self::hasCode($household) && Hash::check($code, $household->kiosk['code']);
    }
}
