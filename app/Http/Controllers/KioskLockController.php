<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Kiosk\KioskLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;

/**
 * Locks the family screen on this device and opens it again (App\Support\Kiosk\KioskLock). It opens nothing else:
 * the protected areas still ask on their own.
 */
class KioskLockController extends Controller
{
    public function lock(Request $request): JsonResponse
    {
        KioskLock::lock($this->user($request));

        return response()->json(['locked' => true]);
    }

    /**
     * With the code of the household, a passkey (Face ID) or the password. Codes and passwords are counted apart, and
     * passkeys not at all: children who try codes do not lock the members out.
     */
    public function unlock(Request $request, FindPasskeyToAuthenticateAction $findPasskey): JsonResponse
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'password' => ['nullable', 'string', 'max:255'], 'credential' => ['nullable', 'string', 'max:20000']]);
        $user = $this->user($request);

        if (filled($data['credential'] ?? null)) {
            $options = Session::pull('passkey-authentication-options');
            $passkey = $options ? rescue(fn () => $findPasskey->execute($data['credential'], $options), null, false) : null;
            $isValid = $passkey?->authenticatable instanceof User && $passkey->authenticatable->id === $user->id;

            return $isValid ? $this->open() : response()->json(['message' => __('This passkey could not be verified. Please try again.')], 422);
        }

        $byCode = filled($data['code'] ?? null);
        $key = ($byCode ? 'kiosk-code:' : 'confirm-password:').$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => __('Too many attempts. Please wait a moment.')], 429);
        }

        if (! ($byCode ? KioskLock::takesCode($user->currentHousehold(), (string) $data['code']) : Hash::check((string) ($data['password'] ?? ''), $user->password))) {
            RateLimiter::hit($key, 300);

            return response()->json(['message' => $byCode ? __('The code is not right.') : __('The password is incorrect.')], 422);
        }

        RateLimiter::clear($key);

        return $this->open();
    }

    private function open(): JsonResponse
    {
        KioskLock::unlock();

        return response()->json(['locked' => false]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
