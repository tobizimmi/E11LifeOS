<?php

namespace App\Support;

use App\Models;
use App\Models\Item;
use App\Models\RecordVersion;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Whatever a member overwrites or empties can be brought back for 30 days: the record itself notes
 * the old values of the changed fields, wherever it is changed (browser, app). Pages and recipes keep
 * whole versions of their own ({@see PageRevisions}, {@see RecipeHistory}).
 */
class RecordHistory
{
    public const DAYS = 30;

    public const KEEP = 20;

    public const QUIET_MINUTES = 10;

    /** These have a history of their own, or are recalculated along with others. */
    private const WITHOUT = [
        Models\Recipe::class, Models\RecipeDraft::class, Models\HealthDocumentFile::class, Models\Collection::class, Models\Attachment::class, Models\ExternalLink::class, Models\MealPlan::class, Models\Dashboard::class,
        Models\FinanceDashboard::class, Models\SmartHomeDashboard::class, Models\PortfolioPosition::class, Models\ShoppingList::class, Models\ShoppingStore::class, Models\Cookbook::class,
    ];

    /** Not what somebody wrote: counters, order, marks, files (they are gone) and what a job looks up. */
    private const TECHNICAL = '/^(id|position|household_id|user_id|created_by|household_|legacy_id|status_|public_.*|.*_token|.*_path|photos|additional_images|original_images|thumb.*|created_at|updated_at|.*_checked_at|.*_count|tracked_.*|lowest_price|last_.*|next_date|archived_at|read_at|is_read|visited|trigger_state|active|starred|is_cover|map_area|visited_places|places_loaded_at|packed|packed_count|done|done_at|starts_scaled|folder_options|phone_copy)$/';

    /** While values are brought back: what stands there now is always noted. */
    private static bool $restoring = false;

    public static function watch(): void
    {
        foreach (Trash::kinds() as $class) {
            if (! in_array($class, self::WITHOUT, true)) {
                Event::listen('eloquent.updated: '.$class, function (Model $record): void {
                    self::note($record);
                });
            }
        }
    }

    private static function note(Model $record): void
    {
        $user = Auth::user();
        $before = $user !== null ? self::overwritten($record) : [];

        if ($user === null || $before === []) {
            return;
        }

        $kind = class_basename($record);
        $own = RecordVersion::where('kind', $kind)->where('record_id', $record->getKey());
        $last = (clone $own)->latest('id')->first();

        // Someone who goes on editing: what stood there before they began counts, not every step.
        if (! self::$restoring && $last !== null && $last->user_id === $user->id && $last->created_at?->gt(now()->subMinutes(self::QUIET_MINUTES)) && ! self::empties($record, array_intersect_key($before, $last->fields))) {
            $last->update(['fields' => $last->fields + $before]);

            return;
        }

        RecordVersion::create(['user_id' => $user->id, 'kind' => $kind, 'record_id' => $record->getKey(), 'area' => Trash::areaOf($record), 'title' => Trash::titleOf($record), 'fields' => $before] + Trash::audience($record));
        (clone $own)->whereNotIn('id', (clone $own)->latest('id')->limit(self::KEEP)->pluck('id'))->delete();
    }

    /**
     * The old values of the fields where something stood before.
     *
     * @return array<string, mixed>
     */
    private static function overwritten(Model $record): array
    {
        $old = (clone $record)->setRawAttributes($record->getPrevious() + $record->getAttributes());

        // Pages keep whole versions; ticking off is no change of what is written.
        if ($record instanceof Item && $old instanceof Item) {
            return $record->type === Item::TYPE_NOTE || $record->wasChanged('done') || $record->rescheduledTo !== null ? [] : self::differencesInEntry($old, $record);
        }

        return self::differences($old, $record, array_keys($record->getChanges()));
    }

