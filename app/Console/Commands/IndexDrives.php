<?php

namespace App\Console\Commands;

use App\Models\NetworkDrive;
use App\Support\Drives\DriveIndexer;
use App\Support\Modules\ModuleAccess;
use Illuminate\Console\Command;

/**
 * Updates the search index of the network drives in short slices.
 */
class IndexDrives extends Command
{
    protected $signature = 'drives:index {--seconds=240 : How long this run may take}';

    protected $description = 'Update the search index of the network drives (names and document texts)';

    public function handle(DriveIndexer $indexer): int
    {
        $end = now()->addSeconds((int) $this->option('seconds'));
        // The drive that waited longest comes first, and every drive gets its share of the time.
        $drives = NetworkDrive::where('type', '!=', 'google')->with('user')->orderBy('indexed_at')->get()
            ->filter(fn (NetworkDrive $drive) => ModuleAccess::allows($drive->user, 'drives'))->values();

        foreach ($drives as $index => $drive) {
            $share = max(5, (int) (now()->diffInSeconds($end, false) / ($drives->count() - $index)));
            $result = $indexer->run($drive, now()->addSeconds($share));
            $this->line('Drive #'.$drive->id.': '.$result['listed'].' folder(s), '.$result['read'].' document(s) read'.($result['complete'] ? '' : ', to be continued'));
        }

        return self::SUCCESS;
    }
}
