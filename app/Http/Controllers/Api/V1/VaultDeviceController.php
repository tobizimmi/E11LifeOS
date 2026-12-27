<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ApiToken;
use App\Models\TrustedDevice;
use App\Support\Security\SecurityLog;
use App\Support\Security\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Browsers that ask for the protected areas, allowed in the approved app. Every approval takes the key
 * from behind Face ID again; the password or an area opened a moment ago is not enough.
 */
class VaultDeviceController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->approvedApp($request);

        return $this->ok(['requests' => TrustedDevice::where('user_id', $this->user()->id)->pending()->latest()->get()->map(fn (TrustedDevice $device): array => [
            'id' => $device->id,
            'name' => $device->name,
            'code' => $device->code,
            'ip' => $device->ip_address,
            'asked_at' => $this->moment($device->created_at),
        ])->all()]);
    }

    public function approve(Request $request, int $device): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:100']]);
        $token = $this->approvedApp($request);

        if ($token->unlock_hash === null || ! hash_equals((string) $token->unlock_hash, hash('sha256', $data['key']))) {
            SecurityLog::record($this->user(), 'password_confirmation_failed', details: 'app');
            abort(422, __('Please set up Face ID in the app first: open a protected area once.'));
        }

        Vault::approve($this->user(), TrustedDevice::where('user_id', $this->user()->id)->findOrFail($device));

        return $this->ok();
    }

    public function reject(Request $request, int $device): JsonResponse
    {
        $this->approvedApp($request);
        $asking = TrustedDevice::where('user_id', $this->user()->id)->whereNull('approved_at')->findOrFail($device);
        $asking->delete();
        SecurityLog::record($this->user(), 'vault_device_removed', details: $asking->name);

        return $this->ok();
    }

    private function approvedApp(Request $request): ApiToken
    {
        $token = $request->attributes->get('api_token');
        abort_unless($token instanceof ApiToken, 401);
        abort_unless(Vault::trusted($this->user()), 403, __('This device is not approved for protected areas yet. Allow it in the browser under Profile, “Login & security”.'));

        return $token;
    }
}
