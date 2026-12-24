<?php

namespace App\Support\Mail;

use App\Enums\MailMark;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailRule;
use App\Models\PaperlessInstance;
use App\Models\User;
use App\Support\Paperless\PaperlessUploader;
use App\Support\QuickCapture;
use App\Support\Security\VirusScanner;
use Throwable;

/**
 * What a member's rule does besides sorting (archive, task, Paperless, forwarding). Collected while a mailbox is
 * being read and carried out afterwards, as the actions open the mailbox again.
 */
class MailRuleActions
{
    /** Attachment types that can be archived to Paperless. */
    public const PAPERLESS_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic'];

    /** @var list<array{rule: MailRule, message: MailMessage}> */
    private array $waiting = [];

    public function remember(MailRule $rule, MailMessage $message): void
    {
        $rule->increment('hits');

        // Old mails loaded for the first time are only sorted: no tasks or uploads for last year's mail.
        if (($rule->actions ?? []) !== [] && $message->date?->isAfter(now()->subDays(2)) && $message->processed_as === null) {
            $this->waiting[] = ['rule' => $rule, 'message' => $message];
        }
    }

    public function run(MailAccount $account): void
    {
        $waiting = $this->waiting;
        $this->waiting = [];
        $user = $account->user;

        if ($waiting === [] || ! $user instanceof User) {
            return;
        }

        $archive = collect();

        foreach ($waiting as ['rule' => $rule, 'message' => $message]) {
            foreach ($rule->actions ?? [] as $action) {
                try {
                    match ($action) {
                        'todo' => $message->mark === null ? MailMarks::set($message, MailMark::Todo, $user, $account->household_id) : null,
                        'task' => $this->task($message, $user, $account->household_id),
                        'paperless' => $this->paperless($message, $account, $user),
                        'forward' => $this->forward($rule, $message, $account),
                        'archive' => $archive->push($message),
                        default => null,
                    };
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        rescue(fn () => app(MailTidy::class)->archive($account, $archive, automatic: true));
    }

    private function task(MailMessage $message, User $user, int $householdId): void
    {
        $task = QuickCapture::task($user, $householdId, trim((string) $message->subject) ?: __('Mail without subject'));

        if ($task !== null && $message->message_id) {
            $task->forceFill(['content' => [...((array) $task->content), 'body' => '[📧 '.__('Open mail').']('.route('mail.index', ['ref' => $message->message_id]).')']])->saveQuietly();
        }

        $message->forceFill(['processed_as' => 'task'])->save();
    }

    private function paperless(MailMessage $message, MailAccount $account, User $user): void
    {
        $instance = PaperlessInstance::defaultFor($user);
        $wanted = array_filter($message->attachments_meta ?? [], fn (array $meta): bool => in_array($meta['mime'], self::PAPERLESS_TYPES, true));

        if ($instance === null || $wanted === []) {
            return;
        }

        $attachments = $this->attachments($message, $account);

        foreach ($wanted as $index => $meta) {
            $content = $attachments[$index]['content'] ?? '';

            if ($content === '' || ! $this->isClean($content)) {
                continue;
            }

            app(PaperlessUploader::class)->store($instance, $user, $account->household_id, $content, mb_substr($meta['name'], 0, 255), mb_substr(pathinfo($meta['name'], PATHINFO_FILENAME) ?: (string) $message->subject, 0, 255));
        }
    }

    private function forward(MailRule $rule, MailMessage $message, MailAccount $account): void
    {
        // An infected attachment is left out, the text still goes on.
        $files = fn (): array => $message->has_attachments ? array_values(array_filter($this->attachments($message, $account), fn (array $file): bool => $file['content'] !== '' && $this->isClean($file['content']))) : [];

        if (app(MailForwarder::class)->forward($rule, $message, $account, $files) && $message->processed_as === null) {
            $message->forceFill(['processed_as' => 'forward'])->save();
        }
    }

    /**
     * @return list<array{name: string, mime: string, content: string}>
     */
    private function attachments(MailMessage $message, MailAccount $account): array
    {
        $mailbox = app(Mailbox::class);

        try {
            $mailbox->open($account->imapConfig(), false);
            $mailbox->selectFolder($message->folder);

            return MimeMessage::parse($mailbox->uidFetch($message->uid)['raw'])->attachments;
        } finally {
            rescue(fn () => $mailbox->logout(), report: false);
        }
    }

    private function isClean(string $content): bool
    {
        if (! VirusScanner::isEnabled()) {
            return true;
        }

        $status = app(VirusScanner::class)->scanString($content)['status'];

        return $status !== VirusScanner::INFECTED && ! ($status === VirusScanner::UNAVAILABLE && config('security.clamav.fail_closed'));
    }
}
