<?php

namespace App\Models;

use Database\Factories\HealthDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A finding, lab result or doctor's letter of a health profile. The file and all texts are stored
 * encrypted and only visible to the member; nothing of it goes to paperless or to the AI.
 */
#[Fillable(['user_id', 'health_profile_id', 'health_entry_id', 'kind', 'title', 'doctor', 'notes', 'document_on', 'path', 'original_name', 'mime_type', 'size'])]
#[Hidden(['path'])]
class HealthDocument extends Model
{
    /** @use HasFactory<HealthDocumentFactory> */
    use HasFactory;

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
        static::deleted(fn (HealthDocument $document) => Storage::disk(self::DISK)->delete($document->path));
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

    /** Pictures and PDFs open in the browser, everything else is downloaded. */
    public function opensInBrowser(): bool
    {
        return in_array($this->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576 ? number_format($this->size / 1048576, 1, ',', '.').' MB' : max(1, (int) round($this->size / 1024)).' KB';
    }
}
