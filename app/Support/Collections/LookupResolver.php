<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\Links;
use App\Support\LinkTargets;
use App\Support\PropertyDisplay;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Lookup columns show a value of what a relation column points to: the next date of a vehicle, the phone
 * number of a person, a field of another collection. Read when shown and never stored; changed is it
 * only where it belongs. Only what the member may see is read.
 */
class LookupResolver
{
    private const MAX_RELATED = 10;

    /** Prefix of fields of entries: "entry:Preis". */
    private const ENTRY = 'entry:';

    /**
     * @param  iterable<int, CollectionProperty>  $columns
     */
    public static function forItem(CollectionProperty $lookup, Item $item, iterable $columns): ?string
    {
        $viewer = Auth::user();
        $relation = self::relation($lookup, $columns);
        $field = (string) data_get($lookup->options, 'field', '');

        if (! $viewer instanceof User || $relation === null || $field === '') {
            return null;
        }

        $texts = [];

        foreach (array_slice((array) $item->propertyValue($relation), 0, self::MAX_RELATED) as $key) {
            $ref = Links::parseKey($key);
            $record = $ref === null ? null : self::record($ref[0], $ref[1], $viewer, (int) $item->household_id);
            $text = $record === null ? null : self::text($ref[0], $record, $field);
            $text !== null && $texts[] = $text;
        }

        return $texts === [] ? null : implode(', ', array_unique($texts));
    }

    /**
     * What a lookup over this relation can show, by the kind of its target.
     *
     * @return array<string, array<string, string>> heading => [field => name]
     */
    public static function choices(CollectionProperty $relation, User $viewer, int $householdId): array
    {
        $target = (string) data_get($relation->options, 'target', '');
        $choices = [];

        foreach ([...LinkTargets::ALL, 'task'] as $type) {
            if (($target !== '' && $target !== $type) || ($target === '' && in_array($type, LinkTargets::PROTECTED, true))) {
                continue;
            }

            $heading = $type === 'task' ? __('Task') : LinkTargets::kinds()[$type]['kind'];

            foreach (LinkTargets::facts($type) as $key => $name) {
                $choices[$heading][$type.'.'.$key] = $name;
            }
        }

        if ($target === '' || str_starts_with($target, 'collection:')) {
            $collections = Collection::query()->visibleTo($viewer, $householdId)->whereNull('system_key')
                ->when($target !== '', fn ($query) => $query->whereKey((int) substr($target, 11)))->with('properties')->orderBy('name')->get();

            foreach ($collections as $collection) {
                /** @var CollectionProperty $property */
                foreach ($collection->properties as $property) {
                    if ($property->type !== CollectionProperty::TYPE_RELATION && ! $property->isFiles() && ($property->isAutomatic() || ! $property->isComputed())) {
                        $choices[$collection->name][self::ENTRY.$property->name] = $property->name;
                    }
                }
            }
        }

        return $choices;
    }

    /**
     * The settings with one of them changed; null when it does not fit.
     *
     * @return array<string, mixed>|null
     */
    public static function change(CollectionProperty $lookup, string $key, string $value, User $viewer, int $householdId): ?array
    {
        $columns = CollectionProperty::where('collection_id', $lookup->collection_id)->get();

        if ($key === 'relation') {
            $relation = CollectionProperty::where('collection_id', $lookup->collection_id)->where('type', CollectionProperty::TYPE_RELATION)->find((int) $value);

            // Another relation leads to other values.
            return $value === '' ? [] : ($relation ? ['relation' => $relation->id] : null);
        }

        $relation = self::relation($lookup, $columns);

        if ($key !== 'field' || $relation === null || ($value !== '' && ! array_key_exists($value, array_merge(...array_values(self::choices($relation, $viewer, $householdId)) ?: [[]])))) {
            return null;
        }

        return ['relation' => $relation->id] + ($value === '' ? [] : ['field' => $value]);
    }

