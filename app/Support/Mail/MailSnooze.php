<?php

namespace App\Support\Mail;

use App\Enums\NotificationCategory;
use App\Models\MailMessage;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Puts a mail aside until a later moment. It stays in the inbox on the server and only disappears
 * from the list of this app; at the time it comes back on top, with a notification.
 */
class MailSnooze
{
    /**
     * @return array<string, array{label: string, at: Carbon}>
     */
    public static function options(): array
    {
        $now = now();
        $options = [];

        if ($now->hour < 17) {
            $options['evening'] = ['label' => __('This evening'), 'at' => $now->copy()->setTime(18, 0)];
        }

        $options['tomorrow'] = ['label' => __('Tomorrow morning'), 'at' => $now->copy()->addDay()->setTime(8, 0)];

        if ($now->dayOfWeekIso < 5) {
            $options['weekend'] = ['label' => __('At the weekend'), 'at' => $now->copy()->next(Carbon::SATURDAY)->setTime(9, 0)];
        }

        $options['week'] = ['label' => __('Next week'), 'at' => $now->copy()->next(Carbon::MONDAY)->setTime(8, 0)];

        return $options;
    }

    /**
     * A chosen option or a date from the member; null when it is not in the future.
     */
    public static function parse(string $until): ?Carbon
    {
        try {
            $at = self::options()[$until]['at'] ?? Carbon::parse($until);
        } catch (Throwable) {
            return null;
        }

        return $at->isFuture() && $at->lessThan(now()->addYears(2)) ? $at : null;
    }

    public static function until(MailMessage $message, ?Carbon $at): void
    {
        $message->forceFill(['snoozed_until' => $at, 'woken_at' => null])->save();
    }

    /**
     * Brings back the mails whose time has come.
     */
    public static function wake(WebPush $push): int
    {
        $due = MailMessage::query()->whereNotNull('snoozed_until')->where('snoozed_until', '<=', now())->withoutBody()->with('account.user')->limit(200)->get();

        foreach ($due as $message) {
            $message->forceFill(['snoozed_until' => null, 'woken_at' => now()])->save();
            $user = $message->account->user;

            if ($user instanceof User) {
                $push->send($user, '⏰ '.($message->subject ?: __('Mail without subject')), $message->fromLabel(), route('mail.index', $message->message_id ? ['ref' => $message->message_id] : []), category: NotificationCategory::Mail->value, onTime: true);
            }
        }

        return $due->count();
    }
}
