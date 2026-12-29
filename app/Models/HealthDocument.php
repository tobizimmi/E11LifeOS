<?php

namespace App\Models;

use App\Models\Concerns\HoldsHealthFile;
use Database\Factories\HealthDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A finding, lab result or doctor's letter of a health profile. The file and all texts are stored
 * encrypted and only visible to the member; nothing of it goes to paperless or to the AI.
 */
#[Fillable(['user_id', 'health_profile_id', 'health_entry_id', 'kind', 'title', 'doctor', 'notes', 'document_on', 'path', 'original_name', 'mime_type', 'size'])]
#[Hidden(['path'])]
class HealthDocument extends Model
{
    /** @use HasFactory<HealthDocumentFactory> */
    use HasFactory, HoldsHealthFile;

    public const DISK = 'secure';

    /** Folder on the disk; below it one per member. */
    public const FOLDER = 'health';

    /** Upload limit in kilobytes. */
    public const MAX_KILOBYTES = 20480;

    /** No HTML or SVG, which a browser could run as a page. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'docx', 'zip'];

    public const KINDS = ['finding', 'lab', 'letter', 'imaging', 'prescription', 'other'];

    protected static function booted(): void
    {
        // One by one: their files go with them (the foreign key would only remove the rows).
        static::deleting(fn (HealthDocument $document) => $document->files()->get()->each->delete());
    }

    protected function casts(): array
    {
        return [
            'title' => 'encrypted',
            'doctor' => 'encrypted',
            'notes' => 'encrypted',
            'original_name' => 'encrypted',
            'document_on' => 'date',
            'size' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [
            'finding' => __('Finding'),
            'lab' => __('Lab results'),
            'letter' => __('Doctor’s letter'),
            'imaging' => __('X-ray, MRI, ultrasound'),
            'prescription' => __('Prescription'),
            'other' => __('Other'),
        ];
    }

    /**
     * The files after the first one.
     *
     * @return HasMany<HealthDocumentFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(HealthDocumentFile::class)->orderBy('id');
    }

    /**
     * All files in order; the first one is the document itself and has the number 0.
     *
     * @return array<int, HealthDocument|HealthDocumentFile>
     */
    public function allFiles(): array
    {
        return [0 => $this] + $this->files->keyBy('id')->all();
    }

    /**
     * @return BelongsTo<HealthProfile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(HealthProfile::class, 'health_profile_id');
    }

    /**
     * @return BelongsTo<HealthEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(HealthEntry::class, 'health_entry_id');
    }
}
