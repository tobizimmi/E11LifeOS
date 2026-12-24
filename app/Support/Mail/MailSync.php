<?php

namespace App\Support\Mail;

use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pulls new mails of a {@see MailAccount} from its IMAP folders into the local store, so they can be
 * read and reused in the tool. Mails are never deleted from the server; only new UIDs are fetched,
 * and a changed UIDVALIDITY drops the cached folder and resyncs it from scratch. Each message gets a
 * thread key from its References/In-Reply-To headers so replies can be grouped into conversations.
 */
class MailSync
{
    /** Newest mails fetched per folder and run. */
    public const MAX_PER_RUN = 50;

    /** Folders that are always synced first (ones the server does not have are skipped). */
    public const FOLDERS = ['INBOX', 'Sent', 'Archive'];

    /** Upper bound on the number of folders synced per run, so an account with many folders stays bounded. */
    public const MAX_FOLDERS = 30;

    /** Mails larger than this are listed but their body is not stored. */
    private const MAX_BYTES = 30 * 1024 * 1024;

    /** Name of the archive folder on servers that have none of their own. */
    public const ARCHIVE = 'Archive';

    public function __construct(private Mailbox $mailbox, private MailSorter $sorter, private MailRuleActions $actions) {}

    /**
     * Syncs all known folders of an account and returns how many new mails were stored.
     */
    public function syncAccount(MailAccount $account, int $limit = self::MAX_PER_RUN): int
    {
        $this->mailbox->open($account->imapConfig(), false);
        $total = 0;

        try {
            foreach ($this->folderList($account) as $folder) {
                try {
                    $total += $this->syncFolder($account, $folder, $limit);
                } catch (Throwable) {
                    // The folder does not exist on this server – skip it.
                }
            }

            $account->forceFill(['last_synced_at' => now(), 'last_error' => null])->save();
        } finally {
            $this->mailbox->logout();
        }

        $this->actions->run($account);

        return $total;
    }

    /**
     * The folders to sync: the fixed ones first, then everything the server lists, capped so an
     * account with very many folders stays bounded. Falls back to the fixed list when LIST fails.
     *
     * @return list<string>
     */
    private function folderList(MailAccount $account): array
    {
        try {
            $listed = $this->mailbox->listFolders();
        } catch (Throwable) {
            $listed = [];
        }

        $archive = self::findArchive($listed, $this->mailbox->archiveFlag);

        if ($archive !== null && $archive !== $account->archive_folder) {
            $account->forceFill(['archive_folder' => $archive])->save();
        }

        $folders = array_values(array_unique(array_filter([...self::FOLDERS, $archive, ...$listed])));

        return array_slice($folders, 0, self::MAX_FOLDERS);
    }

    /**
     * The archive among the server's folders: by name first (what the member sees), then the one the
     * server marks as such.
     *
     * @param  list<string>  $folders
     */
    public static function findArchive(array $folders, ?string $flagged = null): ?string
    {
        foreach ($folders as $folder) {
            if (preg_match('/(?:^|[.\/])(?:archive|archiv|archives)$/iu', $folder)) {
                return $folder;
            }
        }

        return $flagged;
    }

    /**
     * Loads the next older mails of the inbox – a new account only starts with the latest ones.
     *
     * @return array{stored: int, left: int}
     */
    public function backfill(MailAccount $account, int $limit = self::MAX_PER_RUN): array
    {
        $this->mailbox->open($account->imapConfig(), false);

        try {
            $this->mailbox->selectFolder('INBOX');
            $known = $account->messages()->where('folder', 'INBOX')->pluck('uid')->flip();
            $missing = array_values(array_filter($this->mailbox->uidSearchAll(), fn (int $uid): bool => ! $known->has($uid)));
            $stored = 0;

            foreach (array_reverse(array_slice($missing, -$limit)) as $uid) {
                $fetched = $this->mailbox->uidFetch($uid);

                if ($fetched['raw'] !== '' && $fetched['size'] <= self::MAX_BYTES) {
                    $this->store($account, 'INBOX', $uid, $fetched);
                    $stored++;
                }
            }

            return ['stored' => $stored, 'left' => max(0, count($missing) - $limit)];
        } finally {
            $this->mailbox->logout();
        }
    }

    /**
     * Syncs a single folder (opens its own connection). Kept for direct use and tests.
     */
    public function sync(MailAccount $account, string $folder = 'INBOX', int $limit = self::MAX_PER_RUN): int
    {
        $this->mailbox->open($account->imapConfig(), false);

        try {
            $stored = $this->syncFolder($account, $folder, $limit);
            $account->forceFill(['last_synced_at' => now(), 'last_error' => null])->save();

            return $stored;
        } finally {
            $this->mailbox->logout();
        }
    }

