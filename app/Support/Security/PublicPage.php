<?php

namespace App\Support\Security;

use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads a page or picture of the internet at an address somebody typed in. Every step, also after a
 * redirect, goes only to a public address, connects to exactly the address that was checked (a name
 * could point elsewhere a moment later) and stops when the answer gets too big for the server.
 */
class PublicPage
{
    private const MAX_REDIRECTS = 6;

    /**
     * @param  array<string, string>  $headers
     * @param  (Closure(string): bool)|null  $allowed  Narrows further where a redirect may lead.
     * @return array{response: Response, url: string} The answer and the address it came from in the end.
     */
    public static function get(string $url, array $headers = [], int $maxBytes = 8_000_000, int $timeout = 20, ?Closure $allowed = null): array
    {
        for ($step = 0; $step <= self::MAX_REDIRECTS; $step++) {
            if ($allowed !== null && ! $allowed($url)) {
                throw new RuntimeException('redirect to an address that is not allowed');
            }

            $response = Http::timeout($timeout)->connectTimeout(10)->withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => self::pinned($url), 'progress' => function (int|float $total, int|float $loaded) use ($maxBytes): void {
                if ($loaded > $maxBytes) {
                    throw new RuntimeException('answer too big');
                }
            }])->get($url);

            if (! $response->redirect() || $response->header('Location') === '') {
                if (strlen($response->body()) > $maxBytes) {
                    throw new RuntimeException('answer too big');
                }

                return ['response' => $response->throw(), 'url' => $url];
            }

            $url = self::absolute($response->header('Location'), $url);
        }

        throw new RuntimeException('too many redirects');
    }

    /**
     * The body as UTF-8, whatever the page was written in.
     */
    public static function text(Response $response): string
    {
        $body = $response->body();

        return mb_check_encoding($body, 'UTF-8') ? $body : mb_convert_encoding($body, 'UTF-8', 'Windows-1252');
    }

    /**
     * @return array<int, list<string>>
     *
     * @throws AddressNotAllowed
     */
    private static function pinned(string $url): array
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $address = UrlGuard::hasValidShape($url) ? UrlGuard::publicAddress($host) : null;

        if ($address === null) {
            throw new AddressNotAllowed('not a public address');
        }

        if ($address === $host) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);

        return [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address)]];
    }

    private static function absolute(string $target, string $base): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $target)) {
            return $target;
        }

        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $origin = $scheme.'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return match (true) {
            str_starts_with($target, '//') => $scheme.':'.$target,
            str_starts_with($target, '/') => $origin.$target,
            str_starts_with($target, '?') => $origin.($parts['path'] ?? '/').$target,
            default => $origin.preg_replace('#[^/]*$#', '', $parts['path'] ?? '/').$target,
        };
    }
}
