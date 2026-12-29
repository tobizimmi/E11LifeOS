<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupEncryption;
use App\Support\Backup\BackupLock;
use App\Support\Backup\DatabaseSnapshots;
use App\Support\Backup\WebDavTarget;
use App\Support\Operations\AdminAlert;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

#[Signature('backup:database')]
#[Description('Keeps the database between the nightly backups (every two hours via the scheduler, for two days)')]
class SnapshotDatabase extends Command
{
    public function handle(): int
    {
        if (! BackupLock::acquire()) {
            $this->warn('Another backup is running already.');

            return self::SUCCESS;
        }

        @ini_set('memory_limit', '-1');

        try {
            $path = DatabaseSnapshots::take();
            $this->copyOffServer($path);
            $this->info(basename($path).' ('.round((int) filesize($path) / 1048576, 1).' MB)');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            AdminAlert::send('database-snapshot', __('The database could not be backed up'), $exception->getMessage(), 60 * 12);
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            BackupLock::release();
        }
    }

    private function copyOffServer(string $path): void
    {
        $target = WebDavTarget::fromConfig();

        if ($target === null || blank(config('backup.encryption_password'))) {
            return;
        }

        $encrypted = $path.'.enc';

        try {
            BackupEncryption::encrypt($path, $encrypted, (string) config('backup.encryption_password'));
            $target->upload($encrypted, basename($encrypted));
            $target->prune(DatabaseSnapshots::KEEP, DatabaseSnapshots::PREFIX, '.sql.gz.enc');
        } finally {
            File::delete($encrypted);
        }
    }
}
