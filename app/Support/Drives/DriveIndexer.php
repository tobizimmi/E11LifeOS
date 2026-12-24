<?php

namespace App\Support\Drives;

use App\Models\DriveFile;
use App\Models\NetworkDrive;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps the search index of a network drive: walks all folders once a day and reads the text of new
 * and changed documents. Works in slices up to a deadline and continues where it stopped, so large
 * drives never block the scheduler. Google Drive needs no index, it is searched live.
 */
class DriveIndexer
{
    private const MAX_FILES = 200000;

    private const REFRESH_HOURS = 20;

    /** Folders of NAS systems and tools that hold no documents of the member. */
    private const IGNORED = ['@eadir', '#recycle', '#snapshot', '@recycle', '@recently-snapshot', '$recycle.bin', 'system volume information', 'node_modules', 'lost+found'];

    /**
     * @return array{complete: bool, listed: int, read: int}
     */
    public function run(NetworkDrive $drive, CarbonInterface $deadline): array
    {
        $listed = $read = 0;

        if ($drive->isGoogle()) {
            return ['complete' => true, 'listed' => 0, 'read' => 0];
        }

        try {
            $complete = $this->walk($drive, $deadline, $listed);

            if ($drive->search_contents) {
                $complete = $this->readContents($drive, $deadline, $read) && $complete;
            }
        } catch (Throwable $exception) {
            // Not reachable (NAS or VPN off): keep the index as it is and continue next time.
            $drive->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 500)])->save();

            return ['complete' => false, 'listed' => $listed, 'read' => $read];
        }

        return ['complete' => $complete, 'listed' => $listed, 'read' => $read];
    }

    private function walk(NetworkDrive $drive, CarbonInterface $deadline, int &$listed): bool
    {
        $running = $drive->index_started_at !== null && ($drive->indexed_at === null || $drive->indexed_at->lt($drive->index_started_at));

        if (! $running) {
            if ($drive->indexed_at !== null && $drive->indexed_at->gt(now()->subHours(self::REFRESH_HOURS))) {
                return true;
            }

            // The root is listed first; only then the walk counts as started.
            $started = now()->startOfSecond();
            $this->store($drive, $drive->client()->list(), $started);
            $drive->forceFill(['index_started_at' => $started, 'last_checked_at' => now(), 'last_error' => null])->save();
            $listed++;
        }

        $started = $drive->index_started_at;
        $pending = fn () => $drive->files()->where('is_dir', true)->where('seen_at', '>=', $started)
            ->where(fn ($query) => $query->whereNull('listed_at')->orWhere('listed_at', '<', $started));

        while (($folder = $pending()->orderBy('id')->first()) !== null) {
            if (now()->gte($deadline)) {
                return false;
            }

            try {
                $this->store($drive, $drive->files()->count() < self::MAX_FILES ? $drive->client()->list($folder->path) : [], now());
                $listed++;
            } catch (ConnectionException $exception) {
                throw $exception;
            } catch (Throwable) {
                // A single folder without permission: what was known below it stays.
                $prefix = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $folder->path).'/%';
                $drive->files()->whereRaw("path LIKE ? ESCAPE '|'", [$prefix])->update(['seen_at' => now()]);
            }

            $folder->forceFill(['listed_at' => now()])->save();
        }

        $drive->files()->where('seen_at', '<', $started)->delete();
        $drive->forceFill(['indexed_at' => now()->max($started->copy()->addSecond()), 'last_error' => null])->save();

        return true;
    }

    /**
     * @param  list<array{name: string, path: string, is_dir: bool, size: ?int, modified: ?CarbonInterface, type: ?string}>  $entries
     */
    private function store(NetworkDrive $drive, array $entries, CarbonInterface $seenAt): void
    {
        $entries = array_filter($entries, fn (array $entry) => ! str_starts_with($entry['name'], '.')
            && ! in_array(mb_strtolower($entry['name']), self::IGNORED, true)
            && mb_strlen($entry['path']) <= 1000 && mb_strlen($entry['name']) <= 255);

        foreach (array_chunk($entries, 200) as $chunk) {
            $known = $drive->files()->whereIn('path_hash', array_map(fn (array $entry) => sha1($entry['path']), $chunk))
                ->get(['id', 'network_drive_id', 'path_hash', 'is_dir', 'size', 'modified_at'])->keyBy('path_hash');
            $unchanged = [];

            foreach ($chunk as $entry) {
                $hash = sha1($entry['path']);
                $file = $known->get($hash);

                if ($file && $file->is_dir === $entry['is_dir'] && $file->size === $entry['size'] && $file->modified_at?->getTimestamp() === $entry['modified']?->getTimestamp()) {
                    $unchanged[] = $file->id;

                    continue;
                }

                DriveFile::updateOrCreate(['network_drive_id' => $drive->id, 'path_hash' => $hash], [
                    'name' => $entry['name'],
                    'path' => $entry['path'],
                    'is_dir' => $entry['is_dir'],
                    'size' => $entry['size'],
                    'modified_at' => $entry['modified'],
                    'seen_at' => $seenAt,
                    'content_state' => $entry['is_dir'] ? 'skipped' : null,
                ]);
            }

            $drive->files()->whereIn('id', $unchanged)->update(['seen_at' => $seenAt]);
        }
    }

    private function readContents(NetworkDrive $drive, CarbonInterface $deadline, int &$read): bool
    {
        while (($file = $drive->files()->whereNull('content_state')->orderByDesc('modified_at')->orderByDesc('id')->first()) !== null) {
            if (now()->gte($deadline)) {
                return false;
            }

            if (! DriveFileText::supports($file->name) || ($file->size ?? 0) > DriveFileText::MAX_BYTES) {
                $file->forceFill(['content_state' => 'skipped', 'content' => null])->save();

                continue;
            }

            try {
                $content = $this->text($drive, $file);
                $file->forceFill(['content_state' => 'done', 'content' => $content])->save();
                $read++;
            } catch (ConnectionException $exception) {
                throw $exception;
            } catch (Throwable) {
                $file->forceFill(['content_state' => 'failed', 'content' => null])->save();
            }
        }

        return true;
    }

    private function text(NetworkDrive $drive, DriveFile $file): ?string
    {
        $local = tempnam(sys_get_temp_dir(), 'drive-'.Str::random(6));

        try {
            $body = $drive->client()->download($file->path)->toPsrResponse()->getBody();
            $target = fopen($local, 'wb');
            $written = 0;

            while (! $body->eof() && $written <= DriveFileText::MAX_BYTES) {
                $written += (int) fwrite($target, $body->read(256 * 1024));
            }

            fclose($target);

            return $written > DriveFileText::MAX_BYTES ? null : DriveFileText::extract($local, $file->name);
        } finally {
            @unlink($local);
        }
    }
}
