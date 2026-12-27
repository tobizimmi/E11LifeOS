<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\RequestMemo;
use App\Support\Vpn;
use Closure;
use Illuminate\Http\Client\ConnectionException;

/**
 * Who may reach the home network behind the VPN and the server's own network. The tunnel belongs to
 * the operator, so only households with an administrator get there; everybody else reaches public
 * addresses only. Asked when an address is saved and again whenever a connection is opened.
 */
class PrivateNetwork
{
    public static function allowedFor(?int $householdId): bool
    {
        if (config('security.private_network') === 'all') {
            return true;
        }

        return $householdId !== null && RequestMemo::remember('private-network:'.$householdId, fn (): bool => User::where('is_admin', true)
            ->whereHas('households', fn ($query) => $query->whereKey($householdId))->exists());
    }

    /**
     * Why this household may not use the address, or null when it may.
     */
    public static function refusal(string $url, ?int $householdId): ?string
    {
        return self::allowedFor($householdId) || UrlGuard::isPublicHost((string) parse_url($url, PHP_URL_HOST)) ? null : self::message();
    }

    /**
     * Validation rule for an address field; an empty field passes.
     */
    public static function rule(?int $householdId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($householdId): void {
            if (is_string($value) && $value !== '' && ($refusal = self::refusal($value, $householdId)) !== null) {
                $fail($refusal);
            }
        };
    }

    /**
     * HTTP client options for an address a member entered: through the VPN for those who may, else
     * straight to the public address that was just checked – looking the name up a second time could
     * lead somewhere else (DNS rebinding).
     *
     * @return array<string, mixed>
     *
     * @throws ConnectionException
     */
    public static function httpOptions(string $url, ?int $householdId): array
    {
        if (self::allowedFor($householdId)) {
            return Vpn::httpOptions($url);
        }

        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $address = self::address($host, $householdId);

        if ($address === $host) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);

        return ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]]];
    }

    /**
     * The address to connect to (mail servers, WebSocket): the name itself for those who may go
     * anywhere, else the checked public IP address.
     *
     * @throws ConnectionException
     */
    public static function address(string $host, ?int $householdId): string
    {
        if (self::allowedFor($householdId)) {
            return $host;
        }

        $address = UrlGuard::publicAddress($host) ?? throw new ConnectionException(self::message());

        return str_contains($address, ':') ? '['.$address.']' : $address;
    }

    private static function message(): string
    {
        return __('This address is not public or cannot be found. Only the household of an administrator may use addresses in the home network.');
    }
}
