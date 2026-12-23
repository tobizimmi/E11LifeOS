<?php

namespace App\Support\Mail;

use App\Models\Attachment;
use App\Models\MailMessage;
use App\Support\Security\VirusScanner;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes attachments of a mail over into the household files, optionally linked to an item. The mail
 * is fetched from the server once, whatever the number of attachments.
 */
class MailAttachmentImport
{
    public static function isAllowed(string $name, int $size): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), Attachment::EXTENSIONS, true)
            && $size <= Attachment::MAX_KILOBYTES * 1024;
    }

    /**
     * Files that are not allowed, too large, infected or no longer on the server are left out.
     *
     * @param  list<int>|null  $only  positions of the attachments to take over (null = all)
     * @return list<Attachment>
     */
    public static function import(MailMessage $message, int $householdId, int $userId, ?int $itemId = null, ?array $only = null): array
    {
        $wanted = array_filter(
            $message->attachments_meta ?? [],
            fn (array $meta, int $index) => ($only === null || in_array($index, $only, true)) && self::isAllowed((string) $meta['name'], (int) $meta['size']),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($wanted === [] || ($raw = self::raw($message)) === null) {
            return [];
        }

        $parts = MimeMessage::parse($raw)->attachments;
        $saved = [];

        foreach ($wanted as $index => $meta) {
            $part = $parts[$index] ?? null;

            if (! $part || $part['mime'] !== $meta['mime'] || $part['content'] === '' || ! self::isAllowed((string) $meta['name'], strlen($part['content'])) || ! self::isClean($part['content'])) {
                continue;
            }

            $path = 'attachments/'.$householdId.'/'.Str::uuid().'.'.strtolower(pathinfo((string) $meta['name'], PATHINFO_EXTENSION));
            Storage::disk(Attachment::DISK)->put($path, $part['content']);

            $saved[] = Attachment::create([
                'household_id' => $householdId,
                'item_id' => $itemId,
                'created_by' => $userId,
                'path' => $path,
                'original_name' => mb_substr((string) $meta['name'], 0, 255),
                'mime_type' => (string) $meta['mime'],
                'size' => strlen($part['content']),
            ]);
        }

        return $saved;
    }

    private static function isClean(string $content): bool
    {
        if (! VirusScanner::isEnabled()) {
            return true;
        }

        $status = app(VirusScanner::class)->scanString($content)['status'];

        return $status !== VirusScanner::INFECTED && ! ($status === VirusScanner::UNAVAILABLE && config('security.clamav.fail_closed'));
    }

    private static function raw(MailMessage $message): ?string
    {
        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($message->account->imapConfig(), false);
            $mailbox->selectFolder($message->folder);
            $raw = $mailbox->uidFetch($message->uid)['raw'];
        } catch (Throwable $exception) {
            report($exception);

            return null;
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }

        return $raw === '' ? null : $raw;
    }
}
