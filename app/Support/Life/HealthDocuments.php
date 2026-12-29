<?php

namespace App\Support\Life;

use App\Models\HealthDocument;
use App\Models\HealthProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Takes in the findings and documents of a health profile, for the browser and the app.
 */
class HealthDocuments
{
    /** Files of one upload. */
    public const MOST_FILES = 10;

    /**
     * Rules for what is noted about a document; the entry must belong to the same profile.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(HealthProfile $profile): array
    {
        return [
            'title' => ['nullable', 'string', 'max:255'],
            'kind' => ['required', Rule::in(HealthDocument::KINDS)],
            'document_on' => ['nullable', 'date', 'before_or_equal:today'],
            'doctor' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'health_entry_id' => ['nullable', 'integer', Rule::exists('health_entries', 'id')->where('health_profile_id', $profile->id)],
        ];
    }

    /**
     * @return list<string>
     */
    public static function fileRules(): array
    {
        return ['file', 'max:'.HealthDocument::MAX_KILOBYTES, 'mimes:'.implode(',', HealthDocument::EXTENSIONS)];
    }

    /**
     * Stores the files encrypted, all or none. Several files with one title are numbered; without a title the name of the file is used.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<string, mixed>  $details  validated with rules()
     * @return list<HealthDocument>
     */
    public static function add(HealthProfile $profile, array $files, array $details): array
    {
        $files = array_values($files);
        $title = trim((string) ($details['title'] ?? ''));
        $stored = [];

        try {
            return DB::transaction(function () use ($profile, $files, $details, $title, &$stored): array {
                $documents = [];

                foreach ($files as $index => $file) {
                    $name = $file->getClientOriginalName();
                    $path = $file->storeAs(HealthDocument::FOLDER.'/'.$profile->user_id, Str::uuid().'.'.self::extension($file), HealthDocument::DISK);

                    if (! is_string($path)) {
                        throw new RuntimeException('The file could not be stored.');
                    }

                    $stored[] = $path;
                    $documents[] = HealthDocument::create(self::attributes($details) + [
                        'user_id' => $profile->user_id,
                        'health_profile_id' => $profile->id,
                        'title' => $title === '' ? (Str::limit(trim(pathinfo($name, PATHINFO_FILENAME)), 255, '') ?: __('Document')) : (count($files) > 1 ? Str::limit($title, 245, '').' ('.($index + 1).')' : $title),
                        'path' => $path,
                        'original_name' => mb_substr($name, 0, 255),
                        'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                        'size' => (int) $file->getSize(),
                    ]);
                }

                return $documents;
            });
        } catch (Throwable $exception) {
            Storage::disk(HealthDocument::DISK)->delete($stored);

            throw $exception;
        }
    }

    /**
     * What is noted about a document, without its title.
     *
     * @param  array<string, mixed>  $details
     * @return array{kind: string, document_on: ?string, doctor: ?string, notes: ?string, health_entry_id: ?int}
     */
    public static function attributes(array $details): array
    {
        return [
            'kind' => (string) ($details['kind'] ?? 'other'),
            'document_on' => ($details['document_on'] ?? null) ?: null,
            'doctor' => trim((string) ($details['doctor'] ?? '')) ?: null,
            'notes' => trim((string) ($details['notes'] ?? '')) ?: null,
            'health_entry_id' => (int) ($details['health_entry_id'] ?? 0) ?: null,
        ];
    }

    /** By what the file is, not by what it is called. */
    private static function extension(UploadedFile $file): string
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());

        return in_array($extension, HealthDocument::EXTENSIONS, true) ? $extension : 'bin';
    }
}
