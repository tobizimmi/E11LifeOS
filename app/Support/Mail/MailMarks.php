<?php

namespace App\Support\Mail;

use App\Enums\MailMark;
use App\Models\Item;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\QuickCapture;

/**
 * Sets and removes the marks of a mail. "To do" also creates a task that links back to the mail; the
 * task is private, as the mail is.
 */
class MailMarks
{
    /**
     * @return ?int The task that was created for it.
     */
    public static function set(MailMessage $message, ?MailMark $mark, User $user, int $householdId): ?int
    {
        $created = null;

        if ($mark === MailMark::Todo && (! $message->task || $message->task->done)) {
            $created = self::createTask($message, $user, $householdId);
        }

        $message->forceFill([
            'mark' => $mark, 'marked_at' => $mark ? now() : null, 'woken_at' => null, 'snoozed_until' => null,
            'sender_hash' => MailSorter::senderHash($message->from_address),
        ] + ($created ? ['task_id' => $created, 'processed_as' => 'task'] : []))->save();

        return $created;
    }

    /**
     * Takes a mark back: the earlier one returns and a task made just for it disappears.
     */
    public static function undo(MailMessage $message, ?MailMark $before, ?int $createdTask, User $user, int $householdId): void
    {
        if ($createdTask && $message->task_id === $createdTask) {
            Item::query()->forHousehold($householdId)->visibleTo($user)->find($createdTask)?->delete();
            $message->forceFill(['task_id' => null, 'processed_as' => null]);
        }

        $message->forceFill(['mark' => $before, 'marked_at' => $before ? now() : null])->save();
    }

    private static function createTask(MailMessage $message, User $user, int $householdId): ?int
    {
        $task = QuickCapture::task($user, $householdId, trim((string) $message->subject) ?: __('Mail without subject'), private: true);

        if ($task === null) {
            return null;
        }

        $lines = [__('Mail from :sender', ['sender' => $message->fromLabel()])];

        if ($message->message_id) {
            $lines[] = '[📧 '.__('Open mail').']('.route('mail.index', ['ref' => $message->message_id]).')';
        }

        $task->forceFill(['content' => [...((array) $task->content), 'body' => implode("\n\n", $lines)]])->saveQuietly();

        return $task->id;
    }
}
