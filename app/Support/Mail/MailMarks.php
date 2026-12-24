<?php

namespace App\Support\Mail;

use App\Enums\MailMark;
use App\Models\Collection;
use App\Models\Item;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\QuickCapture;
use Illuminate\Support\Carbon;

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
     * Marks the mail with the older ones of its conversation in the inbox, as they share one row in the
     * list. A to-do stays one task. Returns what to undo, the mail itself first.
     *
     * @return non-empty-list<array{id: int, mark: ?string, task: ?int}>
     */
    public static function setConversation(MailMessage $message, ?MailMark $mark, User $user, int $householdId): array
    {
        $before = $message->mark;
        $items = [['id' => $message->id, 'mark' => $before?->value, 'task' => self::set($message, $mark, $user, $householdId)]];

        foreach (MailThreads::conversations(collect([$message]))->slice(1) as $older) {
            if ($older->mark === $mark || ($mark === null && $older->mark !== $before) || $older->date?->isAfter($message->date)) {
                continue;
            }

            $items[] = ['id' => $older->id, 'mark' => $older->mark?->value, 'task' => null];
            $older->forceFill(['mark' => $mark, 'marked_at' => $mark ? now() : null] + ($mark === MailMark::Todo && $older->task_id === null ? ['task_id' => $message->task_id] : []))->save();
        }

        return $items;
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

    /**
     * @return array<string, array{label: string, date: string}>
     */
    public static function dueOptions(): array
    {
        return [
            'today' => ['label' => __('Today'), 'date' => today()->toDateString()],
            'tomorrow' => ['label' => __('Tomorrow'), 'date' => today()->addDay()->toDateString()],
            'week' => ['label' => __('Next week'), 'date' => today()->next(Carbon::MONDAY)->toDateString()],
        ];
    }

    /**
     * Gives the task of a to-do mail its day; returns the day when it was set.
     */
    public static function due(MailMessage $message, string $option, User $user, int $householdId): ?string
    {
        $date = self::dueOptions()[$option]['date'] ?? null;
        $task = $date && $message->task_id ? Item::query()->forHousehold($householdId)->visibleTo($user)->find($message->task_id) : null;
        $property = Collection::tasksFor($householdId)->load('properties')->systemProperty('due');

        if (! $task || ! $property) {
            return null;
        }

        $task->setPropertyValue($property, $date);
        $task->save();

        return $date;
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
