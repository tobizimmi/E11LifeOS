<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionChange;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\UndoDelete;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Undo" and "redo" in a table: each member takes back the own last changes, step by step. Noted by
 * the ItemObserver, so it does not matter where an entry was changed. What somebody else has changed
 * since stays as it is. Deleted entries come back through UndoDelete; the tasks have rules of their
 * own (status, repetition) and are left out.
 */
class CollectionHistory
{
    /** Steps a member can go back in a table. */
    public const KEEP = 50;

    public const DAYS = 7;

    private const ATTRIBUTES = ['title', 'icon', 'parent_id', 'done'];

    /** Deleting the file is not taken back, and running numbers are given only once. */
    private const NEVER = [CollectionProperty::TYPE_FILE, CollectionProperty::TYPE_IMAGE, CollectionProperty::TYPE_AUTO_NUMBER];

    private static bool $replaying = false;

    public static function note(Item $item): void
    {
        $user = Auth::user();

        if (self::$replaying || $item->collection_id === null || $item->type === Item::TYPE_TODO || ! $user instanceof User) {
            return;
        }

        [$before, $after] = self::difference($item);

        if ($after === []) {
            return;
        }

        $step = self::step($user, $item->collection_id);
        $known = CollectionChange::where('step', $step)->where('kind', CollectionChange::ENTRY)->where('item_id', $item->id)->first();

        if ($known !== null) {
            // Saved twice in one go: the oldest and the newest value count.
            $known->update(['data' => ['before' => $known->data['before'] + $before, 'after' => $after + $known->data['after']]]);

            return;
        }

        CollectionChange::create(['user_id' => $user->id, 'collection_id' => $item->collection_id, 'item_id' => $item->id, 'step' => $step, 'kind' => CollectionChange::ENTRY, 'data' => ['before' => $before, 'after' => $after], 'created_at' => now()]);
    }

    /**
     * What changed, with the values of the fields as "p:12" (and "p:12:end").
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function difference(Item $item): array
    {
        $before = [];
        $after = [];

        foreach (self::ATTRIBUTES as $name) {
            if ($item->wasChanged($name)) {
                $before[$name] = $item->getOriginal($name);
                $after[$name] = $item->getAttribute($name);
            }
        }

        if ($item->wasChanged('content')) {
            $old = (string) (($item->getOriginal('content') ?? [])['body'] ?? '');

            if ($old !== $item->body()) {
                $before['body'] = $old;
                $after['body'] = $item->body();
            }
        }

        if ($item->wasChanged('properties')) {
            $old = $item->getOriginal('properties') ?? [];
            $new = $item->properties ?? [];

            foreach (array_keys($old + $new) as $key) {
                if (($old[$key] ?? null) != ($new[$key] ?? null) || (($old[$key] ?? null) === null) !== (($new[$key] ?? null) === null)) {
                    $before['p:'.$key] = $old[$key] ?? null;
                    $after['p:'.$key] = $new[$key] ?? null;
                }
            }
        }

        return [$before, $after];
    }

    /**
     * Everything of one request is one step. A new one ends what could be done again.
     */
    private static function step(User $user, int $collectionId): string
    {
        $key = 'collection.step.'.$user->id.'.'.$collectionId;
        $step = request()->attributes->get($key);

        if (is_string($step)) {
            return $step;
        }

        $step = (string) Str::uuid7();
        request()->attributes->set($key, $step);
        $own = fn (): Builder => self::of($user, $collectionId);
        $own()->where(fn (Builder $query) => $query->where('undone', true)->orWhere('created_at', '<', now()->subDays(self::DAYS)))->delete();
        $steps = $own()->selectRaw('step, max(id) as latest')->groupBy('step')->orderByDesc('latest')->pluck('step');

        if ($steps->count() >= self::KEEP) {
            $own()->whereIn('step', $steps->slice(self::KEEP - 1)->values())->delete();
        }

        return $step;
    }

    /**
     * @return Builder<CollectionChange>
     */
    private static function of(User $user, int $collectionId): Builder
    {
        return CollectionChange::query()->where('user_id', $user->id)->where('collection_id', $collectionId);
    }

    /**
     * Takes the last step back, or does the last one taken back again. Answers how many entries or
     * columns changed; 0 when others have changed them since, null when there is no step.
     */
    public static function go(User $user, Collection $collection, bool $back): ?int
    {
        $own = self::of($user, $collection->id)->where('created_at', '>=', now()->subDays(self::DAYS))->where('undone', ! $back);
        $step = ($back ? $own->orderByDesc('id') : $own->orderBy('id'))->value('step');

        return $step === null ? null : self::replay($user, $collection, $step, $back);
    }

