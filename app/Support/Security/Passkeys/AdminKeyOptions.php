<?php

namespace App\Support\Security\Passkeys;

use App\Models\AdminKey;
use App\Models\User;
use Spatie\LaravelPasskeys\Support\Serializer;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;

/**
 * Registration options for a security key: a separate device with its PIN. Nothing is stored on the
 * key ("resident"), so a passkey for signing in that is already on it stays untouched.
 */
class AdminKeyOptions extends RegisterOptions
{
    public function authenticatorSelection(): AuthenticatorSelectionCriteria
    {
        return new AuthenticatorSelectionCriteria(
            AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_CROSS_PLATFORM,
            AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_DISCOURAGED,
        );
    }

    /**
     * The same key twice would be no backup.
     */
    public function forAdmin(User $admin): string
    {
        $known = AdminKey::where('authenticatable_id', $admin->id)->get()
            ->map(fn (AdminKey $key) => PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, $key->data->publicKeyCredentialId))->all();

        return Serializer::make()->toJson(new PublicKeyCredentialCreationOptions(
            rp: $this->relatedPartyEntity(),
            user: $this->generateUserEntity($admin),
            challenge: $this->challenge(),
            authenticatorSelection: $this->authenticatorSelection(),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $known,
        ));
    }
}
