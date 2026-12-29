<?php

namespace App\Support\Life;

use App\Models\HealthDocument;
use App\Models\HealthDocumentFile;
use App\Models\HealthProfile;
use Closure;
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

    /** Files of one finding, over time. */
    public const MOST_FILES_OF_ONE = 50;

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
     * @return array<string, list<mixed>>
     */
    public static function moreFilesRules(HealthDocument $document, string $field): array
    {
        return [
            $field => ['required', 'array', 'min:1', 'max:'.max(0, self::MOST_FILES_OF_ONE - 1 - $document->files()->count())],
            $field.'.*' => self::fileRules(),
        ];
    }

    /**
     * Stores the files encrypted, all or none: as one finding, or (older apps) each as one of its own. Without
     * a title the name of the file is used.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<string, mixed>  $details  validated with rules()
     * @return list<HealthDocument>
     */
    public static function add(HealthProfile $profile, array $files, array $details, bool $together = true): array
    {
        $files = array_values($files);
        $title = trim((string) ($details['title'] ?? ''));

        return self::storing($profile->user_id, $files, function (array $stored) use ($profile, $details, $title, $together): array {
            $documents = [];

            foreach ($together ? [array_shift($stored)] : $stored as $index => $file) {
                $documents[] = HealthDocument::create(self::attributes($details) + $file + [
                    'user_id' => $profile->user_id,
                    'health_profile_id' => $profile->id,
                    'title' => $title === ''
                        ? (Str::limit(trim(pathinfo($file['original_name'], PATHINFO_FILENAME)), 255, '') ?: __('Document'))
                        : (! $together && count($stored) > 1 ? Str::limit($title, 245, '').' ('.($index + 1).')' : $title),
                ]);
            }

            if ($together) {
                self::attach($documents[0], $stored);
            }

            return $documents;
        });
    }

    /**
     * Further files for a finding that is there already.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public static function addFiles(HealthDocument $document, array $files): void
    {
        self::storing($document->user_id, array_values($files), fn (array $stored) => self::attach($document, $stored));
    }

    /**
     * Removes one file of a finding, into the trash. 0 is the first one: the next file takes its place.
     * The last file only goes with the finding.
     */
    public static function removeFile(HealthDocument $document, int $file): void
    {
        $further = $document->files()->get();
        $going = $file === 0 ? $further->first() : $further->firstWhere('id', $file);
        abort_if($going === null, $file === 0 ? 422 : 404, __('The only file goes with the document. Delete the document instead.'));

        DB::transaction(function () use ($document, $going, $file): void {
            if ($file === 0) {
                $names = ['path', 'original_name', 'mime_type', 'size'];
                [$first, $next] = [$document->only($names), $going->only($names)];
                // Quietly: changing places is nothing anybody would want to take back as an earlier value.
                $document->fill($next)->saveQuietly();
                $going->fill($first)->saveQuietly();
            }

            $going->delete();
        });
        $document->unsetRelation('files');
    }

    /**
     * @param  list<array{path: string, original_name: string, mime_type: string, size: int}>  $stored
     */
    private static function attach(HealthDocument $document, array $stored): void
    {
        foreach ($stored as $file) {
            HealthDocumentFile::create($file + ['user_id' => $document->user_id, 'health_document_id' => $document->id]);
        }

        $document->unsetRelation('files');
    }

    /**
     * Writes the files and then what belongs to them; if anything fails, neither stays.
     *
     * @template TResult
     *
     * @param  list<UploadedFile>  $files
     * @param  Closure(list<array{path: string, original_name: string, mime_type: string, size: int}>): TResult  $save
     * @return TResult
     */
    private static function storing(int $userId, array $files, Closure $save): mixed
    {
        $stored = [];

        try {
            foreach ($files as $file) {
                $path = $file->storeAs(HealthDocument::FOLDER.'/'.$userId, Str::uuid().'.'.self::extension($file), HealthDocument::DISK);

                if (! is_string($path)) {
                    throw new RuntimeException('The file could not be stored.');
                }

                $stored[] = ['path' => $path, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size' => (int) $file->getSize()];
            }

            return DB::transaction(fn (): mixed => $save($stored));
        } catch (Throwable $exception) {
            Storage::disk(HealthDocument::DISK)->delete(array_column($stored, 'path'));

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