    /**
     * Notes the values a record had in a backup, as if somebody had changed them since. Null when nothing differs.
     */
    public static function noteFromBackup(User $user, Model $old, Model $record): ?RecordVersion
    {
        $fields = $record instanceof Item && $old instanceof Item ? self::differencesInEntry($old, $record) : self::differences($old, $record, array_keys($record->getAttributes()));

        return $fields === [] ? null : RecordVersion::create(['user_id' => $user->id, 'kind' => class_basename($record), 'record_id' => $record->getKey(), 'area' => Trash::areaOf($record), 'title' => Trash::titleOf($record), 'fields' => $fields] + Trash::audience($record));
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private static function differences(Model $old, Model $record, array $names): array
    {
        $fields = [];

        foreach ($names as $name) {
            if (preg_match(self::TECHNICAL, $name) === 1 || ! array_key_exists($name, $old->getAttributes()) || is_bool($old->getAttribute($name)) || blank($old->getAttribute($name)) || self::plain($old->getAttribute($name)) === self::plain($record->getAttribute($name))) {
                continue;
            }

            $fields[$name] = $old->getAttributes()[$name];
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private static function differencesInEntry(Item $old, Item $entry): array
    {
        $fields = $old->title !== $entry->title && filled($old->title) ? ['title' => $old->title] : [];

        if ($old->body() !== $entry->body() && filled($old->body())) {
            $fields['body'] = $old->body();
        }

        $now = (array) $entry->properties;
        $changed = array_filter((array) $old->properties, fn (mixed $value, int|string $key): bool => filled($value) && self::plain($value) !== self::plain($now[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        // A date belongs together with its time and its end.
        foreach (array_unique(array_map(fn (int|string $key): int => (int) $key, array_keys($changed))) as $id) {
            foreach (['', ':time', ':end'] as $part) {
                $fields['properties:'.$id.$part] = $old->properties[$id.$part] ?? null;
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private static function empties(Model $record, array $before): bool
    {
        foreach (array_keys($before) as $name) {
            $now = $record instanceof Item ? match (true) {
                $name === 'body' => $record->body(),
                str_starts_with($name, 'properties:') => ((array) $record->properties)[substr($name, 11)] ?? null,
                default => $record->getAttribute($name),
            } : $record->getAttribute($name);

            if (blank($now) && ! str_contains($name, ':time') && ! str_contains($name, ':end')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Builder<RecordVersion>
     */
    public static function of(User $user): Builder
    {
        return RecordVersion::query()->visibleTo($user, $user->currentHousehold()?->id)->tap(fn (Builder $query) => Trash::openAreas($query, $user));
    }

    /**
     * Writes the old values back; what stands there now is noted by the same change. False when the record is gone.
     */
    public static function restore(RecordVersion $version): bool
    {
        $record = self::record($version);

        if ($record === null) {
            return false;
        }

        self::$restoring = true;

        try {
            DB::transaction(function () use ($record, $version): void {
                if ($record instanceof Item) {
                    self::restoreEntry($record, $version->fields);
                } else {
                    $record->setRawAttributes([...$record->getAttributes(), ...array_intersect_key($version->fields, $record->getAttributes())])->save();
                }

                $version->delete();
            });
        } finally {
            self::$restoring = false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function restoreEntry(Item $entry, array $fields): void
    {
        if (isset($fields['title'])) {
            $entry->title = (string) $fields['title'];
        }

        if (isset($fields['body'])) {
            $entry->content = ['body' => $fields['body']] + ($entry->content ?? []);
        }

        $properties = (array) $entry->properties;

        foreach ($fields as $name => $value) {
            if (! str_starts_with($name, 'properties:')) {
                continue;
            }

            $key = substr($name, 11);

            if ($value === null) {
                unset($properties[$key]);
            } else {
                $properties[$key] = $value;
            }
        }

        $entry->properties = $properties;
        $entry->save();
    }

    public static function record(RecordVersion $version): ?Model
    {
        $class = 'App\\Models\\'.$version->kind;

        return Trash::covers($class) && is_subclass_of($class, Model::class) ? $class::query()->find($version->record_id) : null;
    }

    /**
     * What stood in the fields and what stands there now, to read.
     *
     * @return list<array{label: string, before: string, now: string}>
     */
    public static function describe(RecordVersion $version): array
    {
        $record = self::record($version);

        if ($record === null) {
            return [];
        }

        if ($record instanceof Item) {
            return self::describeEntry($record, $version->fields);
        }

        $old = (clone $record)->setRawAttributes([...$record->getAttributes(), ...$version->fields]);

        return array_map(fn (string $name): array => ['label' => Trash::fieldLabel($name), 'before' => self::text($old->getAttribute($name)), 'now' => self::text($record->getAttribute($name))], array_keys($version->fields));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array{label: string, before: string, now: string}>
     */
    private static function describeEntry(Item $entry, array $fields): array
    {
        $rows = [];
        $columns = Models\CollectionProperty::where('collection_id', $entry->collection_id)->get()->keyBy('id');

        foreach ($fields as $name => $value) {
            if ($name === 'title' || $name === 'body') {
                $rows[] = ['label' => $name === 'title' ? __('Title') : __('Text'), 'before' => self::text($value), 'now' => self::text($name === 'title' ? $entry->title : $entry->body())];

                continue;
            }

            $key = substr($name, 11);
            $column = ctype_digit($key) ? $columns->get((int) $key) : null;

            if ($column !== null) {
                $shown = fn (callable $of): string => (string) ActivityLog::text($column, $of(''), ActivityLog::members($entry), $of(':time'), $of(':end'));
                $rows[] = ['label' => $column->name, 'before' => $shown(fn (string $part): mixed => $fields[$name.$part] ?? null), 'now' => $shown(fn (string $part): mixed => $entry->properties[$key.$part] ?? null)];
            }
        }

        return $rows;
    }

    private static function text(mixed $value): string
    {
        $value = match (true) {
            $value instanceof DateTimeInterface => $value->format($value->format('H:i') === '00:00' ? 'd.m.Y' : 'd.m.Y H:i'),
            $value instanceof BackedEnum => (string) $value->value,
            is_array($value) => implode(', ', array_filter(collect($value)->flatten()->map(fn (mixed $part): string => is_scalar($part) ? (string) $part : '')->all())),
            is_float($value) => rtrim(rtrim(number_format($value, 4, ',', '.'), '0'), ','),
            is_scalar($value) => (string) $value,
            default => '',
        };

        return Str::limit(trim($value), 600);
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_numeric($value) => (float) $value,
            is_string($value) => trim(str_replace("\r\n", "\n", $value)),
            is_array($value) => json_encode(self::sorted($value)),
            default => $value,
        };
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int|string, mixed>
     */
    private static function sorted(array $values): array
    {
        array_is_list($values) || ksort($values);

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $values);
    }

    public static function prune(): int
    {
        return RecordVersion::where('created_at', '<=', now()->subDays(self::DAYS))->delete();
    }
}
