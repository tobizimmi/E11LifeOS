<?php

namespace App\Models;

use Database\Factories\DriveFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An entry of the search index of a network drive (see App\Support\Drives\DriveIndexer).
 *
 * @property int $id
 * @property int $network_drive_id
 * @property string $name
 * @property string $path
 * @property string $path_hash
 * @property bool $is_dir
 * @property ?int $size
 * @property ?Carbon $modified_at
 * @property ?Carbon $seen_at
 * @property ?Carbon $listed_at
 * @property ?string $content_state null (still to read), done, skipped or failed
 * @property ?string $content
 * @property-read NetworkDrive $drive
 */
#[Fillable(['network_drive_id', 'name', 'path', 'path_hash', 'is_dir', 'size', 'modified_at', 'seen_at', 'listed_at', 'content_state', 'content'])]
class DriveFile extends Model
{
    /** @use HasFactory<DriveFileFactory> */
    use HasFactory;

    /** Words the full-text index of MySQL never contains. */
    private const STOPWORDS = ['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'is_dir' => 'boolean',
            'size' => 'integer',
            'modified_at' => 'datetime',
            'seen_at' => 'datetime',
            'listed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<NetworkDrive, $this>
     */
    public function drive(): BelongsTo
    {
        return $this->belongsTo(NetworkDrive::class, 'network_drive_id');
    }

    /**
     * Every word must occur in the path or inside the document (there from the start of a word).
     *
     * @param  Builder<DriveFile>  $query
     */
    public function scopeMatching(Builder $query, string $term): void
    {
        $words = array_slice(preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [''], 0, 6);
        $fullText = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        foreach ($words as $word) {
            $like = '%'.str_replace(['|', '%', '_'], ['||', '|%', '|_'], $word).'%';
            $tokens = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $word) ?: [], fn (string $token) => mb_strlen($token) >= 3 && ! in_array($token, self::STOPWORDS, true));

            $query->where(function (Builder $query) use ($like, $tokens, $fullText) {
                $query->whereRaw("LOWER(drive_files.path) LIKE ? ESCAPE '|'", [$like]);

                if (! $fullText) {
                    $query->orWhereRaw("LOWER(drive_files.content) LIKE ? ESCAPE '|'", [$like]);
                } elseif ($tokens !== []) {
                    $query->orWhereFullText('content', implode(' ', array_map(fn (string $token) => '+'.$token.'*', $tokens)), ['mode' => 'boolean']);
                }
            });
        }
    }
}
