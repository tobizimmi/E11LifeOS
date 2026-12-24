<?php

namespace App\Support\Mail;

use App\Enums\MailMark;
use App\Models\MailHabit;
use App\Models\MailMessage;
use App\Models\MailRule;
use App\Models\User;

/**
 * Notices when a member keeps marking the mails of a sender the same way, so the app can offer to do
 * it by itself. Only counts, nothing is guessed.
 */
class MailHabits
{
    /** Asks at these counts; whoever declines is left alone for a good while. */
    private const ASK_AT = [3, 10];

    /**
     * Counts the decision; returns the count when it is time to ask.
     */
    public static function note(User $user, MailMessage $message, MailMark $mark): ?int
    {
        $hash = MailSorter::senderHash($message->from_address);

        if ($hash === null) {
            return null;
        }

        $habit = MailHabit::query()->firstOrNew(['user_id' => $user->id, 'sender_hash' => $hash], ['mark' => $mark, 'times' => 0]);
        $habit->times = $habit->mark === $mark ? $habit->times + 1 : 1;
        $habit->mark = $mark;
        $habit->save();

        return in_array($habit->times, self::ASK_AT, true) && ! self::hasRule($user, $message) ? $habit->times : null;
    }

    /**
     * The decision was taken back.
     */
    public static function forget(User $user, MailMessage $message, MailMark $mark): void
    {
        MailHabit::query()->where('user_id', $user->id)->where('sender_hash', (string) MailSorter::senderHash($message->from_address))
            ->where('mark', $mark->value)->where('times', '>', 0)->decrement('times');
    }

    private static function hasRule(User $user, MailMessage $message): bool
    {
        return MailRule::query()->where('user_id', $user->id)->where('field', 'sender')->get()
            ->contains(fn (MailRule $rule): bool => array_intersect($rule->actions ?? [], array_column(MailMark::cases(), 'value')) !== [] && $rule->matches($message));
    }
}
