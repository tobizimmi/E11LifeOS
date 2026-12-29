<?php

namespace App\Support\Shopping;

use App\Models\Share;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\ShoppingListReminder;
use App\Models\User;
use App\Support\InAppNotifications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The shopping lists as one member sees them: those of the household, and those other households share
 * through a group. A shared one arrives as an invitation; accepted it stands beside the own ones. Each
 * member chooses a standard list for everything that is added quickly – it may be a shared one.
 *
 * Kept in users.nav_preferences.shopping. It only orders what the member may see anyway: whether they may
 * is always asked anew, so a list that is no longer shared is gone at once.
 */
class MyLists
{
    /**
     * Every list the member may open.
     *
     * @return Builder<ShoppingList>
     */
    public static function query(User $user, int $householdId): Builder
    {
        return ShoppingList::query()->where(fn (Builder $query) => $query->where('household_id', $householdId)->orWhereIn('id', ShoppingList::sharedIdsFor($user)));
    }

    public static function find(User $user, int $householdId, ?int $id): ?ShoppingList
    {
        return $id === null ? null : self::query($user, $householdId)->find($id);
    }

    /**
     * Entries of these lists.
     *
     * @return Builder<ShoppingListEntry>
     */
    public static function entries(User $user, int $householdId): Builder
    {
        return ShoppingListEntry::query()->where(fn (Builder $query) => $query->where('household_id', $householdId)->orWhereIn('shopping_list_id', ShoppingList::sharedIdsFor($user)));
    }

    /**
     * @return Builder<ShoppingListReminder>
     */
    public static function notes(User $user, int $householdId): Builder
    {
        return ShoppingListReminder::query()->whereIn('shopping_list_id', self::query($user, $householdId)->select('id'));
    }

    /**
     * Where quickly added items go: the list the member chose, otherwise the first one of the household.
     */
    public static function standard(User $user, int $householdId): ShoppingList
    {
        return self::accepted($user, $householdId, self::preferences($user)['standard']) ?? ShoppingList::defaultFor($householdId);
    }

    /**
     * The same for what stays in the household (pantry, gifts, stores): never a list of others.
     */
    public static function ownStandard(User $user, int $householdId): ShoppingList
    {
        $list = self::standard($user, $householdId);

        return $list->household_id === $householdId ? $list : ShoppingList::defaultFor($householdId);
    }

    public static function setStandard(User $user, int $householdId, ShoppingList $list): void
    {
        $list = self::find($user, $householdId, $list->id) ?? abort(404);
        abort_unless(self::accepted($user, $householdId, $list->id) !== null, 422, __('Please accept the list first.'));
        self::save($user, ['standard' => $list->id]);
    }

    /**
     * One of the own household, or a shared one the member said yes to. Its content is shown only then.
     */
    public static function accepted(User $user, int $householdId, ?int $id): ?ShoppingList
    {
        $list = self::find($user, $householdId, $id);

        return $list && ($list->household_id === $householdId || in_array($list->id, self::preferences($user)['accepted'], true)) ? $list : null;
    }

    /** Turns a declined list back into an invitation. */
    public static function askAgain(User $user, ShoppingList $list): void
    {
        self::save($user, ['declined' => array_diff(self::preferences($user)['declined'], [$list->id])]);
    }

    /**
     * Lists of others say whose they are: many households have an "Einkaufsliste".
     */
    public static function label(ShoppingList $list, int $householdId): string
    {
        return $list->household_id === $householdId ? $list->name : $list->name.' · '.self::ownerName($list);
    }

    public static function ownerName(ShoppingList $list): string
    {
        return $list->sharerName() ?? (string) $list->household()->value('name');
    }

    public static function accept(User $user, ShoppingList $list): void
    {
        $preferences = self::preferences($user);
        self::save($user, ['accepted' => [...array_diff($preferences['accepted'], [$list->id]), $list->id], 'declined' => array_diff($preferences['declined'], [$list->id])]);
    }

    /**
     * Takes a shared list out of the bar (or never puts it there); it can be accepted again later.
     */
    public static function decline(User $user, ShoppingList $list): void
    {
        $preferences = self::preferences($user);
        self::save($user, [
            'accepted' => array_diff($preferences['accepted'], [$list->id]),
            'declined' => [...array_diff($preferences['declined'], [$list->id]), $list->id],
            'standard' => $preferences['standard'] === $list->id ? null : $preferences['standard'],
        ]);
    }

    /**
     * The own lists in their order, then the accepted ones of others.
     *
     * @return Collection<int, ShoppingList>
     */
    public static function shown(User $user, int $householdId): Collection
    {
        $own = ShoppingList::where('household_id', $householdId)->orderBy('position')->orderBy('id')->withCount(self::open())->get();

        return $own->concat(self::shared($user, $householdId, 'accepted'));
    }

    /**
     * Shared lists that wait for an answer, or that were declined.
     *
     * @param  'accepted'|'declined'|'invited'  $state
     * @return Collection<int, ShoppingList>
     */
    public static function shared(User $user, int $householdId, string $state): Collection
    {
        $preferences = self::preferences($user);

        return ShoppingList::query()->whereIn('id', ShoppingList::sharedIdsFor($user))->where('household_id', '!=', $householdId)
            ->when($state === 'invited', fn (Builder $query) => $query->whereNotIn('id', [...$preferences['accepted'], ...$preferences['declined']]), fn (Builder $query) => $query->whereIn('id', $preferences[$state === 'accepted' ? 'accepted' : 'declined']))
            ->with('household', 'creator')->withCount(self::open())->orderBy('name')->get();
    }

    /**
     * Tells the members of a group in the bell that a list waits for them.
     */
    public static function invite(Share $share): void
    {
        $list = $share->shareable;

        if (! $list instanceof ShoppingList) {
            return;
        }

        foreach ($share->group->users()->get() as $member) {
            if ($member->id !== $share->shared_by && $member->currentHousehold()?->id !== $list->household_id) {
                InAppNotifications::record($member, __(':name shares the shopping list “:list” with you', ['name' => $share->sharer->name ?? __('Someone'), 'list' => $list->name]), __('Accept it and it stands beside your own lists.'), route('shopping-list.index'));
            }
        }
    }

    /**
     * @return array<string, \Closure>
     */
    private static function open(): array
    {
        return ['entries as open_count' => fn (Builder $query) => $query->where('checked', false)];
    }

    /**
     * @return array{standard: ?int, accepted: list<int>, declined: list<int>}
     */
    private static function preferences(User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['shopping'] ?? [];

        return [
            'standard' => isset($stored['standard']) ? (int) $stored['standard'] : null,
            'accepted' => array_map(intval(...), $stored['accepted'] ?? []),
            'declined' => array_map(intval(...), $stored['declined'] ?? []),
        ];
    }

    /**
     * @param  array{standard?: ?int, accepted?: array<int>, declined?: array<int>}  $changes
     */
    private static function save(User $user, array $changes): void
    {
        $preferences = array_merge(self::preferences($user), $changes);
        $user->forceFill(['nav_preferences' => ['shopping' => ['standard' => $preferences['standard'], 'accepted' => array_values($preferences['accepted']), 'declined' => array_values($preferences['declined'])]] + ($user->nav_preferences ?? [])])->save();
    }
}
