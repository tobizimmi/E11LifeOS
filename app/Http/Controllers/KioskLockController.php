<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Kiosk\KioskLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * With the code of the household, a passkey (Face ID) or the password.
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

        if ($refusal = KioskLock::refuses($user, $data['code'] ?? null, $data['password'] ?? null)) {
            return response()->json(['message' => $refusal['message']], $refusal['status']);
        }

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
