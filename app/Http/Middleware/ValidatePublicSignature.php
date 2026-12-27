<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "signed": links are signed with their public address (APP_URL with its path), but
 * behind the proxy the request shows an internal one, so Laravel's own check refused every link.
 */
class ValidatePublicSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (URL::hasValidSignature($request) || $this->isValidInPublic($request)) {
            return $next($request);
        }

        throw new InvalidSignatureException;
    }

    private function isValidInPublic(Request $request): bool
    {
        if (! app()->environment(['production', 'staging'])) {
            return false;
        }

        // The query stays exactly as it came: the signature covers it letter by letter.
        $query = (string) $request->server('QUERY_STRING');
        $public = Request::create(ApplyUrlPrefix::publicUrl($request->url()).($query !== '' ? '?'.$query : ''), $request->method());
        $public->server->set('QUERY_STRING', $query);

        return URL::hasValidSignature($public);
    }
}
