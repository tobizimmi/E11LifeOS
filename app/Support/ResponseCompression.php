<?php

namespace App\Support;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Sends pages and data compressed (about a tenth of the size), which counts most on the road: the
 * app's own server does not compress, and the web server in front leaves responses with an encoding
 * alone. Downloads and streams pass unchanged. Session cookies are SameSite=Lax, so another site
 * cannot probe compressed pages of a signed-in member (BREACH).
 *
 * Runs on RequestHandled as the last listener and not as a middleware: Livewire adds its script to
 * the finished page on the same event and could not do so any more in a compressed one.
 */
class ResponseCompression
{
    private const MIN_BYTES = 1400;

    private const TYPES = '#^(text/|application/(json|javascript|xml|manifest\+json)|image/svg)#i';

    public function handle(RequestHandled $event): void
    {
        /** @var SymfonyResponse $response Any kind, also downloads and streams. */
        $response = $event->response;

        if (! ($response instanceof Response || $response instanceof JsonResponse) || $response->headers->has('Content-Encoding')
            || ! in_array('gzip', $event->request->getEncodings(), true) || preg_match(self::TYPES, (string) $response->headers->get('Content-Type', 'text/html')) !== 1) {
            return;
        }

        $content = (string) $response->getContent();
        $packed = strlen($content) >= self::MIN_BYTES ? gzencode($content, 5) : false;

        if ($packed === false) {
            return;
        }

        // Set directly: setContent() of the framework would convert or decode the text again.
        (function () use ($packed): void {
            $this->content = $packed;
        })->call($response);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) strlen($packed));
        $response->setVary('Accept-Encoding', false);
    }
}
