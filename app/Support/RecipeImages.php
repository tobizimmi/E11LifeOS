<?php

namespace App\Support;

use App\Models\Recipe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use RuntimeException;
use Throwable;

/**
 * Stores recipe photos downscaled (max. 1600 px) as JPEG on the private disk.
 */
class RecipeImages
{
    public const MAX_SIZE = 1600;

    /** The largest edge the AI reads in full; smaller copies cost it the small print, such as amounts. */
    public const MAX_AI_SIZE = 2576;

    private const MAX_PIXELS = 80_000_000;

    /**
     * @param  UploadedFile|string  $image  An upload or raw image bytes (e.g. from the import).
     * @return string Path on Recipe::IMAGE_DISK.
     */
    public static function store(UploadedFile|string $image, int $householdId): string
    {
        $decoded = self::decode($image);

        $path = sprintf('recipes/%d/%s.jpg', $householdId, Str::uuid());
        Storage::disk(Recipe::IMAGE_DISK)->put(
            $path,
            (string) $decoded->orient()->scaleDown(self::MAX_SIZE, self::MAX_SIZE)->toJpeg(82),
        );

        return $path;
    }

    /**
     * Only real pictures of a size the server can hold: the bytes may come from any page or file, and
     * the library would also take a path or a tiny file that unpacks to a huge picture.
     */
    private static function decode(UploadedFile|string $image): ImageInterface
    {
        $bytes = $image instanceof UploadedFile ? (string) file_get_contents($image->getRealPath()) : $image;
        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException('not a picture or too big');
        }

        return (new ImageManager(new Driver))->read($bytes);
    }

    /**
     * Photo or screenshot prepared for the Claude API: JPEG, long edge at most MAX_AI_SIZE, turned the
     * right way round and without the place and camera noted in the file.
     *
     * @param  UploadedFile|string  $image  An upload or raw image bytes.
     * @return array{data: string, mediaType: string}
     */
    public static function forAi(UploadedFile|string $image): array
    {
        try {
            $decoded = self::decode($image);
        } catch (Throwable $exception) {
            throw new RecipeAiException(__('This picture could not be read. Use a JPEG or PNG, for example a screenshot.'), previous: $exception);
        }

        return ['data' => (string) $decoded->orient()->scaleDown(self::MAX_AI_SIZE, self::MAX_AI_SIZE)->toJpeg(90), 'mediaType' => 'image/jpeg'];
    }

    /**
     * Copies a stored photo (e.g. when duplicating a recipe); null if it is missing.
     */
    public static function copy(?string $path, int $householdId): ?string
    {
        $disk = Storage::disk(Recipe::IMAGE_DISK);

        if (! $path || ! $disk->exists($path)) {
            return null;
        }

        $copy = sprintf('recipes/%d/%s.jpg', $householdId, Str::uuid());
        $disk->copy($path, $copy);

        return $copy;
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(Recipe::IMAGE_DISK)->delete($path);
        }
    }
}
