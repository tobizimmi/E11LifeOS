<?php

namespace App\Support\Security\Passkeys;

use App\Models\AdminKey;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Spatie\LaravelPasskeys\Support\Config;
use Spatie\LaravelPasskeys\Support\CredentialRecordConverter;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialSource;

/**
 * Checks the answer of a security key against the keys of administrators only.
 */
class FindAdminKey extends FindPasskeyToAuthenticateAction
{
    protected function findPasskey(PublicKeyCredential $publicKeyCredential): ?Passkey
    {
        return AdminKey::firstWhere('credential_id', AdminKey::encodeCredentialId($publicKeyCredential->rawId));
    }

    /**
     * Like the package, but with the account already known: a key that stores nothing ("not resident")
     * does not say whose it is, and without either the check refuses it.
     */
    protected function determinePublicKeyCredentialSource(PublicKeyCredential $publicKeyCredential, PublicKeyCredentialRequestOptions $passkeyOptions, Passkey $passkey): ?PublicKeyCredentialSource
    {
        if (! $publicKeyCredential->response instanceof AuthenticatorAssertionResponse) {
            return null;
        }

        try {
            $record = AuthenticatorAssertionResponseValidator::create(app(CeremonyFactory::class)->execute()->requestCeremony())->check(
                CredentialRecordConverter::toCredentialRecord($passkey->data),
                $publicKeyCredential->response,
                $passkeyOptions,
                Config::getRelyingPartyId(),
                $passkey->data->userHandle,
            );
        } catch (Throwable) {
            return null;
        }

        return CredentialRecordConverter::toPublicKeyCredentialSource($record);
    }
}
