<?php

namespace Tests\Concerns;

use App\Models\TrustedDevice;
use App\Support\Security\DeviceKey;
use OpenSSLAsymmetricKey;

/**
 * Plays the browser's part for the protected areas: a key pair, and signatures as WebCrypto makes them.
 */
trait SignsAsDevice
{
    private ?OpenSSLAsymmetricKey $deviceKey = null;

    protected function newDeviceKey(): string
    {
        $this->deviceKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) ?: null;
        $public = (string) openssl_pkey_get_details($this->deviceKey)['key'];

        return (string) preg_replace('/-----[^-]+-----|\s/', '', $public);
    }

    protected function signature(string $challenge): string
    {
        openssl_sign(DeviceKey::message($challenge), $der, $this->deviceKey, OPENSSL_ALGO_SHA256);
        $length = ord($der[3]);
        $numbers = [substr($der, 4, $length), substr($der, 6 + $length)];

        return base64_encode(implode('', array_map(fn (string $number): string => str_pad(ltrim($number, "\x00"), 32, "\x00", STR_PAD_LEFT), $numbers)));
    }

    /**
     * @return array{challenge: string, signature: string}
     */
    protected function proof(): array
    {
        $challenge = (string) $this->getJson(route('vault.challenge'))->assertOk()->json('challenge');

        return ['challenge' => $challenge, 'signature' => $this->signature($challenge)];
    }

    /**
     * The browser showed its key in this session already.
     */
    protected function provenAs(TrustedDevice $device): void
    {
        $this->withSession(['vault.proven_device' => $device->id]);
    }
}
