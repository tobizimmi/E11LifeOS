<?php

namespace App\Support;

use App\Events\HouseholdItemsChanged;
use App\Models\Attachment;
use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\TrashEntry;
use App\Models\User;
use App\Support\Collections\CollectionHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Deleting without asking first, because it can be taken back for ten minutes: the row is kept with
 * everything the database deletes or detaches along with it (comments, tags, links, references).
 * Most kinds of records go to the trash with their files ({@see Trash}); of the others files are
 * gone for good, so they still ask ({@see question()}).
 */
class UndoDelete
{
    private const MINUTES = 10;

    /** Files of the record itself, deleted along with it. */
    private const FILE_COLUMNS = ['receipt_path', 'front_image_path', 'back_image_path'];

    /**
     * Deletes the record; the token takes it back, null when files make that impossible.
     */
    public static function delete(User $user, Model $record): ?string
    {
        if (Trash::covers($record)) {
            $entry = DB::transaction(fn (): ?TrashEntry => Trash::delete($user, $record));

            return $entry ? self::token(['user' => $user->id, 'trash' => $entry->id]) : null;
        }

        if (self::hasFiles($record)) {
            $record->delete();

            return null;
        }

        return DB::transaction(function () use ($user, $record): string {
            $kept = self::snapshot($record);

            // The preview picture of a bookmark is deleted with it; the link itself is what matters.
            if ($record->getTable() === 'bookmarks') {
                $kept['rows'][0][1]['image_path'] = null;
            }

            $record->delete();

            return self::token(['user' => $user->id] + $kept);
        });
    }

    /**
     * The row of a record with everything the database deletes or detaches along with it.
     *
     * @param  list<string>  $without  tables that are left out
     * @return array{rows: list<array{0: string, 1: array<string, mixed>}>, references: list<array{0: string, 1: string, 2: list<mixed>, 3: mixed}>}
     */
    public static function snapshot(Model $record, array $without = []): array
    {
        $table = $record->getTable();
        $dependents = self::dependents($table, [$record->getKey()], $without);
        $rows = [[$table, (array) DB::table($table)->where('id', $record->getKey())->first()], ...$dependents['rows']];

        return ['rows' => [...$rows, ...self::documentRows($rows), ...self::linkRows($record)], 'references' => $dependents['references']];
    }

    /**
     * @param  array<string, mixed>  $kept
     */
    private static function token(array $kept): string
    {
        $token = Str::random(40);
        Cache::put(self::key($token), Crypt::encryptString(serialize($kept)), now()->addMinutes(self::MINUTES));

        return $token;
    }

    /**
     * A token for a step of a table (a deleted column) instead of a record.
     */
    public static function tokenForStep(User $user, int $collectionId, string $step): string
    {
        return self::token(['user' => $user->id, 'collection' => $collectionId, 'step' => $step]);
    }

    /**
     * Brings a deleted record back; false when it is too late or not the member's own deletion.
     */
    public static function restore(User $user, string $token): bool
    {
        $stored = Cache::get(self::key($token));
        $kept = is_string($stored) ? unserialize(Crypt::decryptString($stored), ['allowed_classes' => false]) : null;

        if (! is_array($kept) || $kept['user'] !== $user->id) {
            return false;
        }

        Cache::forget(self::key($token));

        if (isset($kept['step'])) {
            return CollectionHistory::takeBack($user, $kept['collection'], $kept['step']);
        }

        if (isset($kept['trash'])) {
            $entry = TrashEntry::where('user_id', $user->id)->find($kept['trash']);

            return $entry !== null && Trash::restore($entry);
        }

        return self::putBack($kept['rows'], $kept['references']);
    }

