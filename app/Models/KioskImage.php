<?php

namespace App\Models;

use App\Support\Kiosk\FamilyScreen;
use Database\Factories\KioskImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * A photo that takes its turn behind the family screen.
 *
 * @property int $id
 * @property int $household_id
 * @property ?int $created_by
 * @property string $path
 */
#[Fillable(['household_id', 'created_by', 'path'])]
class KioskImage extends Model
{
    /** @use HasFactory<KioskImageFactory> */
    use HasFactory;

    public const DISK = 'local';

    /** Large enough for a tablet, small enough for its memory. */
    private const MAX_WIDTH = 2000;

    protected static function booted(): void
    {
        static::deleted(fn (KioskImage $image) => Storage::disk(self::DISK)->delete($image->path));
    }

    public static function store(UploadedFile $upload, int $householdId, int $userId): self
    {
        abort_if(self::where('household_id', $householdId)->count() >= FamilyScreen::MAX_IMAGES, 422, __('There are already :count photos.', ['count' => FamilyScreen::MAX_IMAGES]));

        $picture = (new ImageManager(new Driver))->read($upload->getRealPath());
        $path = sprintf('kiosk/%d/%s.jpg', $householdId, Str::uuid());
        Storage::disk(self::DISK)->put($path, (string) $picture->orient()->scaleDown(self::MAX_WIDTH, self::MAX_WIDTH)->toJpeg(80));

        return self::create(['household_id' => $householdId, 'created_by' => $userId, 'path' => $path]);
    }
}
