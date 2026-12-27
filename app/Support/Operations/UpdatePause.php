<?php

namespace App\Support\Operations;

/**
 * The deploy sets a flag while it replaces the files: a scheduled job started in those seconds finds
 * half of the new code and fails. The jobs run again the next time they are due.
 */
class UpdatePause
{
    /** A deploy that broke off must not stop the jobs for good. */
    private const MAX_MINUTES = 15;

    public static function path(): string
    {
        return storage_path('framework/updating');
    }

    public static function active(): bool
    {
        clearstatcache(true, self::path());
        $since = @filemtime(self::path());

        return $since !== false && $since > now()->subMinutes(self::MAX_MINUTES)->getTimestamp();
    }
}
