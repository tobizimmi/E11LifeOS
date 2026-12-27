<?php

namespace App\Support\Backup;

/**
 * Only one backup at a time, and whether one is really running. The operating system lets go of the
 * lock when the process ends – also after a restart of the server, when nobody could clean up.
 */
class BackupLock
{
    /** @var resource|null */
    private static $handle = null;

    public static function acquire(): bool
    {
        $handle = fopen(self::path(), 'c');

        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            return false;
        }

        self::$handle = $handle;

        return true;
    }

    public static function release(): void
    {
        if (self::$handle !== null) {
            fclose(self::$handle);
            self::$handle = null;
        }
    }

    public static function isHeld(): bool
    {
        $handle = @fopen(self::path(), 'c');

        if ($handle === false) {
            return false;
        }

        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return ! $free;
    }

    private static function path(): string
    {
        return storage_path('framework/backup.lock');
    }
}
