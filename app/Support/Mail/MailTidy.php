<?php

namespace App\Support\Mail;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Moves mails that did their job from the inbox to the archive folder of the real mailbox – never to
 * the trash – and back again. Starred, snoozed and personal mails always
 * stay, and so do receipts that were never opened and mails marked "to do" or "for later".
 */
class MailTidy
{
    public const OFF = 'off';

    public const SUGGEST = 'suggest';

    public const AUTO = 'auto';

    public const MODES = [self::OFF, self::SUGGEST, self::AUTO];

    /** Mails moved per account and run. */
    private const MAX = 200;

    /** Mails handled with one command to the mail server. */
    private const BATCH = 50;

    /**
     * Mails whose time in the inbox is over.
     *
     * @return Builder<MailMessage>
     */
    public static function due(MailAccount $account): Builder
    {
        return MailMessage::query()->where('mail_account_id', $account->id)->where('folder', 'INBOX')
            ->where('is_flagged', false)->whereNull('snoozed_until')->whereNull('woken_at')
            ->where(function (Builder $query) use ($account): void {
                $query->whereRaw('1 = 0');
                $unimportant = $account->unimportantDays();

                if ($unimportant !== null) {
                    $query->orWhere(fn (Builder $marked) => $marked->where('mark', MailMark::Unimportant->value)->where('marked_at', '<', now()->subDays($unimportant)));
                }

                foreach (MailCategory::tidied() as $category) {
                    $days = $account->tidyDays($category);

                    if ($days !== null) {
                        $query->orWhere(fn (Builder $group) => $group->whereNull('mark')->where('category', $category->value)->where('date', '<', now()->subDays($days))
                            // An invoice nobody has opened may still have to be paid.
                            ->when($category === MailCategory::Receipt, fn (Builder $receipts) => $receipts->where('is_read', true)));
                    }
                }
            });
    }

    /**
     * Archives the due mails of an account.
     */
    public function tidy(MailAccount $account, int $limit = self::MAX): int
    {
        return $this->archive($account, self::due($account)->withoutBody()->oldest('date')->limit($limit)->get(), automatic: true);
    }

    /**
     * Moves mails to the archive. The server is asked for each mail first: one that got a star or was
     * deleted on another device in the meantime is not touched. The server gets one command for many
     * mails – one by one, a few hundred mails blocked the page for minutes.
     *
     * @param  Collection<int, MailMessage>  $messages  Mails of this account.
     */
    public function archive(MailAccount $account, Collection $messages, bool $automatic = false): int
    {
        return $this->move($account, $messages, null, $automatic);
    }

    /**
     * Moves mails to a folder of the mailbox (null: its archive).
     *
     * @param  Collection<int, MailMessage>  $messages
     */
    public function move(MailAccount $account, Collection $messages, ?string $folder, bool $automatic = false): int
    {
        $moved = 0;
        $messages = $messages->where('mail_account_id', $account->id);

        if ($messages->isEmpty()) {
            return 0;
        }

        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);
            $folder ??= $this->archiveFolder($account, $mailbox);

