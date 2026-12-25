<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;
use ZipArchive;

/**
 * The picture folder of a property. Pictures are stored smaller and without the place they were taken.
 */
class EstatePhotos
{
    public const MAX_PER_PROPERTY = 500;

    /**
     * Upload limit in KB.
     */
    public const MAX_KILOBYTES = 12288;

    private const MAX_SIDE = 2000;

    private const THUMB_SIDE = 480;

    private const MAX_PIXELS = 60_000_000;

    // ── Saving ───────────────────────────────────────────────────────────

    /**
     * Rules for section, flat, room and the rest; $prefix as in "form.".
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(RealEstate $realEstate, string $prefix = ''): array
    {
        return [
            $prefix.'section' => ['required', Rule::in(RealEstatePhoto::SECTIONS)],
            $prefix.'unit_id' => ['nullable', 'integer', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $realEstate->id)],
            $prefix.'room' => ['nullable', 'string', 'max:80'],
            $prefix.'note' => ['nullable', 'string', 'max:500'],
            $prefix.'taken_on' => ['nullable', 'date', 'after:1900-01-01', 'before:tomorrow'],
        ];
    }

    /**
     * @param  array{section: string, unit_id?: int|string|null, room?: ?string, note?: ?string, taken_on?: ?string}  $details
     */
    public static function store(RealEstate $realEstate, UploadedFile $file, array $details, User $user, string $field = 'photo'): RealEstatePhoto
    {
        if ($realEstate->photos()->count() >= self::MAX_PER_PROPERTY) {
            throw ValidationException::withMessages([$field => __('At most :count pictures per property.', ['count' => self::MAX_PER_PROPERTY])]);
        }

        $path = (string) $file->getRealPath();
        [$width, $height] = @getimagesize($path) ?: [0, 0];

        if ($width * $height > self::MAX_PIXELS) {
            throw ValidationException::withMessages([$field => __('This picture is too large.')]);
        }

        $taken = self::takenOn($path);

        try {
            $manager = new ImageManager(new Driver);
            $large = (string) $manager->read($path)->orient()->scaleDown(self::MAX_SIDE, self::MAX_SIDE)->toJpeg(82);
            $small = (string) $manager->read($large)->scaleDown(self::THUMB_SIDE, self::THUMB_SIDE)->toJpeg(75);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => __('This picture could not be read.')]);
        }

        $base = sprintf('real-estate/photos/%d/%s', $realEstate->id, Str::uuid());
        Storage::disk(RealEstatePhoto::DISK)->put($base.'.jpg', $large);
        Storage::disk(RealEstatePhoto::DISK)->put($base.'-klein.jpg', $small);

        return $realEstate->photos()->create(self::clean($details) + [
            'taken_on' => $taken ?? today()->toDateString(), 'created_by' => $user->id,
            'path' => $base.'.jpg', 'thumb_path' => $base.'-klein.jpg', 'size' => strlen($large) + strlen($small),
        ]);
    }

    /**
     * Empty fields as null, no day unless one is given.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function clean(array $details): array
    {
        $text = fn (string $key): ?string => Str::squish((string) ($details[$key] ?? '')) ?: null;
        $clean = ['section' => $details['section'], 'unit_id' => ($details['unit_id'] ?? null) ? (int) $details['unit_id'] : null, 'room' => $text('room'), 'note' => $text('note')];

        return ($details['taken_on'] ?? null) ? $clean + ['taken_on' => $details['taken_on']] : $clean;
    }

    /**
     * There is one cover per property; the same picture again takes it back.
     */
    public static function toggleCover(RealEstatePhoto $photo): void
    {
        $cover = ! $photo->is_cover;
        RealEstatePhoto::where('real_estate_id', $photo->real_estate_id)->where('is_cover', true)->update(['is_cover' => false]);
        $photo->refresh()->update(['is_cover' => $cover]);
    }

    /**
     * The day the camera has noted in the file.
     */
    private static function takenOn(string $path): ?string
    {
        if (! function_exists('exif_read_data')) {
            return null;
        }

        $exif = @exif_read_data($path);
        $value = is_array($exif) ? (string) ($exif['DateTimeOriginal'] ?? $exif['DateTime'] ?? '') : '';

        if (! preg_match('/^(\d{4}):(\d{2}):(\d{2})/', $value, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        $day = Carbon::create((int) $parts[1], (int) $parts[2], (int) $parts[3]);

        return $day->year > 1970 && $day->lte(today()) ? $day->toDateString() : null;
    }

    // ── Views ────────────────────────────────────────────────────────────

    /**
     * Pictures grouped for the view: all of them by section, a section by flat and room.
     *
     * @param  string  $view  "all", "starred" or a section
     * @return list<array{title: string, photos: Collection<int, RealEstatePhoto>}>
     */
    public static function groups(RealEstate $realEstate, string $view, ?int $unitId = null): array
    {
        $photos = self::of($realEstate, $unitId);

        if (in_array($view, RealEstatePhoto::SECTIONS, true)) {
            $photos = $photos->where('section', $view);
        } elseif ($view === 'starred') {
            return $photos->where('starred', true)->isEmpty() ? [] : [['title' => __('Chosen for the ad'), 'photos' => $photos->where('starred', true)->values()]];
        } else {
            return array_values(array_filter(array_map(fn (string $section, string $label): array => ['title' => $label, 'photos' => $photos->where('section', $section)->values()], array_keys(RealEstatePhoto::sectionLabels()), RealEstatePhoto::sectionLabels()), fn (array $group): bool => $group['photos']->isNotEmpty()));
        }

        return array_values($photos->groupBy(fn (RealEstatePhoto $photo): string => $photo->place())->sortKeys(SORT_NATURAL | SORT_FLAG_CASE)
            ->sortBy(fn (Collection $group, string|int $place): int => $place === '' ? 1 : 0)
            ->map(fn (Collection $group, string|int $place): array => ['title' => $place === '' ? __('Without a room') : (string) $place, 'photos' => $group->values()])->all());
    }

    /**
     * Rooms with pictures from before and after the renovation.
     *
     * @return list<array{title: string, before: Collection<int, RealEstatePhoto>, after: Collection<int, RealEstatePhoto>}>
     */
    public static function comparisons(RealEstate $realEstate, ?int $unitId = null): array
    {
        return array_values(self::of($realEstate, $unitId)->whereIn('section', [RealEstatePhoto::BEFORE, RealEstatePhoto::AFTER])
            ->filter(fn (RealEstatePhoto $photo): bool => $photo->place() !== '')
            ->groupBy(fn (RealEstatePhoto $photo): string => Str::lower($photo->place()))->sortKeys(SORT_NATURAL)
            ->map(fn (Collection $group): array => ['title' => $group->first()->place(), 'before' => $group->where('section', RealEstatePhoto::BEFORE)->values(), 'after' => $group->where('section', RealEstatePhoto::AFTER)->values()])
            ->filter(fn (array $pair): bool => $pair['before']->isNotEmpty() && $pair['after']->isNotEmpty())->all());
    }

    /**
     * How many pictures each view has.
     *
     * @return array<string, int>
     */
    public static function counts(RealEstate $realEstate, ?int $unitId = null): array
    {
        $photos = self::of($realEstate, $unitId);
        $counts = ['all' => $photos->count()];

        foreach (RealEstatePhoto::SECTIONS as $section) {
            $counts[$section] = $photos->where('section', $section)->count();
        }

        return $counts + ['compare' => count(self::comparisons($realEstate, $unitId)), 'starred' => $photos->where('starred', true)->count()];
    }

    /**
     * Rooms already used, followed by common ones.
     *
     * @return list<string>
     */
    public static function rooms(RealEstate $realEstate): array
    {
        $used = $realEstate->photos->pluck('room')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        $common = [__('Kitchen'), __('Bathroom'), __('Living room'), __('Bedroom'), __('Hallway'), __('Basement'), __('Attic'), __('Roof'), __('Facade'), __('Garden')];

        return array_values(array_unique([...$used, ...$common]));
    }

    /**
     * Newest day first.
     *
     * @return Collection<int, RealEstatePhoto>
     */
    private static function of(RealEstate $realEstate, ?int $unitId): Collection
    {
        $realEstate->loadMissing('photos.unit');

        return $realEstate->photos->toBase()->when($unitId, fn (Collection $photos) => $photos->where('unit_id', $unitId))
            ->sortBy([fn (RealEstatePhoto $a, RealEstatePhoto $b): int => [$b->taken_on?->toDateString(), $b->id] <=> [$a->taken_on?->toDateString(), $a->id]])->values();
    }

    // ── Download ─────────────────────────────────────────────────────────

    /**
     * The pictures as one ZIP with names that say what they show; the path of a temporary file.
     *
     * @param  iterable<RealEstatePhoto>  $photos
     */
    public static function archive(iterable $photos): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'photos');
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500);
        $disk = Storage::disk(RealEstatePhoto::DISK);
        $number = 0;

        foreach ($photos as $photo) {
            $content = $disk->exists($photo->path) ? $disk->get($photo->path) : null;

            if ($content !== null) {
                $name = Str::slug($photo->place() ?: RealEstatePhoto::sectionLabels()[$photo->section], '-', 'de') ?: 'bild';
                $zip->addFromString(sprintf('%02d-%s.jpg', ++$number, $name), $content);
            }
        }

        if ($number === 0) {
            $zip->addFromString('leer.txt', __('No pictures.'));
        }

        $zip->close();

        return $path;
    }
}
