<?php

namespace App\Http\Middleware;

use App\Support\Kiosk\KioskLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While the family screen is locked on this device (App\Support\Kiosk\KioskLock), every page leads back to it, and it
 * may only refresh itself and change its view.
 */
class KeepKioskLocked
{
    /** The screen with its photos, unlocking, and the key a smart home dashboard asks for by itself. */
    private const OPEN = ['kiosk.index', 'kiosk.image', 'kiosk.presence', 'kiosk.lock', 'kiosk.unlock', 'vault.options', 'vault.state', 'vault.challenge', 'vault.prove'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! KioskLock::isLocked($request->user()) || $request->routeIs(...self::OPEN)) {
            return $next($request);
        }

        $isLivewire = is_array($request->input('components'));

        if ($isLivewire ? $this->onlyShows((array) $request->input('components')) : $this->isPicture($request)) {
            return $next($request);
        }

        return $isLivewire || $request->expectsJson() || ! $request->isMethod('GET')
            ? response()->json(['message' => __('The family screen is locked.')], 423)
            : redirect()->route('kiosk.index');
    }

    /**
     * @param  array<mixed>  $components
     */
    private function onlyShows(array $components): bool
    {
        foreach ($components as $component) {
            $name = data_get(json_decode((string) data_get($component, 'snapshot'), true), 'memo.name');
            $changes = array_keys((array) data_get($component, 'updates', []));
            $calls = array_column((array) data_get($component, 'calls', []), 'method');

            if (array_diff($calls, ['$refresh', '$commit', '__lazyLoad']) !== [] || array_diff($changes, $name === 'kiosk.index' ? ['view'] : []) !== []) {
                return false;
            }
        }

        return true;
    }

    private function isPicture(Request $request): bool
    {
        return $request->isMethod('GET') && in_array($request->header('Sec-Fetch-Dest'), ['image', 'video', 'audio', 'style', 'script', 'font', 'manifest'], true);
    }
}
