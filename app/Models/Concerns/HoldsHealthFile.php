<?php

namespace App\Models\Concerns;

use App\Models\HealthDocument;
use Illuminate\Support\Facades\Storage;

/**
 * An encrypted file of the health area: the first one of a finding or a further one.
 */
trait HoldsHealthFile
{
    protected static function bootHoldsHealthFile(): void
    {
        static::deleted(fn (self $record) => Storage::disk(HealthDocument::DISK)->delete($record->path));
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
