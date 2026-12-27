<?php

namespace App\Support\Paperless;

use RuntimeException;

/**
 * paperless-ngx could not be reached or refused the request.
 */
class PaperlessException extends RuntimeException
{
    /** Not asked at all: paperless just let the app wait in vain (PaperlessClient::PAUSE_SECONDS). */
    public bool $paused = false;

    public static function paused(): self
    {
        $exception = new self(__('paperless did not answer. It is asked again in a minute.'));
        $exception->paused = true;

        return $exception;
    }

    /**
     * Laravel asks this: true = nothing more to log. The failure behind the pause is in the log already.
     */
    public function report(): bool
    {
        return $this->paused;
    }
}
