<?php

namespace App\Support\Backup;

use App\Support\DatabaseDump;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Between two nightly backups the database alone is kept every two hours, for two days: small,
 * quick, and at most two hours are missing after a failure.
 */
class DatabaseSnapshots
{
    public const KEEP = 24;

    public const PREFIX = 'e11lifeos-db-';

    /**
     * Writes one and removes the oldest; returns its path.
     */
    public static function take(): string
    {
        $directory = self::directory();
        File::ensureDirectoryExists($directory);
        File::delete(File::glob($directory.'/'.self::PREFIX.'*.part'));

        $path = $directory.'/'.self::PREFIX.now()->format('Y-m-d-His').'.sql.gz';
        $dump = (string) tempnam(sys_get_temp_dir(), 'e11-db-');

        try {
            DatabaseDump::toFile($dump);
            self::compress($dump, $path.'.part');
            // Only a complete one gets its name.
            rename($path.'.part', $path);
        } catch (Throwable $exception) {
            File::delete($path.'.part');

            throw $exception;
        } finally {
            File::delete($dump);
        }

        collect(self::all())->slice(self::KEEP)->each(fn (string $old) => File::delete($old));

        return $path;
    }

    /**
     * @return list<string> newest first
     */
    public static function all(): array
    {
        return collect(File::glob(self::directory().'/'.self::PREFIX.'*.sql.gz'))->sortDesc()->values()->all();
    }

    private static function directory(): string
    {
        return rtrim((string) config('backup.path'), '/').'/database';
    }

    private static function compress(string $from, string $to): void
    {
        [$in, $out] = [fopen($from, 'rb'), gzopen($to, 'wb6')];

        if ($in === false || $out === false) {
            throw new RuntimeException("Cannot write {$to}.");
        }

        while (! feof($in)) {
            $part = (string) fread($in, 1 << 20);

            if ($part !== '' && gzwrite($out, $part) !== strlen($part)) {
                throw new RuntimeException("Cannot write {$to}, no space left?");
            }
        }

        fclose($in);
        gzclose($out);
    }
}
