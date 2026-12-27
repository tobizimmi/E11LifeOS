<?php

namespace Tests\Feature;

use App\Support\VpnProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A small stand-in for wireproxy answers the way the device behind it would.
 */
class VpnProbeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function answers(): array
    {
        return [
            'answers' => ['http', 'fwrite($c, "\\x05\\x00\\x00\\x01\\0\\0\\0\\0\\0\\0");', 'Der Weg durch das VPN funktioniert'],
            'refuses' => ['http', 'fwrite($c, "\\x05\\x05\\x00\\x01\\0\\0\\0\\0\\0\\0");', 'lehnt aber Port 5001 ab'],
            'silent' => ['http', '', 'antwortet auf Port 5001 gar nicht'],
            'encryption stuck' => ['https', 'fwrite($c, "\\x05\\x00\\x00\\x01\\0\\0\\0\\0\\0\\0"); fread($c, 1);', 'MTU = 1280'],
        ];
    }

    #[DataProvider('answers')]
    public function test_it_names_the_step_that_fails(string $scheme, string $answer, string $expected): void
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); fread($c, 3); fwrite($c, "\x05\x00"); fread($c, 100); '.$answer;
        $server = new Process([PHP_BINARY, '-r', $code]);
        $server->start();
        $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));

        $explanation = VpnProbe::explain($scheme.'://192.168.10.250:5001/x', (int) str(trim($server->getOutput()))->afterLast(':')->value());
        $server->stop(0);

        $this->assertStringContainsString($expected, (string) $explanation);
    }

    public function test_without_a_running_vpn_there_is_nothing_to_add(): void
    {
        $this->assertNull(VpnProbe::explain('https://192.168.10.250:5001', 1));
    }
}
