<?php

namespace App\Support\Shopping;

use App\Models\Item;
use App\Models\ShoppingList;
use App\Models\User;
use App\Support\QuickCapture;
use App\Support\Today\Replan;
use App\Support\Today\TaskHandover;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Going shopping as a part of the day: a task that belongs to a shopping list. There is one open per
 * list; it knows how much is on the list and ticks itself off when the list is empty. From a number
 * of items on that the member chooses, the overview suggests to plan it.
 */
class ShoppingTrip
{
    /** Minutes it takes in the plan of a day, until the member changes the duration of the task. */
    public const MINUTES = 45;

    /** From how many open items on it is suggested (0 = never). */
    public const CHOICES = [0, 5, 8, 12, 20];

    private const DEFAULT = 8;

    /** Ticked an item off by mistake: within these minutes the task opens again with it. */
    private const REOPEN_MINUTES = 15;

    private static bool $refilling = false;

    public static function threshold(User $user): int
    {
        return (int) (($user->nav_preferences ?? [])['shopping_ask'] ?? self::DEFAULT);
    }

    public static function saveThreshold(User $user, int $items): void
    {
        abort_unless(in_array($items, self::CHOICES, true), 422);
        $user->forceFill(['nav_preferences' => ['shopping_ask' => $items] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * The fullest list worth a trip that nobody has planned yet, with its open items.
     *
     * @return array{list: ShoppingList, count: int}|null
     */
    public static function suggestion(User $user, int $householdId): ?array
    {
        $from = self::threshold($user);

        if ($from === 0) {
            return null;
        }

        $counts = self::counts(ShoppingList::where('household_id', $householdId)->whereNotIn('id', self::open($householdId)->pluck('shopping_list_id'))->pluck('id'));
        arsort($counts);
        $id = array_key_first($counts);
        $list = $id !== null && $counts[$id] >= $from ? ShoppingList::find($id) : null;

        return $list ? ['list' => $list, 'count' => $counts[$id]] : null;
    }

    public static function for(ShoppingList $list): ?Item
    {
        return self::open($list->household_id)->firstWhere('shopping_list_id', $list->id);
    }

    /**
     * Puts the shopping on a day: a new task for the member, or the one there is moves.
     */
    public static function plan(User $user, ShoppingList $list, string $date): Item
    {
        if ($trip = self::for($list)) {
            Replan::move($trip, $date);

            return $trip;
        }

        $trip = QuickCapture::task($user, $list->household_id, __('Go shopping'), $date) ?? abort(422);
        // Whoever plans it goes; the others see it as planned.
        $assignee = TaskHandover::assigneeProperty($trip);

        if ($assignee) {
            $trip->setPropertyValue($assignee, $user->id);
        }

        $trip->forceFill([
            'title' => ShoppingList::where('household_id', $list->household_id)->count() > 1 ? __('Shopping: :list', ['list' => $list->name]) : __('Go shopping'),
            'estimate_minutes' => self::usualMinutes($list),
            'shopping_list_id' => $list->id,
        ])->save();

        return $trip;
    }

    /**
     * As long as the last trip with this list took.
     */
    private static function usualMinutes(ShoppingList $list): int
    {
        return (int) (Item::query()->forHousehold($list->household_id)->ofType(Item::TYPE_TODO)->where('shopping_list_id', $list->id)
            ->where('done', true)->whereNotNull('estimate_minutes')->latest('completed_at')->value('estimate_minutes') ?? self::MINUTES);
    }

    /**
     * The days offered with one tap, by action.
     *
     * @return array<string, array{label: string, date: string}>
     */
    public static function days(): array
    {
        $saturday = today()->isSaturday() ? today() : today()->next(Carbon::SATURDAY);
        $days = [
            'today' => ['label' => __('Today'), 'date' => today()->toDateString()],
            'tomorrow' => ['label' => __('Tomorrow'), 'date' => today()->addDay()->toDateString()],
        ];

        return in_array($saturday->toDateString(), array_column($days, 'date'), true)
            ? $days
            : $days + ['saturday' => ['label' => __('Saturday'), 'date' => $saturday->toDateString()]];
    }

    /**
     * Open items of the lists, by list.
     *
     * @param  iterable<int, int|null>  $listIds
     * @return array<int, int>
     */
    public static function counts(iterable $listIds): array
    {
        $ids = collect($listIds)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : ShoppingList::whereKey($ids)->withCount(['entries as open_count' => fn ($query) => $query->where('checked', false)])->pluck('open_count', 'id')->map(fn (mixed $count): int => (int) $count)->all();
    }

    /**
     * After an item was ticked off or deleted: with nothing left the shopping is done.
     */
    public static function finishIfEmpty(ShoppingList $list): void
    {
        if (! $list->entries()->where('checked', false)->exists()) {
            self::for($list)?->update(['done' => true]);
        }
    }

    /**
     * An item was put back on the list: a trip that just ended goes on.
     */
    public static function goOn(ShoppingList $list): void
    {
        if (! self::$refilling && self::for($list) === null) {
            Item::query()->forHousehold($list->household_id)->ofType(Item::TYPE_TODO)->where('shopping_list_id', $list->id)
                ->where('done', true)->where('completed_at', '>=', now()->subMinutes(self::REOPEN_MINUTES))->latest('completed_at')->first()?->update(['done' => false]);
        }
    }

    /**
     * Putting everything back for the next time is no mistake: the finished trip stays finished.
     *
     * @param  Closure(): void  $work
     */
    public static function refill(Closure $work): void
    {
        self::$refilling = true;

        try {
            $work();
        } finally {
            self::$refilling = false;
        }
    }

    public static function isRefilling(): bool
    {
        return self::$refilling;
    }

    /**
     * @return Collection<int, Item>
     */
    private static function open(int $householdId): Collection
    {
        return Item::query()->forHousehold($householdId)->ofType(Item::TYPE_TODO)->whereNotNull('shopping_list_id')->where('done', false)->get()->toBase();
    }
}