    /**
     * Reads everything the lookups of these entries need in one go.
     *
     * @param  iterable<int, CollectionProperty>  $columns
     * @param  iterable<int, Item>  $entries
     */
    public static function prepare(iterable $columns, iterable $entries): void
    {
        $viewer = Auth::user();
        $relations = collect($columns)->filter(fn (CollectionProperty $column): bool => $column->type === CollectionProperty::TYPE_LOOKUP)
            ->map(fn (CollectionProperty $lookup): ?CollectionProperty => self::relation($lookup, $columns))->filter()->unique('id');

        if (! $viewer instanceof User || $relations->isEmpty()) {
            return;
        }

        $ids = [];
        $householdId = 0;

        foreach ($entries as $entry) {
            $householdId = (int) $entry->household_id;

            foreach ($relations as $relation) {
                foreach ((array) $entry->propertyValue($relation) as $key) {
                    if ($ref = Links::parseKey($key)) {
                        $ids[$ref[0]][$ref[1]] = $ref[1];
                    }
                }
            }
        }

        foreach ($ids as $type => $wanted) {
            $found = $type === Links::ITEM
                ? Item::query()->forHousehold($householdId)->visibleTo($viewer)->whereIn('items.id', $wanted)->with('collection.properties')->get()->keyBy('id')
                : LinkTargets::query($type, $viewer, $householdId)?->whereIn('id', $wanted)->get()->keyBy('id');

            if ($found?->isNotEmpty() && in_array($type, LinkTargets::PROTECTED, true)) {
                LinkTargets::noteShown($viewer);
            }

            foreach ($wanted as $id) {
                self::remember($type, $id, $viewer, $found?->get($id));
            }
        }
    }

    /**
     * @param  iterable<int, CollectionProperty>  $columns
     */
    private static function relation(CollectionProperty $lookup, iterable $columns): ?CollectionProperty
    {
        $id = (int) data_get($lookup->options, 'relation', 0);

        foreach ($columns as $column) {
            if ($column->id === $id && $column->type === CollectionProperty::TYPE_RELATION) {
                return $column;
            }
        }

        return null;
    }

    private static function record(string $type, int $id, User $viewer, int $householdId): ?Model
    {
        $known = request()->attributes->get(self::key($type, $id, $viewer), false);

        if ($known !== false) {
            return $known;
        }

        $record = $type === Links::ITEM
            ? Item::query()->forHousehold($householdId)->visibleTo($viewer)->with('collection.properties')->find($id)
            : LinkTargets::query($type, $viewer, $householdId)?->find($id);
        self::remember($type, $id, $viewer, $record);

        return $record;
    }

    private static function remember(string $type, int $id, User $viewer, ?Model $record): void
    {
        request()->attributes->set(self::key($type, $id, $viewer), $record);
    }

    private static function key(string $type, int $id, User $viewer): string
    {
        return "lookup.{$viewer->id}.{$type}.{$id}";
    }

    private static function text(string $type, Model $record, string $field): ?string
    {
        if ($record instanceof Item) {
            if (str_starts_with($field, self::ENTRY)) {
                return self::entryText($record, substr($field, strlen(self::ENTRY)));
            }

            return $record->type === Item::TYPE_TODO && str_starts_with($field, 'task.') ? LinkTargets::fact('task', $record, substr($field, 5)) : null;
        }

        return str_starts_with($field, $type.'.') ? LinkTargets::fact($type, $record, substr($field, strlen($type) + 1)) : null;
    }

    private static function entryText(Item $entry, string $name): ?string
    {
        $collection = $entry->collection;
        $property = null;

        foreach ($collection instanceof Collection ? $collection->properties : [] as $column) {
            if ($column instanceof CollectionProperty && $column->type !== CollectionProperty::TYPE_LOOKUP && mb_strtolower($column->name) === mb_strtolower($name)) {
                $property = $column;
                break;
            }
        }

        if ($property === null) {
            return null;
        }

        $value = $property->type === CollectionProperty::TYPE_PERSON ? (int) $entry->propertyValue($property) : 0;
        $display = PropertyDisplay::format($property, $entry, $value > 0 ? User::whereKey($value)->pluck('name', 'id')->all() : []);

        return $display === null ? null : (trim($display['text']) ?: (implode(', ', array_column($display['options'], 'name')) ?: null));
    }
}
