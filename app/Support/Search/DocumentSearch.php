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
use App\Support\Security\Vault;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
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

    /** On the search page more of them, as long as the time allows. */
    public const NEWEST_MAILS_DEEP = 5000;

    private const MAIL_SECONDS = 12;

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

        $closed = Vault::hidesArea($user, Vault::DOCUMENTS);
        $drives = ! $closed && ModuleAccess::allows($user, 'drives')
            ? NetworkDrive::where('user_id', $user->id)->pluck('type')
            : collect();

        return array_filter([
            self::PAPERLESS => ! $closed && ModuleAccess::allows($user, 'documents') && PaperlessInstance::query()->availableTo($user)->exists() ? __('Documents in paperless') : null,
            self::DRIVES => $drives->contains(fn (string $type) => $type !== 'google') ? __('Files on network drives') : null,
            self::GOOGLE => $drives->contains('google') ? 'Google Drive' : null,
            self::MAIL => ModuleAccess::allows($user, 'mail') && MailAccount::where('user_id', $user->id)->where('household_id', $householdId)->exists() ? __('Mails') : null,
        ]);
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    public static function search(User $user, string $source, string|SearchTerm $term, int $limit = 6, SearchFilter $filter = new SearchFilter, bool $deep = false): array
    {
        $term = is_string($term) ? SearchTerm::parse($term) : $term;

        if ($source !== self::MAIL && Vault::hidesArea($user, Vault::DOCUMENTS)) {
            return [];
        }

        return match ($source) {
            self::PAPERLESS => self::paperless($user, $term, $limit, $filter),
            self::DRIVES => self::drives($user, $term, $limit, $filter),
            self::GOOGLE => self::google($user, $term, $limit, $filter),
            self::MAIL => self::mails($user, $term, $limit, $filter, $deep),
            default => [],
        };
    }

    /**
     * @return list<array{label: string, detail: string, url: string, external: bool}>
     */
    private static function paperless(User $user, SearchTerm $term, int $limit, SearchFilter $filter): array
    {
        $hits = [];

        foreach (PaperlessInstance::query()->availableTo($user)->orderBy('id')->get() as $instance) {
            foreach (PaperlessClient::for($instance, $user)->searchText($term->raw, $limit, $filter->from?->toDateString(), $filter->to?->toDateString(), ['newest' => '-created', 'oldest' => 'created'][$filter->order] ?? null) as $document) {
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
    private static function drives(User $user, SearchTerm $term, int $limit, SearchFilter $filter): array
    {
        $drives = NetworkDrive::where('user_id', $user->id)->where('type', '!=', 'google')->pluck('name', 'id');

        return DriveFile::query()->whereIn('network_drive_id', $drives->keys())->matching($term->plain())
            ->when($filter->titleOnly || $term->excluded !== [], fn (Builder $query) => $filter->titleOnly ? $term->apply($query, ['name']) : $query->whereNot(fn (Builder $query) => array_map(fn (string $word) => $query->orWhereRaw("LOWER(path) LIKE ? ESCAPE '|'", [SearchTerm::like($word)]), $term->excluded)))
            ->when($filter->from, fn (Builder $query, Carbon $from) => $query->where('modified_at', '>=', $from))
            ->when($filter->to, fn (Builder $query, Carbon $to) => $query->where('modified_at', '<=', $to))
            // Hits in the name first, then the newest.
            ->when($filter->order === 'best', fn (Builder $query) => $query->orderByRaw("CASE WHEN LOWER(name) LIKE ? ESCAPE '|' THEN 0 ELSE 1 END", [SearchTerm::like($term->plain())]))
            ->orderBy('modified_at', $filter->order === 'oldest' ? 'asc' : 'desc')->limit($limit)->get()
            ->map(function (DriveFile $file) use ($drives, $term) {
                $folder = str_contains($file->path, '/') ? Str::beforeLast($file->path, '/') : '';

                return [
                    'label' => $file->name,
                    'detail' => implode(' · ', array_filter([$drives[$file->network_drive_id].($folder !== '' ? '/'.$folder : ''), self::snippet((string) $file->content, $term->plain())])),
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
    private static function google(User $user, SearchTerm $term, int $limit, SearchFilter $filter): array
    {
        $hits = [];

        foreach (NetworkDrive::where('user_id', $user->id)->where('type', 'google')->get() as $drive) {
            foreach ((new GoogleDriveClient($drive))->search($term, $limit, $filter) as $file) {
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
    private static function mails(User $user, SearchTerm $term, int $limit, SearchFilter $filter, bool $deep): array
    {
        $hits = [];
        $until = microtime(true) + self::MAIL_SECONDS;
        $query = MailMessage::query()->forUser($user, (int) $user->currentHousehold()?->id)
            ->select(['id', 'mail_account_id', 'message_id', 'subject', 'from_name', 'from_address', 'body_text', 'date'])
            ->when($filter->from, fn (Builder $query, Carbon $from) => $query->where('date', '>=', $from))
            ->when($filter->to, fn (Builder $query, Carbon $to) => $query->where('date', '<=', $to))
            ->orderBy('date', $filter->order === 'oldest' ? 'asc' : 'desc')->orderByDesc('id');

        // In portions: all texts at once would not fit into the memory.
        foreach ($query->lazy(100)->take($deep ? self::NEWEST_MAILS_DEEP : self::NEWEST_MAILS) as $mail) {
            if (microtime(true) > $until) {
                break;
            }

            $body = (string) $mail->body_text;

            if (! $term->matches($mail->subject.' '.$mail->from_name.' '.$mail->from_address.($filter->titleOnly ? '' : ' '.$body))) {
                continue;
            }

            $hits[] = [
                'label' => $mail->subject ?: __('(no subject)'),
                'detail' => implode(' · ', array_filter([$mail->fromLabel(), $mail->date?->format('d.m.Y'), self::snippet($body, $term->plain())])),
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
        return SearchTerm::parse($term)->needles;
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