    /** One step of its own: the "Undo" right after deleting a column. */
    public static function takeBack(User $user, int $collectionId, string $step): bool
    {
        $collection = Collection::query()->visibleTo($user, (int) $user->currentHousehold()?->id)->find($collectionId);

        return $collection !== null && self::of($user, $collectionId)->where('step', $step)->where('undone', false)->exists() && (int) self::replay($user, $collection, $step, true) > 0;
    }

    private static function replay(User $user, Collection $collection, string $step, bool $back): int
    {
        self::$replaying = true;

        try {
            return DB::transaction(function () use ($user, $collection, $step, $back): int {
                $changes = self::of($user, $collection->id)->where('step', $step)->orderBy('id')->get();
                $kept = CollectionProperty::where('collection_id', $collection->id)->whereNotIn('type', self::NEVER)->pluck('id')->flip()->all();
                $done = 0;

                foreach ($back ? $changes->reverse() : $changes as $change) {
                    $done += (int) ($change->kind === CollectionChange::COLUMN ? self::replayColumn($collection, $change, $back) : self::replayEntry($user, $change, $back, $kept));
                }

                self::of($user, $collection->id)->where('step', $step)->update(['undone' => $back]);

                return $done;
            });
        } finally {
            self::$replaying = false;
        }
    }

    /**
     * @param  array<int, int>  $fields  the ids of the columns that are still there
     */
    private static function replayEntry(User $user, CollectionChange $change, bool $back, array $fields): bool
    {
        $item = Item::query()->visibleTo($user)->where('collection_id', $change->collection_id)->find($change->item_id);

        if ($item === null) {
            return false;
        }

        [$from, $to] = $back ? [$change->data['after'], $change->data['before']] : [$change->data['before'], $change->data['after']];
        $values = $item->properties ?? [];

        foreach ($to as $key => $value) {
            $field = str_starts_with($key, 'p:') ? substr($key, 2) : null;

            if ($field !== null) {
                if (! isset($fields[(int) $field]) || ($values[$field] ?? null) != ($from[$key] ?? null)) {
                    continue;
                }

                $values[$field] = $value;
            } elseif ($key === 'body') {
                $item->body() === (string) $from[$key] && $item->content = ['body' => (string) $value] + ($item->content ?? []);
            } elseif ($item->getAttribute($key) == $from[$key] && ($key !== 'parent_id' || $value === null || self::mayStandBelow($item, (int) $value))) {
                $item->setAttribute($key, $value);
            }
        }

        $item->properties = array_filter($values, fn (mixed $value): bool => $value !== null) ?: null;

        return $item->isDirty() && $item->save();
    }

    private static function mayStandBelow(Item $item, int $parentId): bool
    {
        $parent = Item::where('collection_id', $item->collection_id)->find($parentId);

        return $parent !== null && EntryList::mayBelongTo($item, $parent);
    }

    /**
     * Deletes a column with what the entries have in it. Answers the token for UndoDelete.
     */
    public static function deleteColumn(CollectionProperty $property, User $user): string
    {
        $step = self::step($user, $property->collection_id);

        DB::transaction(function () use ($property, $user, $step): void {
            $row = (array) DB::table($property->getTable())->where('id', $property->id)->first();
            CollectionChange::create(['user_id' => $user->id, 'collection_id' => $property->collection_id, 'step' => $step, 'kind' => CollectionChange::COLUMN, 'data' => ['column' => $row, 'values' => self::clear($property)], 'created_at' => now()]);
            $property->delete();
        });

        return UndoDelete::tokenForStep($user, $property->collection_id, $step);
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    private static function clear(CollectionProperty $property): array
    {
        $values = [];
        $keys = array_flip([(string) $property->id, $property->id.':end']);

        foreach (Item::where('collection_id', $property->collection_id)->whereNotNull('properties')->get() as $item) {
            $own = array_intersect_key($item->properties ?? [], $keys);

            if ($own !== []) {
                $values[$item->id] = $own;
                $item->properties = array_diff_key($item->properties ?? [], $keys) ?: null;
                $item->saveQuietly();
            }
        }

        return $values;
    }

    private static function replayColumn(Collection $collection, CollectionChange $change, bool $back): bool
    {
        $id = (int) $change->data['column']['id'];
        $property = CollectionProperty::where('collection_id', $collection->id)->find($id);

        if (! $back) {
            if ($property === null) {
                return false;
            }

            // What stands in it now comes back the next time.
            $change->update(['data' => ['column' => (array) DB::table($property->getTable())->where('id', $id)->first(), 'values' => self::clear($property)]]);

            return (bool) $property->delete();
        }

        if ($property !== null || DB::table((new CollectionProperty)->getTable())->insertOrIgnore($change->data['column']) === 0) {
            return false;
        }

        foreach (Item::where('collection_id', $collection->id)->whereIn('id', array_keys($change->data['values']))->get() as $item) {
            $item->properties = $change->data['values'][$item->id] + ($item->properties ?? []);
            $item->saveQuietly();
        }

        return true;
    }
}
