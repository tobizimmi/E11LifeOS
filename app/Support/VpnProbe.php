<?php

namespace App\Support;

/**
 * Goes the way to a device behind the VPN step by step. "Timed out" alone does not tell whether the
 * device is silent, only slow, or whether the large packets of the encryption get lost in the tunnel.
 */
class VpnProbe
{
    private const SECONDS = 25;

    /**
     * What happened, in one sentence; null when there is nothing to add.
     */
    public static function explain(string $url, ?int $proxyPort = null): ?string
    {
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $secure = strtolower((string) ($parts['scheme'] ?? '')) === 'https';
        $port = (int) ($parts['port'] ?? ($secure ? 443 : 80));

        if ($host === '' || strlen($host) > 255) {
            return null;
        }

        $proxy = @stream_socket_client('tcp://127.0.0.1:'.($proxyPort ?? Vpn::socksPort()), $code, $message, 3, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => [
            'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'peer_name' => $host,
        ]]));

        if ($proxy === false) {
            return null;
        }

        stream_set_timeout($proxy, self::SECONDS);
        $started = microtime(true);
        fwrite($proxy, "\x05\x01\x00");

        if (fread($proxy, 2) !== "\x05\x00") {
            fclose($proxy);

            return null;
        }

        $target = Vpn::fixedAddress($host) ?? $host;
        fwrite($proxy, "\x05\x01\x00\x03".chr(strlen($target)).$target.pack('n', $port));
        $reply = (string) fread($proxy, 10);
        $seconds = round(microtime(true) - $started, 1);

        if (strlen($reply) < 2 || $reply[1] !== "\x00") {
            fclose($proxy);

            // wireproxy answers "host unreachable" (4) also when the DNS server in the tunnel does not
            // know the name or does not answer.
            if (strlen($reply) >= 2 && $reply[1] === "\x04" && filter_var($target, FILTER_VALIDATE_IP) === false) {
                return __('Checked step by step: the name :host cannot be found in the home network (asked for :seconds seconds). Enter it with its address under “Networks through the VPN”, for example :host=192.168.1.20.', ['host' => $host, 'seconds' => $seconds]);
            }

            return strlen($reply) < 2 || $seconds > 3
                ? __('Checked step by step: :host does not answer on port :port at all (waited :seconds seconds).', ['host' => $host, 'port' => $port, 'seconds' => $seconds])
                : __('Checked step by step: :host is reachable, but refuses port :port.', ['host' => $host, 'port' => $port]);
        }

        $encrypted = true;

        if ($secure) {
            $encrypted = @stream_socket_enable_crypto($proxy, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
        }

        $total = round(microtime(true) - $started, 1);
        fclose($proxy);

        return match (true) {
            ! $encrypted => __('Checked step by step: :host answers on port :port after :seconds seconds, but the encryption gets stuck. Usually large packets do not fit through the tunnel: add the line “MTU = 1280” under [Interface] in the WireGuard configuration.', ['host' => $host, 'port' => $port, 'seconds' => $seconds]),
            $total > 5 => __('Checked step by step: :host answers, but only after :seconds seconds. Perhaps its disks were asleep – try again right away.', ['host' => $host, 'seconds' => $total]),
            default => __('Checked step by step: :host answers on port :port after :seconds seconds. The way through the VPN works.', ['host' => $host, 'port' => $port, 'seconds' => $total]),
        };
    }
}
