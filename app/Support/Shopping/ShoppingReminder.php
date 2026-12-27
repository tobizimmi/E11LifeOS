<?php

namespace App\Support\Shopping;

use App\Models\ShoppingList;
use App\Models\User;
use App\Support\Navigation;
use App\Support\TaskInput;
use App\Support\Today\Decisions;
use App\Support\WebPush;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * In the afternoon: a full list nobody has planned yet comes as a notification with the days as buttons.
 * It asks about the same list again after a few days at the earliest.
 */
class ShoppingReminder
{
    /** Hours to choose from (0 = no notification). */
    public const HOURS = [0, 14, 15, 16, 17, 18];

    public const ACTIONS = ['today', 'tomorrow', 'saturday'];

    private const DEFAULT = 16;

    private const REST_DAYS = 3;

    public static function hour(User $user): int
    {
        return (int) (($user->nav_preferences ?? [])['shopping_push'] ?? self::DEFAULT);
    }

    public static function saveHour(User $user, int $hour): void
    {
        abort_unless(in_array($hour, self::HOURS, true), 422);
        $user->forceFill(['nav_preferences' => ['shopping_push' => $hour] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * Sends the notification when it is this member's hour and there is something to plan.
     */
    public static function remind(User $user, WebPush $webPush): bool
    {
        // The shops are closed on Sundays, and what waits for the end of the quiet hours comes too late.
        if (now()->hour !== self::hour($user) || today()->isSunday() || WebPush::inQuietHours($user)) {
            return false;
        }

        $household = $user->currentHousehold();
        $found = $household && isset(Navigation::modules($user)['shopping']) ? ShoppingTrip::suggestion($user, $household->id) : null;

        if ($found === null || Decisions::isPutOff($user, 'shopping:'.$found['list']->id) || ! Cache::add('shopping:asked:'.$user->id.':'.$found['list']->id, true, now()->addDays(self::REST_DAYS)->startOfDay())) {
            return false;
        }

        $list = $found['list'];
        $webPush->send(
            $user,
            '🛒 '.__('Plan the shopping?'),
            trans_choice(':count item on the list|:count items on the list', $found['count']).': '.implode(', ', $list->entries()->where('checked', false)->latest()->limit(3)->pluck('label')->all()),
            route('shopping-list.index', ['list' => $list->id]),
            actions: self::buttons($user, $list),
            onTime: true,
        );

        return true;
    }

    /**
     * "Today" means the day of the notification, so the links end with it.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function buttons(User $user, ShoppingList $list): array
    {
        $buttons = [];

        foreach (ShoppingTrip::days() as $action => $day) {
            $buttons[] = ['label' => $day['label'], 'url' => URL::temporarySignedRoute('push.shopping', now()->endOfDay(), ['user' => $user->id, 'list' => $list->id, 'action' => $action])];
        }

        return $buttons;
    }

    /**
     * Carries out a button; what somebody else planned in the meantime stays as it is.
     */
    public static function answer(User $user, int $listId, string $action): string
    {
        $list = ShoppingList::whereIn('household_id', $user->households()->pluck('households.id'))->find($listId);
        $day = ShoppingTrip::days()[$action] ?? null;

        if (! $list || ! $day || ! isset(Navigation::modules($user)['shopping'])) {
            return __('This entry no longer exists.');
        }

        if ($trip = ShoppingTrip::for($list)) {
            return __('The shopping is already planned: :day', ['day' => $trip->dueDate() ? TaskInput::dueLabel($trip->dueDate()) : __('No date')]);
        }

        ShoppingTrip::plan($user, $list, $day['date']);

        return __('Shopping is planned: :day', ['day' => $day['label']]);
    }
}
