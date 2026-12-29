<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Closing an account or a household removes most rows by foreign key, without any model noticing. The
 * files those rows name are noted before and removed afterwards, unless a row still uses them.
 */
class OwnedFiles
{
    private const DISKS = ['secure', 'local'];

    private const SOME = 500;

    /** @var array<string, array{files: list<array{0: string, 1: string, 2: string}>, links: list<int>}> */
    private static array $noted = [];

    /**
     * @param  class-string<Model>  $class
     */
    public static function watch(string $class): void
    {
        Event::listen('eloquent.deleting: '.$class, function (Model $record): void {
            self::$noted[self::key($record)] = self::below($record->getTable(), [(int) $record->getKey()]);
        });
        Event::listen('eloquent.deleted: '.$class, function (Model $record): void {
            $noted = self::$noted[self::key($record)] ?? ['files' => [], 'links' => []];
            unset(self::$noted[self::key($record)]);

            foreach (array_chunk($noted['links'], self::SOME) as $ids) {
                DB::table('external_links')->whereIn('id', $ids)->delete();
            }

            foreach ($noted['files'] as [$table, $column, $path]) {
                // The names are random, so a row that contains one uses this very file.
                if (! DB::table($table)->where($column, 'like', '%'.basename($path).'%')->exists()) {
                    foreach (self::DISKS as $disk) {
                        Storage::disk($disk)->delete($path);
                    }
                }
            }
        });
    }

    private static function key(Model $record): string
    {
        return $record->getTable().':'.$record->getKey();
    }

    /**
     * The files of everything that goes along: table, column and path; and the documents linked to it.
     *
     * @param  list<int>  $ids
     * @return array{files: list<array{0: string, 1: string, 2: string}>, links: list<int>}
     */
    private static function below(string $table, array $ids): array
    {
        $children = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $child) {
            foreach (Schema::getForeignKeys($child) as $key) {
                if (strtolower((string) $key['on_delete']) === 'cascade' && count($key['columns']) === 1) {
                    $children[$key['foreign_table']][] = [$child, $key['columns'][0]];
                }
            }
        }

        $seen = [$table => array_fill_keys($ids, true)];
        $waiting = [[$table, $ids]];
        [$files, $links] = [[], []];

        while (($next = array_shift($waiting)) !== null) {
            [$parent, $parentIds] = $next;

            foreach (array_chunk($parentIds, self::SOME) as $some) {
                foreach (DB::table('external_links')->where('linkable_type', Str::singular($parent))->whereIn('linkable_id', $some)->get(['id', 'path']) as $link) {
                    $links[] = (int) $link->id;
                    $files = [...$files, ...self::filesOf('external_links', (array) $link)];
                }

                foreach ($children[$parent] ?? [] as [$child, $column]) {
                    // Only what is needed: mails and the like are far too much to load.
                    $columns = array_values(array_filter(Schema::getColumnListing($child), fn (string $name): bool => $name === 'id' || Trash::namesFiles($child, $name)));

                    if (! in_array('id', $columns, true)) {
                        continue;
                    }

                    $new = [];

                    foreach (DB::table($child)->whereIn($column, $some)->get($columns) as $row) {
                        if (! isset($seen[$child][$row->id])) {
                            $seen[$child][$row->id] = true;
                            $new[] = (int) $row->id;
                            $files = [...$files, ...self::filesOf($child, (array) $row)];
                        }
                    }

                    if ($new !== []) {
                        $waiting[] = [$child, $new];
                    }
                }
            }
        }

        return ['files' => $files, 'links' => $links];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function filesOf(string $table, array $row): array
    {
        $files = [];

        foreach (array_keys($row) as $column) {
            foreach (Trash::pathsIn([[$table, [$column => $row[$column]]]]) as $path) {
                $files[] = [$table, $column, $path];
            }
        }

        return $files;
    }
}
