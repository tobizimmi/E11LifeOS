<?php

namespace App\Support\Security\Passkeys;

use App\Models\AdminKey;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;

/**
 * Stores a security key of an administrator, but no passkey that lives in the phone or computer or is
 * copied between devices (iCloud, Google): the point is a thing one has to hold in the hand.
 */
class StoreAdminKey extends StorePasskeyAction
{
    public function forAdmin(User $admin, string $credential, string $options, string $host, string $name): AdminKey
    {
        $source = $this->determinePublicKeyCredentialSource($credential, $options, $host);

        if ($source->backupEligible === true || array_intersect($source->transports, ['internal', 'hybrid']) !== []) {
            throw ValidationException::withMessages(['name' => __('This is a passkey of a phone or computer. Please use a security key such as a YubiKey.')]);
        }

        return AdminKey::create(['authenticatable_id' => $admin->id, 'name' => $name, 'data' => $source]);
    }
}
