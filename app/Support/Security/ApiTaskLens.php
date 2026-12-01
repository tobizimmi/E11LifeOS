<?php

namespace App\Support\Security;

use App\Models\ApiToken;
use App\Models\Item;
use App\Models\Space;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The app's side of the private/work separation (see App\Support\TaskContext for the web): normal
 * answers never contain work tasks, and reading or changing one needs the password to be confirmed
 * for the token within the last 15 minutes.
 */
class ApiTaskLens
{
    public static function unlocked(): bool
    {
        $token = request()->attributes->get('api_token');

        return $token instanceof ApiToken && ApiConfirmation::isConfirmed($token);
    }

    /** Answers with 423 (like the other sensitive areas) unless the password was confirmed. */
    public static function requireUnlocked(): void
    {
        if (! self::unlocked()) {
            throw new HttpResponseException(response()->json(['success' => false, 'error' => __('Please confirm your password to open this area.'), 'confirmation_required' => true], 423)
                ->header('Cache-Control', 'no-store'));
        }
    }

    public static function guard(Item $item): void
    {
        if (self::isWork($item)) {
            self::requireUnlocked();
        }
    }

    public static function isWork(Item $item): bool
    {
        return $item->space_id !== null
            && Space::whereKey($item->space_id)->where('context', Space::CONTEXT_WORK)->exists();
    }

    /**
     * Ids to leave out of mixed lists (today, calendar, widgets) – always, because the app keeps
     * those answers on the device.
     *
     * @return list<int>
     */
    public static function workTaskIds(int $householdId): array
    {
        return Item::query()->forHousehold($householdId)->inTaskLens(Space::CONTEXT_WORK, $householdId)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    public static function withoutWorkEvents(array $events, int $householdId): array
    {
        $hidden = self::workTaskIds($householdId);

        return array_values(array_filter($events, fn (array $event) => ! in_array($event['task_id'], $hidden, true)));
    }
}
