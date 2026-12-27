<?php

namespace App\Support\Security;

use App\Models\TrustedDevice;

/**
 * The key pair a browser makes when it is approved for the protected areas. The private half stays in
 * the browser and cannot be read by any page (resources/js/device-key.js); here only the public half is
 * kept. The browser proves that it still has the key by signing a fresh challenge, so a copied cookie
 * alone opens nothing.
 */
class DeviceKey
{
    private const CHALLENGES = 'vault.challenges';

    private const SECONDS = 120;

    /** Several tabs may ask at the same time. */
    private const OPEN_CHALLENGES = 5;

    /**
     * The public key as the browser exports it (SPKI, base64), or null when it is no P-256 key.
     */
    public static function publicKey(string $key): ?string
    {
        $details = strlen($key) <= 200 && base64_decode($key, true) !== false ? self::details($key) : null;

        return ($details['ec']['curve_name'] ?? null) === 'prime256v1' ? $key : null;
    }

    public static function challenge(): string
    {
        $challenge = bin2hex(random_bytes(32));
        session([self::CHALLENGES => array_slice(self::challenges(), 1 - self::OPEN_CHALLENGES, preserve_keys: true) + [$challenge => now()->getTimestamp() + self::SECONDS]]);

        return $challenge;
    }

    /**
     * Whether the browser signed a challenge of this session with the key of the device. Works once.
     */
    public static function check(TrustedDevice $device, string $challenge, string $signature): bool
    {
        $open = self::challenges();
        session([self::CHALLENGES => array_diff_key($open, [$challenge => true])]);
        $raw = base64_decode($signature, true);

        if ($device->public_key === null || ! isset($open[$challenge]) || ! is_string($raw) || strlen($raw) !== 64) {
            return false;
        }

        $der = self::integer(substr($raw, 0, 32)).self::integer(substr($raw, 32));

        return openssl_verify(self::message($challenge), "\x30".chr(strlen($der)).$der, self::pem($device->public_key), OPENSSL_ALGO_SHA256) === 1;
    }

    /** What is signed; the prefix keeps the signature from meaning anything elsewhere. */
    public static function message(string $challenge): string
    {
        return 'e11lifeos-device|'.$challenge;
    }

    /**
     * @return array<string, int>
     */
    private static function challenges(): array
    {
        return array_filter((array) session(self::CHALLENGES, []), fn (mixed $until): bool => (int) $until >= now()->getTimestamp());
    }

    /** Browsers sign with two bare numbers, OpenSSL wants them as DER integers. */
    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");

        if ($bytes === '' || ord($bytes[0]) > 127) {
            $bytes = "\x00".$bytes;
        }

        return "\x02".chr(strlen($bytes)).$bytes;
    }

    private static function pem(string $key): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n").'-----END PUBLIC KEY-----';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function details(string $key): ?array
    {
        $public = openssl_pkey_get_public(self::pem($key));

        return $public === false ? null : (openssl_pkey_get_details($public) ?: null);
    }
}
