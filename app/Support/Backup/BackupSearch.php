<?php

namespace App\Support\Backup;

use App\Models\Attachment;
use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\PageRevision;
use App\Models\Recipe;
use App\Models\User;
use App\Support\RecipeHistory;
use App\Support\RecordHistory;
use App\Support\Trash;
use App\Support\UndoDelete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Finds single records in a backup and brings them back: what is missing today goes to the trash (and
 * from there back to its place), what looks different today gets its old values as an earlier version.
 * An administrator finds only what they may see in the app as well.
 */
class BackupSearch
{
    public const MOST = 50;

    /**
     * The backups on this server, newest first.
     *
     * @return array<string, array{path: string, at: Carbon, files: bool}>
     */
    public static function sources(): array
    {
        $nightly = File::glob(rtrim((string) config('backup.path'), '/').'/e11lifeos-*.zip');

        return collect([...$nightly, ...DatabaseSnapshots::all()])->mapWithKeys(fn (string $path): array => preg_match('/(\d{4}-\d{2}-\d{2}-\d{6})/', basename($path), $match) === 1
            ? [basename($path) => ['path' => $path, 'at' => Carbon::createFromFormat('Y-m-d-His', $match[1]) ?? now(), 'files' => str_ends_with($path, '.zip')]] : [])
            ->sortByDesc('at')->all();
    }

    /**
     * What can be looked for: records that belong to a household or a member themselves.
     *
     * @return array<string, string> class name => label
     */
    public static function kinds(): array
    {
        return collect(Trash::kinds())->reject(fn (string $class): bool => in_array($class, [Attachment::class, ExternalLink::class], true))
            ->filter(fn (string $class): bool => array_intersect(['household_id', 'user_id'], self::columns((new $class)->getTable())) !== [])
            ->mapWithKeys(fn (string $class): array => [class_basename($class) => Trash::label($class)])->sort()->all();
    }

    /**
     * @return list<array{id: int, title: string, state: string, at: ?string}> state: missing, different or same
     */
    public static function find(User $user, string $source, string $kind, string $words): array
    {
        $class = self::classOf($kind);
        $table = (new $class)->getTable();
        $found = [];

        foreach (self::reader($source)->rows([$table]) as [, $row]) {
            if (! self::maySee($user, $row)) {
                continue;
            }

            $old = self::model($class, $row);
            $title = Trash::titleOf($old);

            if (trim($words) !== '' && mb_stripos($title, trim($words)) === false) {
                continue;
            }

            $found[] = ['id' => (int) $row['id'], 'title' => $title, 'old' => $old, 'at' => $row['updated_at'] ?? $row['created_at'] ?? null];
        }

        // The latest ones first; comparing is only worth it for what is shown.
        usort($found, fn (array $a, array $b): int => $b['id'] <=> $a['id']);
        $found = array_slice($found, 0, self::MOST);
        $now = $class::query()->whereKey(array_column($found, 'id'))->get()->keyBy(fn (Model $record): int => (int) $record->getKey());

        return array_map(fn (array $hit): array => [
            'id' => $hit['id'], 'title' => $hit['title'], 'at' => $hit['at'],
            'state' => ! $now->has($hit['id']) ? 'missing' : (self::differs($hit['old'], $now[$hit['id']]) ? 'different' : 'same'),
        ], $found);
    }

    /**
     * Brings one record; says where it is now ("trash", "changed", "page", "recipe"), null when nothing differs.
     */
    public static function take(User $user, string $source, string $kind, int $id): ?string
    {
        $class = self::classOf($kind);
        $table = (new $class)->getTable();
        $reader = self::reader($source);
        $main = null;

        foreach ($reader->rows([$table]) as [, $row]) {
            if ((int) $row['id'] === $id) {
                $main = $row;
                break;
            }
        }

        abort_unless($main !== null && self::maySee($user, $main), 404);
        $old = self::model($class, $main);
        $record = $class::query()->find($id);

        if ($record !== null) {
            return self::noteOlderState($user, $old, $record);
        }

        $kept = self::withDependents($reader, $table, $main);
        $folder = (string) Str::uuid();
        Trash::store($user, $old, $kept, $folder, self::unpack($source, $kept['rows'], $folder));

        return 'trash';
    }

    private static function noteOlderState(User $user, Model $old, Model $record): ?string
    {
        if ($record instanceof Recipe && $old instanceof Recipe) {
            return RecipeHistory::noteFromBackup($old, $record) ? 'recipe' : null;
        }

        if ($record instanceof Item && $old instanceof Item && $record->type === Item::TYPE_NOTE) {
            if ($old->title === $record->title && $old->body() === $record->body()) {
                return null;
            }

            PageRevision::create(['item_id' => $record->id, 'user_id' => $user->id, 'title' => mb_substr((string) $old->title, 0, 255), 'body' => $old->body()]);

            return 'page';
        }

        return RecordHistory::noteFromBackup($user, $old, $record) !== null ? 'changed' : null;
    }

