<?php

namespace App\Support\Mail;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\Contact;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Sorts mails into groups without any AI and always says why: own rules first, then people the member
 * knows, then what the mail looks like. When in doubt a mail counts as personal and stays in the inbox.
 */
class MailSorter
{
    /** Must never be tidied away: reminders, deadlines, security warnings. */
    private const IMPORTANT = '/\b(mahnung|zahlungserinnerung|inkasso|widerspruch|kündigung|fristablauf|letzte erinnerung|payment reminder|overdue|final notice)\b/iu';

    private const SECURITY = '/(sicherheitswarnung|sicherheitshinweis|verdächtig|ungewöhnliche (?:anmeldung|aktivität)|neue anmeldung|neues gerät|passwort (?:wurde )?geändert|security alert|suspicious|unusual (?:sign|activity)|new (?:sign-?in|login|device)|password (?:was )?changed)/iu';

    /** Clearly a receipt, also when the shop's mail can be unsubscribed from. */
    private const RECEIPT = '/((?:deine|ihre|your|neue) (?:rechnung|invoice|bestellung|quittung|receipt)\b(?! auf)|\brechnung(?:s|en)?[- ]?(?:nr|nummer|vom|zu|für|\d)|\binvoice\b.*\d|bestellbestätigung|auftragsbestätigung|zahlungsbestätigung|zahlungseingang|zahlungsbeleg|kaufbeleg|kontoauszug|gutschrift|gehaltsabrechnung|order confirmation|payment (?:received|confirmation)|\breceipt (?:for|from)\b)/iu';

    /** Enough when the mail does not come from a mailing list. */
    private const RECEIPT_LOOSE = '/\b(rechnung|invoice|quittung|beleg|receipt|abrechnung|bestellung)\b/iu';

    private const RECEIPT_FILE = '/(rechnung|invoice|quittung|beleg|receipt|kontoauszug|abrechnung|gutschrift)/iu';

    private const NOTICE = '/(bestätigungscode|sicherheitscode|einmalcode|einmalpasswort|verifizierungscode|zugangscode|anmeldecode|verification code|one-?time (?:code|password)|login code|\botp\b|\b(?:paket|sendung|lieferung|bestellung)\b.*\b(?:unterwegs|zugestellt|verschickt|versendet|versandt|kommt|angekommen|abholbereit)|sendungsverfolgung|versandbestätigung|out for delivery|has (?:shipped|been delivered)|bestätige(?:n sie)? (?:deine|ihre) e-?mail|confirm your e-?mail|terminerinnerung)/iu';

    private const ROBOT = '/^(?:no-?_?reply|do-?not-?reply|nicht-?antworten|notifications?|benachrichtigung(?:en)?|alerts?|mailer(?:-daemon)?|system|automail|noreply[\w.+-]*)@/i';

    /** @var array<int, Collection<int, MailRule>> */
    private array $rules = [];

    /** @var array<int, array<string, true>> */
    private array $contacts = [];

    /**
     * The keyed hash under which all mails of a sender are found (the address itself is encrypted).
     */
    public static function senderHash(?string $address): ?string
    {
        $address = mb_strtolower(trim((string) $address));

        return $address === '' ? null : substr(hash_hmac('sha256', $address, (string) config('app.key')), 0, 40);
    }

    /**
     * Sorts and saves the mail; returns the rule that matched, so its other actions can follow.
     */
    public function sort(MailMessage $message, MailAccount $account): ?MailRule
    {
        $rule = $this->ruleFor($message, $account);
        [$category, $reason] = $rule?->category !== null ? [$rule->category, 'rule'] : $this->detect($message, $account);

        // Only a new mail is marked by a rule: what the member unmarked later stays unmarked.
        $mark = $message->category === null && $message->mark === null && $message->folder === 'INBOX' ? collect([MailMark::Unimportant, MailMark::Later])->first(fn (MailMark $mark): bool => in_array($mark->value, $rule->actions ?? [], true)) : null;
        $message->forceFill(['category' => $category, 'category_reason' => $reason, 'sender_hash' => self::senderHash($message->from_address)]);

        if ($mark) {
            $message->forceFill(['mark' => $mark, 'marked_at' => now()]);
        }

        $message->saveQuietly();

        return $rule;
    }

