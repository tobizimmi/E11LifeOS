<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A picture of a property. Starred ones are meant for an ad, one is the cover.
 *
 * @property string $section
 * @property ?string $room
 * @property ?Carbon $taken_on
 * @property int $size
 */
#[Fillable(['real_estate_id', 'unit_id', 'created_by', 'section', 'room', 'note', 'taken_on', 'path', 'thumb_path', 'size', 'starred', 'is_cover'])]
#[Hidden(['path', 'thumb_path'])]
class RealEstatePhoto extends Model
{
    /**
     * Private, encrypted disk.
     */
    public const DISK = 'secure';

    public const BEFORE = 'before';

    public const SITE = 'site';

    public const PIPES = 'pipes';

    public const AFTER = 'after';

    public const OTHER = 'other';

    public const SECTIONS = [self::BEFORE, self::SITE, self::PIPES, self::AFTER, self::OTHER];

    protected function casts(): array
    {
        return ['taken_on' => 'date', 'size' => 'integer', 'starred' => 'boolean', 'is_cover' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn (RealEstatePhoto $photo) => Storage::disk(self::DISK)->delete([$photo->path, $photo->thumb_path]));
    }

    /**
     * @return array<string, string>
     */
    public static function sectionLabels(): array
    {
        return [self::BEFORE => __('Before the work'), self::SITE => __('Building site'), self::PIPES => __('Pipes and cables'), self::AFTER => __('Work finished'), self::OTHER => __('Other')];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return BelongsTo<RealEstateUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class);
    }

    /**
     * Flat and room, e.g. "Erdgeschoss · Bad".
     */
    public function place(): string
    {
        return implode(' · ', array_filter([$this->unit?->name, $this->room]));
    }
}