            foreach ($messages->groupBy('folder') as $from => $group) {
                if ($from === $folder) {
                    continue;
                }

                $mailbox->selectFolder((string) $from);

                foreach ($group->chunk(self::BATCH) as $batch) {
                    $moved += $this->moveBatch($mailbox, $batch, $folder, $automatic);
                }
            }
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }

        return $moved;
    }

    /**
     * @param  Collection<int, MailMessage>  $batch  Mails of the selected folder.
     */
    private function moveBatch(Mailbox $mailbox, Collection $batch, string $folder, bool $automatic): int
    {
        $flags = $mailbox->flagsOf(array_values($batch->map(fn (MailMessage $message): int => $message->uid)->all()));
        [$there, $gone] = $batch->partition(fn (MailMessage $message): bool => isset($flags[$message->uid]));
        [$starred, $movable] = $there->partition(fn (MailMessage $message): bool => $automatic && in_array('\\flagged', $flags[$message->uid], true));

        if ($movable->isNotEmpty()) {
            $mailbox->uidMove(array_values($movable->map(fn (MailMessage $message): int => $message->uid)->all()), $folder);
        }

        DB::transaction(function () use ($gone, $starred, $movable, $folder, $automatic): void {
            $movable->each(fn (MailMessage $message) => self::log($message, $folder, $automatic));
            MailMessage::query()->whereKey($gone->concat($movable)->pluck('id'))->delete();
            MailMessage::query()->whereKey($starred->pluck('id'))->update(['is_flagged' => true]);
        });

        return $movable->count();
    }

    public static function log(MailMessage $message, string $folder, bool $automatic = false): MailMove
    {
        return MailMove::create([
            'mail_account_id' => $message->mail_account_id, 'message_id' => $message->message_id, 'from_folder' => $message->folder, 'to_folder' => $folder,
            'category' => $message->category, 'sender' => $message->fromLabel(), 'subject' => $message->subject, 'mail_date' => $message->date, 'automatic' => $automatic,
        ]);
    }

    /**
     * Brings moved mails back to where they were. A mail is found by its Message-ID, as its number
     * changed with the move.
     *
     * @param  Collection<int, MailMove>  $moves  Moves of one account.
     */
    public function undo(MailAccount $account, Collection $moves): int
    {
        $back = 0;
        $moves = $moves->where('mail_account_id', $account->id)->whereNull('undone_at')->whereNotNull('message_id');

        if ($moves->isEmpty()) {
            return 0;
        }

        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);

            foreach ($moves->groupBy('to_folder') as $folder => $group) {
                $mailbox->selectFolder((string) $folder);

                $found = [];

                foreach ($group as $move) {
                    $found[$move->id] = $mailbox->uidSearchMessageId((string) $move->message_id);
                }

                foreach ($group->groupBy('from_folder') as $from => $sameOrigin) {
                    $uids = array_values(array_unique(array_merge(...$sameOrigin->map(fn (MailMove $move): array => $found[$move->id])->values()->all())));

                    foreach (array_chunk($uids, self::BATCH) as $batch) {
                        $mailbox->uidMove($batch, (string) $from);
                    }
                }

                foreach ($group as $move) {
                    $move->forceFill(['undone_at' => now()])->save();
                    MailMessage::query()->where('mail_account_id', $account->id)->where('folder', $folder)->where('message_id', $move->message_id)->delete();
                    $back += $found[$move->id] === [] ? 0 : 1;
                }
            }
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }

        // The mails return to the list right away, not only with the next sync.
        rescue(fn () => app(MailSync::class)->sync($account));

        // What was brought back on purpose is not archived again.
        MailMessage::query()->where('mail_account_id', $account->id)->where('folder', 'INBOX')->whereIn('message_id', $moves->pluck('message_id'))
            ->update(['category' => MailCategory::Personal->value, 'category_reason' => 'manual']);

        return $back;
    }

    /**
     * @param  Collection<int, MailMessage>  $messages
     */
    public function markRead(MailAccount $account, Collection $messages): int
    {
        $messages = $messages->where('mail_account_id', $account->id);
        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);

            foreach ($messages->groupBy('folder') as $folder => $group) {
                $mailbox->selectFolder((string) $folder);

                foreach ($group->chunk(self::BATCH) as $batch) {
                    $mailbox->uidStore(array_values($batch->map(fn (MailMessage $message): int => $message->uid)->all()), '\\Seen', true);
                    MailMessage::query()->whereKey($batch->pluck('id'))->update(['is_read' => true, 'woken_at' => null]);
                }
            }
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }

        return $messages->count();
    }

    /**
     * The server's own archive folder; servers without one get a folder "Archive".
     */
    private function archiveFolder(MailAccount $account, Mailbox $mailbox): string
    {
        if (filled($account->archive_folder)) {
            return (string) $account->archive_folder;
        }

        $folder = MailSync::ARCHIVE;

        try {
            $folder = MailSync::findArchive($mailbox->listFolders(), $mailbox->archiveFlag) ?? throw new RuntimeException('no archive');
        } catch (Throwable) {
            // It may already exist – then creating it fails, which is fine.
            rescue(fn () => $mailbox->createFolder($folder), report: false);
        }

        $account->forceFill(['archive_folder' => $folder])->save();

        return $folder;
    }
}