    /**
     * Writes the rows of a snapshot back; false when the record exists again or belongs to something that is gone.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @param  list<array{0: string, 1: string, 2: list<mixed>, 3: mixed}>  $references
     */
    public static function putBack(array $rows, array $references): bool
    {
        return DB::transaction(function () use ($rows, $references): bool {
            [$table, $main] = $rows[0];

            if (DB::table($table)->where('id', $main['id'])->exists()) {
                return false;
            }

            // What it only pointed to (a space, a category) may be gone by now; what it belonged to must exist.
            if (DB::table($table)->insertOrIgnore(self::withoutLostReferences($table, $main)) === 0) {
                return false;
            }

            foreach (array_slice($rows, 1) as [$name, $row]) {
                DB::table($name)->insertOrIgnore($row);
            }

            foreach ($references as [$name, $column, $ids, $id]) {
                // Untouched since: still empty, or (subpages) moved up to the parent of the deleted page.
                DB::table($name)->whereIn('id', $ids)->where(fn ($query) => $query->whereNull($column)->when(($main[$column] ?? null) !== null, fn ($query) => $query->orWhere($column, $main[$column])))->update([$column => $id]);
            }

            if ($table === (new Item)->getTable()) {
                HouseholdItemsChanged::dispatch((int) $main['household_id'], (string) $main['type']);
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function withoutLostReferences(string $table, array $row): array
    {
        foreach (self::foreignKeys() as $parent => $children) {
            foreach ($children as [$child, $column, $action]) {
                if ($child === $table && $action === 'set null' && ($row[$column] ?? null) !== null && ! DB::table($parent)->where('id', $row[$column])->exists()) {
                    $row[$column] = null;
                }
            }
        }

        return $row;
    }

    /**
     * Whether something would be lost for good with the record.
     */
    public static function hasFiles(Model $record): bool
    {
        // In the trash the files wait as well.
        return ! Trash::covers($record) && (($record instanceof Item && $record->attachments()->exists())
            || self::hasOwnFiles($record)
            || ExternalLink::where('linkable_type', Str::snake(class_basename($record)))->where('linkable_id', $record->getKey())->whereNotNull('path')->exists());
    }

    private static function hasOwnFiles(Model $record): bool
    {
        return collect(self::FILE_COLUMNS)->contains(fn (string $column): bool => filled($record->getAttributes()[$column] ?? null));
    }

    /**
     * The ones of a list that have files, in one go.
     *
     * @param  iterable<Model>  $records  all of the same kind
     * @return list<int>
     */
    public static function withFiles(iterable $records): array
    {
        $records = collect($records);

        if (! ($first = $records->first()) || Trash::covers($first)) {
            return [];
        }

        $ids = $records->map(fn (Model $record): int => (int) $record->getKey());

        return ExternalLink::where('linkable_type', Str::snake(class_basename($first)))->whereIn('linkable_id', $ids)->whereNotNull('path')->pluck('linkable_id')
            ->when($first instanceof Item, fn (Collection $found): Collection => $found->concat(Attachment::whereIn('item_id', $ids)->pluck('item_id')))
            ->concat($records->filter(fn (Model $record): bool => self::hasOwnFiles($record))->map(fn (Model $record): int => (int) $record->getKey()))
            ->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * The question before deleting, only for records that cannot come back.
     */
    public static function question(?Model $record, string $question): ?string
    {
        return $record && self::hasFiles($record) ? $question.' '.__('Its files are gone for good.') : null;
    }

    /**
     * The rows that go with the given ones, and those that lose their reference, following the
     * foreign keys.
     *
     * @param  array<int, mixed>  $ids
     * @param  list<string>  $without
     * @return array{rows: list<array{0: string, 1: array<string, mixed>}>, references: list<array{0: string, 1: string, 2: list<mixed>, 3: mixed}>}
     */
    private static function dependents(string $table, array $ids, array $without = []): array
    {
        $rows = [];
        $references = [];

        foreach (self::foreignKeys()[$table] ?? [] as [$child, $column, $action]) {
            if (in_array($child, $without, true)) {
                continue;
            }

            foreach (array_chunk($ids, 500) as $some) {
                $found = DB::table($child)->whereIn($column, $some)->get();

                if ($found->isEmpty()) {
                    continue;
                }

                if ($action === 'set null') {
                    foreach ($found->whereNotNull('id')->groupBy($column) as $id => $group) {
                        $references[] = [$child, $column, $group->pluck('id')->all(), $id];
                    }
                }

                // Files of a deleted entry are cleared away later on, although their row stays at first.
                if ($action === 'cascade' || $child === 'attachments') {
                    array_push($rows, ...$found->map(fn (object $row): array => [$child, (array) $row])->all());
                }

                if ($action === 'cascade') {
                    $below = self::dependents($child, $found->pluck('id')->filter()->values()->all(), $without);
                    array_push($rows, ...$below['rows']);
                    array_push($references, ...$below['references']);
                }
            }
        }

        return ['rows' => $rows, 'references' => $references];
    }

    /**
     * Documents hanging on any of the rows; they name the kind of record instead of a foreign key.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private static function documentRows(array $rows): array
    {
        return collect($rows)->groupBy('0')->flatMap(fn (Collection $group, string $table) => $group->pluck('1.id')->filter()->chunk(500)->flatMap(
            fn (Collection $ids) => DB::table('external_links')->where('linkable_type', Str::singular($table))->whereIn('linkable_id', $ids)->get()->map(fn (object $row): array => ['external_links', (array) $row]),
        ))->values()->all();
    }

    /**
     * Links have no foreign key: they name the kind of record.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private static function linkRows(Model $record): array
    {
        $type = $record instanceof Item ? Links::ITEM : LinkTargets::typeOf($record);

        if ($type !== null) {
            return DB::table('links')->where(fn ($query) => $query->where('from_type', $type)->where('from_id', $record->getKey()))->orWhere(fn ($query) => $query->where('to_type', $type)->where('to_id', $record->getKey()))->get()->map(fn (object $row): array => ['links', (array) $row])->values()->all();
        }

        return [];
    }

    /**
     * Who points to a table: [child table, column, what happens on delete]. Read from the database
     * once per state of the migrations.
     *
     * @return array<string, list<array{0: string, 1: string, 2: string}>>
     */
    private static function foreignKeys(): array
    {
        return Cache::remember('undo:foreign-keys:'.DB::table('migrations')->max('id'), now()->addWeek(), function (): array {
            $keys = [];

            foreach (Schema::getTableListing(schemaQualified: false) as $table) {
                foreach (Schema::getForeignKeys($table) as $key) {
                    $keys[$key['foreign_table']][] = [$table, $key['columns'][0], mb_strtolower((string) $key['on_delete'])];
                }
            }

            return $keys;
        });
    }

    private static function key(string $token): string
    {
        return 'undo:'.hash('sha256', $token);
    }
}