    private function syncFolder(MailAccount $account, string $folder, int $limit): int
    {
        $state = $this->mailbox->selectFolder($folder);
        $validities = $account->folder_uidvalidity ?? [];

        if (isset($validities[$folder]) && $validities[$folder] !== $state['uidvalidity']) {
            $account->messages()->where('folder', $folder)->delete();
        }

        $maxStored = (int) $account->messages()->where('folder', $folder)->max('uid');
        $uids = $this->mailbox->uidSearchAll();
        $new = array_slice(array_values(array_filter($uids, fn (int $uid) => $uid > $maxStored)), -$limit);

        // Only when the server listed every mail it says it has, the missing ones are really gone.
        if ($folder === 'INBOX' && $state['exists'] > 0 && count($uids) === $state['exists']) {
            $this->followOtherDevices($account, $folder, $uids);
        }

        $stored = 0;

        foreach ($new as $uid) {
            $fetched = $this->mailbox->uidFetch($uid);

            if ($fetched['raw'] === '' || $fetched['size'] > self::MAX_BYTES) {
                continue;
            }

            $this->store($account, $folder, $uid, $fetched);
            $stored++;
        }

        $validities[$folder] = $state['uidvalidity'];
        $account->forceFill(['folder_uidvalidity' => $validities])->save();

        return $stored;
    }

    /**
     * Takes over what happened elsewhere: mails moved or deleted, stars and read marks.
     *
     * @param  list<int>  $uids
     */
    private function followOtherDevices(MailAccount $account, string $folder, array $uids): void
    {
        $known = $account->messages()->where('folder', $folder)->get(['id', 'uid', 'is_read', 'is_flagged']);

        if ($known->isEmpty()) {
            return;
        }

        $present = array_flip($uids);
        $gone = $known->reject(fn (MailMessage $message): bool => isset($present[$message->uid]));

        foreach ($gone->modelKeys() !== [] ? array_chunk($gone->modelKeys(), 500) : [] as $ids) {
            $account->messages()->whereKey($ids)->delete();
        }

        try {
            $flags = ['is_flagged' => array_flip($this->mailbox->uidSearchFlag('FLAGGED')), 'is_read' => array_flip($this->mailbox->uidSearchFlag('SEEN'))];
        } catch (Throwable) {
            return;
        }

        foreach ($flags as $column => $set) {
            foreach ([true, false] as $value) {
                $changed = $known->filter(fn (MailMessage $message): bool => isset($present[$message->uid]) && isset($set[$message->uid]) === $value && $message->{$column} !== $value);

                foreach (array_chunk($changed->modelKeys(), 500) as $ids) {
                    // Opening a mail here marks it read only in the app, so "unread" is not taken back.
                    if ($column !== 'is_read' || $value) {
                        $account->messages()->whereKey($ids)->update([$column => $value]);
                    }
                }
            }
        }
    }

    /**
     * @param  array{seen: bool, size: int, raw: string}  $fetched
     */
    private function store(MailAccount $account, string $folder, int $uid, array $fetched): void
    {
        $message = MimeMessage::parse($fetched['raw']);
        $messageId = mb_substr(trim($message->headers['message-id'] ?? '', " <>\t"), 0, 990) ?: null;

        $inReplyTo = self::ids($message->headers['in-reply-to'] ?? '');
        $references = self::ids($message->headers['references'] ?? '');
        $root = $references[0] ?? ($inReplyTo[0] ?? $messageId);

        $attachments = array_map(
            fn (array $attachment): array => ['name' => mb_substr($attachment['name'], 0, 255), 'mime' => $attachment['mime'], 'size' => strlen($attachment['content'])],
            $message->attachments,
        );

        $stored = $account->messages()->updateOrCreate(
            ['folder' => $folder, 'uid' => $uid],
            [
                'message_id' => $messageId,
                'in_reply_to' => $inReplyTo[0] ?? null,
                'references_ids' => mb_substr(implode(' ', $references), 0, 2000) ?: null,
                'thread_key' => $root !== null ? substr(sha1($root), 0, 40) : null,
                'from_address' => mb_substr($message->from, 0, 255),
                'from_name' => mb_substr($message->fromName, 0, 255),
                'to_addresses' => mb_substr(implode(', ', $message->recipients), 0, 2000),
                'subject' => mb_substr($message->subject, 0, 998),
                'body_text' => mb_substr($message->plainText(), 0, 100000),
                'body_html' => mb_substr($message->html, 0, 500000),
                'date' => self::date($message),
                'size' => $fetched['size'],
                'is_read' => $fetched['seen'],
                'has_attachments' => $attachments !== [],
                'attachments_meta' => $attachments !== [] ? $attachments : null,
                'unsubscribe' => mb_substr(trim($message->headers['list-unsubscribe'] ?? ''), 0, 2000) ?: null,
            ],
        );

        $rule = $this->sorter->sort($stored, $account);

        if ($rule !== null && $folder === 'INBOX') {
            $this->actions->remember($rule, $stored);
        }
    }

    /**
     * Message-ids from a header value ("<a@x> <b@y>").
     *
     * @return list<string>
     */
    private static function ids(string $raw): array
    {
        preg_match_all('/<([^<>\s]+)>/', $raw, $matches);

        return array_map(fn (string $id) => mb_substr($id, 0, 990), $matches[1]);
    }

    private static function date(MimeMessage $message): ?Carbon
    {
        $raw = trim((string) ($message->headers['date'] ?? ''));

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }
}
