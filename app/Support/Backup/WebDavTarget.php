<?php

namespace App\Support\Backup;

use App\Support\Vpn;
use App\Support\VpnProbe;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Uploads backups to a WebDAV folder (Hetzner Storage Box, Nextcloud, many NAS) and removes
 * old copies there.
 */
class WebDavTarget
{
    public function __construct(private string $url, private ?string $username, private ?string $password) {}

    public static function fromConfig(): ?self
    {
        $url = config('backup.remote_url');

        return filled($url) ? new self(rtrim((string) $url, '/').'/', config('backup.remote_username'), config('backup.remote_password')) : null;
    }

    public function upload(string $path, string $name): void
    {
        $response = $this->request()->timeout(900)
            ->withBody(Utils::streamFor(fopen($path, 'rb')), 'application/octet-stream')
            ->put($this->url.rawurlencode($name))
            ->throw();

        // A redirect (e.g. to a sign-in page) is no error for the client, but nothing was stored.
        throw_unless($response->successful(), RuntimeException::class, 'HTTP '.$response->status());
    }

    /**
     * Deletes the oldest backup copies beyond $keep; returns how many.
     */
    public function prune(int $keep, string $prefix = 'e11lifeos-2', string $ending = '.zip.enc'): int
    {
        $response = $this->request()->withHeaders(['Depth' => '1'])->send('PROPFIND', $this->url)->throw();
        preg_match_all('#<(?:[a-z0-9]+:)?href>([^<]*'.preg_quote($prefix, '#').'[^<]*'.preg_quote($ending, '#').')</(?:[a-z0-9]+:)?href>#i', $response->body(), $matches);
        $names = collect($matches[1])->map(fn (string $href) => rawurldecode(basename($href)))->unique()->sort()->values();
        $old = $names->slice(0, max(0, $names->count() - $keep));

        foreach ($old as $name) {
            $this->request()->delete($this->url.rawurlencode($name));
        }

        return $old->count();
    }

    /**
     * Writes a tiny file into the folder and removes it again, so that a wrong address, login or
     * right shows at once and not only with the next backup.
     *
     * @return array{ok: bool, message: string, hints: list<string>}
     */
    public function test(): array
    {
        $file = $this->url.'e11lifeos-test.txt';

        try {
            $response = $this->request()->withBody('E11LifeOS', 'text/plain')->put($file);
        } catch (ConnectionException $exception) {
            return [
                'ok' => false,
                'message' => __('The folder cannot be reached: :message', ['message' => Str::limit($exception->getMessage(), 200)]),
                'hints' => Vpn::routes($this->url) ? array_values(array_filter([VpnProbe::explain($this->url), ...Vpn::diagnose($this->url, Vpn::tunnelState())])) : [],
            ];
        }

        $status = $response->status();

        if ($response->successful()) {
            $this->request()->delete($file);

            return ['ok' => true, 'message' => __('The folder works: a test file was written and removed again.'), 'hints' => []];
        }

        return ['ok' => false, 'message' => match (true) {
            $status === 401 => __('User name or password is wrong (HTTP 401).'),
            $status === 403 => __('This user may not write into the folder (HTTP 403).'),
            in_array($status, [404, 409], true) => __('The folder does not exist there (HTTP :status). Check the name, upper and lower case count.', ['status' => $status]),
            $status === 507 => __('No space left in the folder (HTTP 507).'),
            default => __('There is an answer, but not from a WebDAV folder (HTTP :status). Check the port and the path.', ['status' => $status]),
        }, 'hints' => []];
    }

    /**
     * Devices at home have a certificate no server can check. Through the VPN the address is certain
     * and the way encrypted, so it is accepted there – never for an address on the internet.
     */
    private function request(): PendingRequest
    {
        $request = Http::timeout(60)->connectTimeout(20)->withoutRedirecting()
            ->withOptions(Vpn::httpOptions($this->url) + (Vpn::routes($this->url) ? ['verify' => false] : []));

        return filled($this->username) ? $request->withBasicAuth((string) $this->username, (string) $this->password) : $request;
    }
}