    /**
     * Sorts mails that have no group yet (from before the sorting existed).
     */
    public function sortPending(int $limit = 500): int
    {
        $messages = MailMessage::query()->whereNull('category')->whereHas('account')->withoutBody()->with('account')
            ->orderByRaw("case when folder = 'INBOX' then 0 else 1 end")->latest('id')->limit($limit)->get();

        foreach ($messages as $message) {
            $this->sort($message, $message->account);
        }

        return $messages->count();
    }

    /**
     * The member sorts one mail differently.
     */
    public static function byHand(MailMessage $message, MailCategory $category): void
    {
        $message->forceFill(['category' => $category, 'category_reason' => 'manual', 'sender_hash' => self::senderHash($message->from_address)])->save();
    }

    /**
     * From now on all mails of this sender belong to the group or get the mark: a rule for new ones, applied to those already
     * in the member's inboxes (except to-dos, as each would become a task). An earlier rule for the same sender is replaced.
     */
    public static function always(User $user, MailMessage $message, MailCategory|MailMark $target): MailRule
    {
        $address = mb_strtolower(trim((string) $message->from_address));
        MailRule::query()->where('user_id', $user->id)->where('field', 'sender')->get()
            ->filter(fn (MailRule $rule): bool => mb_strtolower(trim($rule->value)) === $address)->each(fn (MailRule $rule) => $rule->delete());

        $target !== MailMark::Todo && MailMessage::query()->whereIn('mail_account_id', MailAccount::query()->where('user_id', $user->id)->select('id'))->where('folder', 'INBOX')
            ->where('sender_hash', self::senderHash($address))->when($target instanceof MailMark, fn ($query) => $query->whereNull('mark'))
            ->update($target instanceof MailMark ? ['mark' => $target->value, 'marked_at' => now()] : ['category' => $target->value, 'category_reason' => 'rule']);

        return MailRule::create(['user_id' => $user->id, 'field' => 'sender', 'value' => $address] + ($target instanceof MailMark ? ['actions' => [$target->value]] : ['category' => $target, 'actions' => []]));
    }

    /**
     * Sorts the inbox again after a rule was added or removed.
     *
     * @param  list<int>  $accountIds
     */
    public function resort(array $accountIds): void
    {
        $this->rules = [];

        // What the member moved by hand stays where they put it.
        MailMessage::query()->whereIn('mail_account_id', $accountIds)->where('folder', 'INBOX')
            ->where(fn ($query) => $query->whereNull('category_reason')->orWhere('category_reason', '!=', 'manual'))
            ->withoutBody()->with('account')->latest('id')->limit(1000)->get()
            ->each(fn (MailMessage $message) => $this->sort($message, $message->account));
    }

    private function ruleFor(MailMessage $message, MailAccount $account): ?MailRule
    {
        // The most exact rule wins: a single sender before a domain before words.
        $this->rules[$account->user_id] ??= MailRule::query()->where('user_id', $account->user_id)->latest('id')->get()
            ->sortBy(fn (MailRule $rule): int => (int) array_search($rule->field, MailRule::FIELDS, true))->values();

        return $this->rules[$account->user_id]->first(fn (MailRule $rule): bool => $rule->matches($message));
    }

