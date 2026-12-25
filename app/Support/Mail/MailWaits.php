<?php

namespace App\Support\Mail;

use App\Enums\NotificationCategory;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailWait;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * "Waiting for an answer": remembers a sent mail, notices when somebody answers it and reminds the
 * member when nobody did in time.
 */
class MailWaits
{
    /** Days after which one can be reminded. */
    public const DAYS = [3, 7, 14];

    /** Out-of-office mails are no answer. */
    private const AUTOMATIC = '/(automatische antwort|abwesenheit|außer haus|nicht im büro|out of (?:the )?office|automatic reply|auto(?:matic)?[- ]?reply|autoreply|zustellung fehlgeschlagen|unzustellbar|undeliver|delivery (?:status|failure|has failed)|mail delivery)/iu';

    public static function expect(MailAccount $account, string $messageId, string $to, ?string $subject, int $days, ?Carbon $sentAt = null): ?MailWait
    {
        $messageId = trim($messageId, "<> \t");
        $recipients = self::addresses($to);

        if ($messageId === '' || $recipients === [] || ! in_array($days, self::DAYS, true)) {
            return null;
        }

        return MailWait::query()->updateOrCreate(
            ['mail_account_id' => $account->id, 'message_id' => mb_substr($messageId, 0, 990)],
            ['recipients' => $recipients, 'subject' => $subject, 'sent_at' => $sentAt ?? now(), 'remind_at' => now()->addDays($days)->setTime(9, 0), 'reminded_at' => null],
        );
    }

    /**
     * Ends the waits that were answered and reminds of those whose time is over.
     *
     * @return array{answered: int, reminded: int}
     */
    public static function check(WebPush $push): array
    {
        $done = ['answered' => 0, 'reminded' => 0];

        foreach (MailWait::query()->with('account.user')->oldest('id')->limit(1000)->get() as $wait) {
            if (self::answer($wait)) {
                $wait->delete();
                $done['answered']++;
            } elseif ($wait->isOverdue() && $wait->reminded_at === null) {
                $wait->forceFill(['reminded_at' => now()])->save();
                $user = $wait->account->user;
                $done['reminded']++;

                if ($user instanceof User) {
                    $push->send($user, '⏳ '.__('No answer yet: :subject', ['subject' => $wait->subject ?: __('Mail without subject')]), $wait->toLabel(), route('mail.index', ['waits' => 1]), category: NotificationCategory::Mail->value);
                }
            }
        }

        return $done;
    }

    /**
     * The first real answer to the mail. Some servers give sent mails another id, so a mail from a
     * recipient with the same subject counts as well.
     */
    public static function answer(MailWait $wait): ?MailMessage
    {
        $received = MailMessage::query()->where('mail_account_id', $wait->mail_account_id)->where('folder', '!=', 'Sent')->where('date', '>=', $wait->sent_at->copy()->subMinutes(5))->withoutBody()->oldest('date');
        $hashes = array_values(array_filter(array_map(MailSorter::senderHash(...), $wait->recipients)));
        $subject = self::bareSubject($wait->subject);

        return $received->clone()->where(fn (Builder $query) => $query->where('in_reply_to', $wait->message_id)->orWhereLike('references_ids', '%'.$wait->message_id.'%'))->limit(50)->get()
            // "_" and "%" in an id are wildcards for the database.
            ->filter(fn (MailMessage $message): bool => $message->in_reply_to === $wait->message_id || str_contains((string) $message->references_ids, $wait->message_id))
            ->concat($subject === '' ? [] : $received->clone()->whereIn('sender_hash', $hashes)->limit(50)->get()->filter(fn (MailMessage $message): bool => self::bareSubject($message->subject) === $subject))
            ->first(fn (MailMessage $message): bool => ! preg_match(self::AUTOMATIC, (string) $message->subject) && ! preg_match('/^(?:mailer-daemon|postmaster)@/i', (string) $message->from_address));
    }

    private static function bareSubject(?string $subject): string
    {
        return mb_strtolower(trim((string) preg_replace('/^(?:\s*(?:re|aw|antw|wg|fwd?)\s*(?:\[\d+\])?\s*:)+/iu', '', (string) $subject)));
    }

    /**
     * @return list<string>
     */
    private static function addresses(string $raw): array
    {
        preg_match_all('/[^\s<>,;"]+@[^\s<>,;"]+/', $raw, $matches);

        return array_slice(array_values(array_unique(array_filter(array_map(mb_strtolower(...), $matches[0]), fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false))), 0, 20);
    }
}
