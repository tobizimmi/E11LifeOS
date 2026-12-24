<?php

namespace App\Support\Mail;

use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailRule;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Forwards new mails for a rule, e.g. invoices to the tax adviser. As this happens unseen, codes and
 * security mails never leave the mailbox, nothing goes back to where it came from and a day has a limit.
 */
class MailForwarder
{
    /** Mails per account and day. */
    public const PER_DAY = 50;

    /** Larger attachments are named but not sent along. */
    private const MAX_BYTES = 18 * 1024 * 1024;

    public function __construct(private MailSender $sender) {}

    /**
     * Whether an address can be a target: not one of the member's own mailboxes, that could go round in circles.
     */
    public static function allows(int $userId, string $address): bool
    {
        $address = mb_strtolower(trim($address));

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false
            && MailAccount::query()->where('user_id', $userId)->get()->every(fn (MailAccount $account): bool => mb_strtolower(trim((string) $account->username)) !== $address);
    }

    /**
     * @param  \Closure(): list<array{name: string, mime: string, content: string}>  $attachments
     */
    public function forward(MailRule $rule, MailMessage $message, MailAccount $account, \Closure $attachments): bool
    {
        $target = mb_strtolower(trim((string) $rule->forward_to));
        $key = 'mail-forward:'.$account->id;

        if (! $account->smtp_host || ! self::allows($account->user_id, $target) || mb_strtolower(trim((string) $message->from_address)) === $target
            || MailSorter::isSecret($message) || RateLimiter::tooManyAttempts($key, self::PER_DAY)) {
            return false;
        }

        RateLimiter::hit($key, 86400);
        $size = 0;
        [$files, $left] = collect($attachments())->partition(function (array $file) use (&$size): bool {
            $size += strlen($file['content']);

            return $size <= self::MAX_BYTES;
        });
        $lines = [
            '---------- '.__('Forwarded automatically').' ----------',
            __('From').': '.trim($message->from_name.' <'.$message->from_address.'>'),
            __('Date').': '.$message->date?->isoFormat('LLL'),
            __('Subject').': '.$message->subject,
            '',
            (string) $message->body_text,
        ];

        if ($left->isNotEmpty()) {
            $lines[] = "\n".__('Too large to forward: :files', ['files' => $left->pluck('name')->implode(', ')]);
        }

        $this->sender->send($account, $target, 'Fwd: '.$message->subject, implode("\n", $lines), ['attachments' => array_values($files->all())]);

        return true;
    }
}
