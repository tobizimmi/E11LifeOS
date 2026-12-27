<?php

namespace Tests\Feature;

use App\Support\Vpn;
use App\Support\VpnProbe;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A small stand-in for wireproxy answers the way the device behind it would.
 */
class VpnProbeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function answers(): array
    {
        return [
            'answers' => ['http', 'fwrite($c, "\\x05\\x00\\x00\\x01\\0\\0\\0\\0\\0\\0");', 'Der Weg durch das VPN funktioniert'],
            'refuses' => ['http', 'fwrite($c, "\\x05\\x05\\x00\\x01\\0\\0\\0\\0\\0\\0");', 'lehnt aber Port 5001 ab'],
            'unknown name' => ['http', 'fwrite($c, "\\x05\\x04\\x00\\x01\\0\\0\\0\\0\\0\\0");', 'ist im Heimnetz nicht zu finden', 'qnap.example.com'],
            'silent' => ['http', '', 'antwortet auf Port 5001 gar nicht'],
            'encryption stuck' => ['https', 'fwrite($c, "\\x05\\x00\\x00\\x01\\0\\0\\0\\0\\0\\0"); fread($c, 1);', 'MTU = 1280'],
        ];
    }

    #[DataProvider('answers')]
    public function test_it_names_the_step_that_fails(string $scheme, string $answer, string $expected, string $host = '192.168.10.250'): void
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); fread($c, 3); fwrite($c, "\x05\x00"); fread($c, 100); '.$answer;
        $server = new Process([PHP_BINARY, '-r', $code]);
        $server->start();
        $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));

        $explanation = VpnProbe::explain($scheme.'://'.$host.':5001/x', (int) str(trim($server->getOutput()))->afterLast(':')->value());
        $server->stop(0);

        $this->assertStringContainsString($expected, (string) $explanation);
    }

    public function test_without_a_running_vpn_there_is_nothing_to_add(): void
    {
        $this->assertNull(VpnProbe::explain('https://192.168.10.250:5001', 1));
    }

    public function test_a_name_with_a_fixed_address_is_not_asked_for_in_the_tunnel(): void
    {
        config(['vpn.enabled' => true, 'vpn.socks_port' => 25555, 'vpn.networks' => '192.168.10.21/32, nas.example.com=192.168.10.21, docs.example.com', 'vpn.wireguard_config' => "[Interface]\nPrivateKey = a\nAddress = 10.8.0.2/32\n\n[Peer]\nPublicKey = b\nEndpoint = vpn.example.com:51820\n"]);

        $this->assertSame(['192.168.10.21/32', 'nas.example.com', 'docs.example.com'], Vpn::networks());
        $this->assertSame(['proxy' => 'socks5://127.0.0.1:25555', 'curl' => [CURLOPT_RESOLVE => ['nas.example.com:443:192.168.10.21']]], Vpn::httpOptions('https://nas.example.com/x'));
        $this->assertSame(['proxy' => 'socks5h://127.0.0.1:25555'], Vpn::httpOptions('https://docs.example.com/x'));
        $this->assertSame([], Vpn::httpOptions('https://example.com'));
    }

    public function test_a_real_request_reaches_the_fixed_address_and_keeps_the_name(): void
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); fread($c, 100); fwrite($c, "\x05\x00"); $r = fread($c, 100); fwrite($c, "\x05\x00\x00\x01\0\0\0\0\0\0"); $q = fread($c, 2000); $b = bin2hex($r)."|".$q; fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: ".strlen($b)."\r\nConnection: close\r\n\r\n".$b); fclose($c);';
        $server = new Process([PHP_BINARY, '-r', $code]);
        $server->start();
        $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));
        config(['vpn.enabled' => true, 'vpn.socks_port' => (int) str(trim($server->getOutput()))->afterLast(':')->value(), 'vpn.networks' => 'nas.example.com=192.168.10.21', 'vpn.wireguard_config' => "[Interface]\nPrivateKey = a\nAddress = 10.8.0.2/32\n\n[Peer]\nPublicKey = b\nEndpoint = vpn.example.com:51820\n"]);

        [$socks, $request] = explode('|', Http::withOptions(Vpn::httpOptions('http://nas.example.com/x'))->timeout(5)->get('http://nas.example.com/x')->body(), 2);

        $this->assertSame('05010001c0a80a150050', $socks); // IPv4 192.168.10.21, port 80.
        $this->assertStringContainsString('Host: nas.example.com', $request);
    }
}
