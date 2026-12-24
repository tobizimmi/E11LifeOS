<?php

namespace App\Support\Search;

use App\Models\DriveFile;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\NetworkDrive;
use App\Models\PaperlessInstance;
use App\Models\User;
use App\Support\Drives\GoogleDriveClient;
use App\Support\Modules\ModuleAccess;
use App\Support\Paperless\PaperlessClient;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Full-text search in what lives outside of the app's own entries: documents in paperless (its OCR
 * text), files on network drives (names and texts from the search index), Google Drive (live) and
 * mails. Each source is asked on its own, so a slow one never holds up the others.
 */
class DocumentSearch
{
    public const PAPERLESS = 'paperless';

    public const DRIVES = 'drives';

    public const GOOGLE = 'google';

    public const MAIL = 'mail';

    /** Mails are stored encrypted and are therefore decrypted and compared one by one. */
    private const NEWEST_MAILS = 1500;

    /**
     * The sources the member has connected, with their headings.
     *
     * @return array<string, string>
     */
    public static function sources(User $user): array
    {
        $householdId = $user->currentHousehold()?->id;

        if ($householdId === null) {
            return [];
        }

        $drives = ModuleAccess::allows($user, 'drives')
            ? NetworkDrive::where('user_id', $user->id)->pluck('type')
            : collect();

        return array_filter([
            self::PAPERLESS => ModuleAccess::allows($user, 'documents') && PaperlessInstance::query()->availableTo($user)->exists() ? __('Documents in paperless') : null,
            self::DRIVES => $drives->contains(fn (string $type) => $type !== 'google') ? __('Files on network drives') : null,
            self::GOOGLE => $drives->contains('google') ? 'Google Drive' : null,
            self::MAIL => ModuleAccess::allows($user, 'mail') && MailAccount::where('user_id', $user->id)->where('household_id', $householdId)->exists() ? __('Mails') : null,
        ]);
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    public static function search(User $user, string $source, string $term, int $limit = 6): array
    {
        return match ($source) {
            self::PAPERLESS => self::paperless($user, $term, $limit),
            self::DRIVES => self::drives($user, $term, $limit),
            self::GOOGLE => self::google($user, $term, $limit),
            self::MAIL => self::mails($user, $term, $limit),
            default => [],
        };
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    private static function paperless(User $user, string $term, int $limit): array
    {
        $hits = [];

        foreach (PaperlessInstance::query()->availableTo($user)->orderBy('id')->get() as $instance) {
            foreach (PaperlessClient::for($instance, $user)->searchText($term, $limit) as $document) {
                $hits[] = [
                    'label' => $document['title'] ?: '#'.$document['id'],
                    'detail' => implode(' · ', array_filter([$document['created'] ? Carbon::parse($document['created'])->format('d.m.Y') : null, $document['snippet']])),
                    'url' => route('paperless.archive', [$instance->id, $document['id'], 'preview']),
                    'external' => true,
                ];
            }
        }

        return array_slice($hits, 0, $limit);
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    private static function drives(User $user, string $term, int $limit): array
    {
        $drives = NetworkDrive::where('user_id', $user->id)->where('type', '!=', 'google')->pluck('name', 'id');
        $lower = mb_strtolower(trim($term));

        return DriveFile::query()->whereIn('network_drive_id', $drives->keys())->matching($term)
            // Hits in the name first, then the newest.
            ->orderByRaw('CASE WHEN LOWER(name) LIKE ? THEN 0 ELSE 1 END', ['%'.$lower.'%'])
            ->orderByDesc('modified_at')->limit($limit)->get()
            ->map(function (DriveFile $file) use ($drives, $term) {
                $folder = str_contains($file->path, '/') ? Str::beforeLast($file->path, '/') : '';

                return [
                    'label' => $file->name,
                    'detail' => implode(' · ', array_filter([$drives[$file->network_drive_id].($folder !== '' ? '/'.$folder : ''), self::snippet((string) $file->content, $term)])),
                    'url' => $file->is_dir
                        ? route('drives.index', ['drive' => $file->network_drive_id, 'path' => $file->path])
                        : route('drives.download', ['drive' => $file->network_drive_id, 'path' => $file->path]),
                    'external' => ! $file->is_dir,
                ];
            })->values()->all();
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    private static function google(User $user, string $term, int $limit): array
    {
        $hits = [];

        foreach (NetworkDrive::where('user_id', $user->id)->where('type', 'google')->get() as $drive) {
            foreach ((new GoogleDriveClient($drive))->search($term, $limit) as $file) {
                $hits[] = [
                    'label' => $file['name'],
                    'detail' => implode(' · ', array_filter([$drive->name, $file['modified']?->format('d.m.Y')])),
                    'url' => $file['url'],
                    'external' => true,
                ];
            }
        }

        return array_slice($hits, 0, $limit);
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    private static function mails(User $user, string $term, int $limit): array
    {
        $words = self::words($term);
        $hits = [];
        $query = MailMessage::query()->forUser($user, (int) $user->currentHousehold()?->id)
            ->select(['id', 'mail_account_id', 'message_id', 'subject', 'from_name', 'from_address', 'body_text', 'date'])
            ->orderByDesc('date')->orderByDesc('id')->limit(self::NEWEST_MAILS);

        foreach ($query->cursor() as $mail) {
            $body = (string) $mail->body_text;
            $text = mb_strtolower($mail->subject.' '.$mail->from_name.' '.$mail->from_address.' '.$body);

            foreach ($words as $word) {
                if (! str_contains($text, $word)) {
                    continue 2;
                }
            }

            $hits[] = [
                'label' => $mail->subject ?: __('(no subject)'),
                'detail' => implode(' · ', array_filter([$mail->fromLabel(), $mail->date?->format('d.m.Y'), self::snippet($body, $term)])),
                'url' => route('mail.index', ['ref' => $mail->message_id]),
                'external' => false,
            ];

            if (count($hits) >= $limit) {
                break;
            }
        }

        return $hits;
    }

    /**
     * @return list<string>
     */
    public static function words(string $term): array
    {
        return array_slice(preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
    }

    /**
     * The text around the first match, or '' if none of the words occurs in it.
     */
    public static function snippet(string $text, string $term): string
    {
        $text = Str::squish($text);

        foreach (self::words($term) as $word) {
            $position = mb_stripos($text, $word);

            if ($position !== false) {
                $start = max(0, $position - 40);

                return ($start > 0 ? '… ' : '').trim(mb_substr($text, $start, 130)).($start + 130 < mb_strlen($text) ? ' …' : '');
            }
        }

        return '';
    }
}