    /**
     * @return array{0: MailCategory, 1: string}
     */
    private function detect(MailMessage $message, MailAccount $account): array
    {
        $subject = (string) $message->subject;
        $address = mb_strtolower(trim((string) $message->from_address));
        $isList = filled($message->unsubscribe);

        if ($address !== '' && isset($this->contactsOf($account)[$address])) {
            return [MailCategory::Personal, 'contact'];
        }

        if ($message->thread_key && MailMessage::query()->where('mail_account_id', $account->id)->where('folder', 'Sent')->where('thread_key', $message->thread_key)->exists()) {
            return [MailCategory::Personal, 'replied'];
        }

        if (preg_match(self::SECURITY, $subject)) {
            return [MailCategory::Personal, 'security'];
        }

        if (preg_match(self::IMPORTANT, $subject)) {
            return [MailCategory::Personal, 'important'];
        }

        // Answers and forwarded mails were written by somebody.
        if (! $isList && preg_match('/^\s*(?:re|aw|wg|fwd?|antw)\s*:/i', $subject) && ! preg_match(self::ROBOT, $address)) {
            return [MailCategory::Personal, 'answer'];
        }

        if (preg_match(self::NOTICE, $subject)) {
            return [MailCategory::Notice, 'notice'];
        }

        if (collect($message->attachments_meta ?? [])->contains(fn (array $file): bool => (bool) preg_match(self::RECEIPT_FILE, $file['name']))) {
            return [MailCategory::Receipt, 'receipt_file'];
        }

        if (preg_match(self::RECEIPT, $subject) || (! $isList && preg_match(self::RECEIPT_LOOSE, $subject))) {
            return [MailCategory::Receipt, 'receipt'];
        }

        if ($isList) {
            return [MailCategory::Newsletter, 'list'];
        }

        if (preg_match(self::ROBOT, $address)) {
            return [MailCategory::Notice, 'robot'];
        }

        return [MailCategory::Personal, 'default'];
    }

    /**
     * The mail addresses of the people the member knows.
     *
     * @return array<string, true>
     */
    private function contactsOf(MailAccount $account): array
    {
        if (! isset($this->contacts[$account->id])) {
            $this->contacts[$account->id] = [];

            if ($account->user instanceof User) {
                foreach (Contact::query()->visibleTo($account->user, $account->household_id)->get(['id', 'email', 'more_emails']) as $contact) {
                    foreach ($contact->emails() as $email) {
                        $this->contacts[$account->id][mb_strtolower(trim($email['value']))] = true;
                    }
                }
            }
        }

        return $this->contacts[$account->id];
    }

    /**
     * Codes and security mails: never to be passed on automatically.
     */
    public static function isSecret(MailMessage $message): bool
    {
        $text = $message->subject."\n".mb_substr($message->body_text ?: strip_tags((string) $message->body_html), 0, 20000);

        return preg_match(self::SECURITY, (string) $message->subject) === 1
            || preg_match('/(code\b|passwor[dt]|kennwort|\botp\b|\bpin\b|\btan\b|confirm your|bestätige|verif)/iu', (string) $message->subject) === 1
            || preg_match('/((?:bestätigungs|sicherheits|einmal|verifizierungs|zugangs|anmelde|login-?|freischalt)-?(?:code|passwort|kennwort|pin)|(?:verification|security|login|one-?time|access) (?:code|password|passcode)|(?:passwort|kennwort) (?:zurück|neu )?(?:zu)?setzen|reset (?:your|the) password|\bmagic link\b)/iu', $text) === 1;
    }

    /**
     * Why a mail is in its group, for the reader.
     */
    public static function reason(?string $reason): string
    {
        return match ($reason) {
            'rule' => __('one of your rules'),
            'manual' => __('sorted by you'),
            'contact' => __('the sender is one of your people'),
            'replied' => __('you wrote in this conversation'),
            'answer' => __('it is an answer or was forwarded to you'),
            'security' => __('it is about the security of an account'),
            'important' => __('it sounds like a deadline or reminder'),
            'notice' => __('a code, parcel or appointment notice'),
            'receipt' => __('the subject names an invoice or order'),
            'receipt_file' => __('an invoice is attached'),
            'list' => __('it can be unsubscribed from'),
            'robot' => __('it was sent automatically'),
            default => __('nothing points to automatic mail'),
        };
    }
}
