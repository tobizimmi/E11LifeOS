<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\ProtectedCollections;
use App\Support\Security\Vault;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protected areas (App\Support\Security\Vault): on a device the member did not approve, or without
 * Face ID or the password within the last 15 minutes, pages lead to the lock page, everything else
 * (Livewire, pictures, the app) gets 423 – or 403 where the app installation is not approved.
 */
class RequireVault
{
    /** Attribute of the request: it shows something of a protected area although its page is none. */
    public const SHOWN = 'vault.shown';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! Vault::on($user)) {
            return $next($request);
        }

        $snapshots = $this->snapshots();
        $names = array_filter([(string) $request->route()?->getName(), ...$this->components($snapshots), ...(ProtectedCollections::areIn($request, $snapshots) ? [ProtectedCollections::NAME] : [])], fn (string $name): bool => Vault::areaOf($name) !== null);

        if ($names === []) {
            $response = $next($request);

            // An open page with something of a protected area in it (NoteMarkdown): not to be kept either.
            if (request()->attributes->get(self::SHOWN) === true) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }

            return $response;
        }

        $trusted = Vault::trusted($user);
        $confirm = collect($names)->contains(fn (string $name): bool => Vault::needsConfirmation($name));

        if (! $trusted || ($confirm && ! Vault::confirmed())) {
            return $this->refuse($trusted, Vault::isSetUp($user));
        }

        Vault::touch($user);
        $response = $next($request);

        // Neither the browser nor the back button may show it again later.
        if ($confirm) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    private function refuse(bool $trusted, bool $isSetUp): Response
    {
        $request = request();

        if ($request->is('api/*')) {
            return response()->json($trusted
                ? ['success' => false, 'error' => __('Please confirm your password to open this area.'), 'confirmation_required' => true]
                : ['success' => false, 'error' => ! $isSetUp ? __('Please set up the protected areas in the browser first: Profile, “Login & security”.') : __('This device is not approved for protected areas yet. Allow it in the browser under Profile, “Login & security”.'), 'device_not_trusted' => true], $trusted ? 423 : 403)
                ->header('Cache-Control', 'no-store');
        }

        // Livewire runs this on a copy of the page's request and only passes on what is thrown.
        if (self::isLivewire()) {
            throw new HttpResponseException(response()->json(['message' => __('Please confirm that it is you.')], 423));
        }

        // Pictures and requests of scripts must not become the page to return to.
        if ($request->expectsJson() || ! in_array($request->header('Sec-Fetch-Dest', 'document'), ['document', 'iframe', 'empty'], true)) {
            return response()->json(['message' => __('Please confirm that it is you.')], 423)->header('Cache-Control', 'no-store');
        }

        return redirect()->guest(route('vault.unlock'));
    }

    private static function isLivewire(): bool
    {
        return request()->hasHeader('X-Livewire') || is_array(request()->input('components'));
    }

    /**
     * The Livewire components of an update request: some belong to an area although their page does not.
     *
     * @param  list<array<string, mixed>>  $snapshots
     * @return list<string>
     */
    private function components(array $snapshots): array
    {
        return array_values(array_filter(array_map(fn (array $snapshot): mixed => data_get($snapshot, 'memo.name'), $snapshots), is_string(...)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshots(): array
    {
        if (! self::isLivewire()) {
            return [];
        }

        return collect((array) request()->input('components'))
            ->map(fn (mixed $component): mixed => is_array($component) && is_string($component['snapshot'] ?? null) ? json_decode($component['snapshot'], true) : null)
            ->filter(fn (mixed $snapshot): bool => is_array($snapshot))->values()->all();
    }
}