    private static function differs(Model $old, Model $record): bool
    {
        $skip = ['updated_at' => 1, 'position' => 1];
        $plain = fn (Model $model): string => (string) json_encode(collect(array_diff_key($model->attributesToArray(), $skip))->sortKeys()->map(fn (mixed $value): mixed => is_numeric($value) ? (float) $value : $value));

        return $plain($old) !== $plain($record);
    }

    /**
     * Everything that hangs on the record, level by level.
     *
     * @param  array<string, mixed>  $main
     * @return array{rows: list<array{0: string, 1: array<string, mixed>}>, references: list<array{0: string, 1: string, 2: list<mixed>, 3: mixed}>}
     */
    private static function withDependents(DumpReader $reader, string $table, array $main): array
    {
        $rows = [[$table, self::known($table, $main)]];
        $references = [];
        $level = [$table => [(int) $main['id']]];
        $keys = UndoDelete::foreignKeys();

        for ($depth = 0; $level !== [] && $depth < 5; $depth++) {
            $wanted = ['external_links' => []];

            foreach (array_keys($level) as $parent) {
                foreach ($keys[$parent] ?? [] as [$child, $column, $action]) {
                    if (! in_array($child, Trash::LEFT_OUT, true) && in_array($action, ['cascade', 'set null'], true)) {
                        $wanted[$child][] = [$column, $parent, $action];
                    }
                }
            }

            $next = [];

            foreach ($reader->rows(array_keys($wanted)) as [$child, $row]) {
                $kind = $child === 'external_links' ? Str::plural((string) ($row['linkable_type'] ?? '')) : null;

                if ($kind !== null && in_array((int) ($row['linkable_id'] ?? 0), $level[$kind] ?? [], true)) {
                    $rows[] = [$child, self::known($child, $row)];

                    continue;
                }

                foreach ($wanted[$child] as [$column, $parent, $action]) {
                    if (! isset($row[$column]) || ! in_array((int) $row[$column], $level[$parent], true)) {
                        continue;
                    }

                    if ($action === 'set null') {
                        $references[] = [$child, $column, [$row['id'] ?? null], $row[$column]];
                    } else {
                        $rows[] = [$child, self::known($child, $row)];
                        isset($row['id']) && $next[$child][] = (int) $row['id'];
                    }

                    break;
                }
            }

            $level = $next;
        }

        return ['rows' => $rows, 'references' => $references];
    }

    /**
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rows
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function unpack(string $source, array $rows, string $folder): array
    {
        $files = [];
        $zip = new ZipArchive;
        $path = self::sources()[$source]['path'];

        if (! str_ends_with($path, '.zip') || $zip->open($path) !== true) {
            return [];
        }

        foreach (Trash::pathsIn($rows) as $name) {
            $in = $zip->getStream('files/private/'.$name);
            $aside = 'trash/'.$folder.'/'.count($files);

            if ($in !== false) {
                // As it lies in the backup, encrypted files stay encrypted.
                $target = Storage::disk('local')->path($aside);
                File::ensureDirectoryExists(dirname($target));
                file_put_contents($target, $in);
                fclose($in);
                $files[] = ['local', $name, $aside];
            }
        }

        $zip->close();

        return $files;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function maySee(User $user, array $row): bool
    {
        if (isset($row['user_id'])) {
            return (int) $row['user_id'] === $user->id;
        }

        return isset($row['household_id']) && (int) $row['household_id'] === $user->currentHousehold()?->id
            && (! array_key_exists('visibility', $row) || $row['visibility'] === Item::VISIBILITY_SHARED || (int) ($row['created_by'] ?? 0) === $user->id);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $row
     */
    private static function model(string $class, array $row): Model
    {
        return (new $class)->newFromBuilder(self::known((new $class)->getTable(), $row));
    }

    /**
     * Without columns that do not exist any more.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function known(string $table, array $row): array
    {
        return array_intersect_key($row, array_flip(self::columns($table)));
    }

    /**
     * @return list<string>
     */
    private static function columns(string $table): array
    {
        static $columns = [];

        return $columns[DB::connection()->getDatabaseName()][$table] ??= array_values(Schema::getColumnListing($table));
    }

    /**
     * @return class-string<Model>
     */
    private static function classOf(string $kind): string
    {
        abort_unless(array_key_exists($kind, self::kinds()), 404);

        return collect(Trash::kinds())->firstOrFail(fn (string $class): bool => class_basename($class) === $kind);
    }

    private static function reader(string $source): DumpReader
    {
        return new DumpReader(self::sources()[$source]['path'] ?? abort(404));
    }
}
