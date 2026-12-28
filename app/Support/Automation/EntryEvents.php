<?php

namespace App\Support\Automation;

use App\Models\Automation;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\User;
use App\Support\Collections\EntryButton;
use App\Support\PropertyDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Entries of collections as triggers and actions of automations: "when an entry is added", "when a
 * field changes", "add an entry", "set a field". Entries an automation makes or changes start no
 * other automation, so two of them cannot call each other forever. Protected collections stay out:
 * a notification would say what is in them. So does what is private: the whole household reads the log.
 */
class EntryEvents
{
    /** So many runs a minute for each automation; an import is not to send hundreds of notifications. */
    private const MOST_PER_MINUTE = 20;

    private static bool $working = false;

    /**
     * Runs what waits for this entry, once the change is stored and the answer is on its way.
     */
    public static function noticed(Item $item, bool $created): void
    {
        if (self::$working || $item->collection_id === null || $item->type !== Item::TYPE_ENTRY) {
            return;
        }

        $changed = $created ? [] : self::changedColumns($item);

        if (! $created && $changed === [] && ! $item->wasChanged('title')) {
            return;
        }

        $waiting = Automation::where('household_id', $item->household_id)->where('active', true)->with('user')->get()
            ->filter(fn (Automation $automation): bool => self::waitsFor($automation, $item, $created, $changed));

        if ($waiting->isEmpty()) {
            return;
        }

        DB::afterCommit(fn () => defer(fn () => $waiting->each(fn (Automation $automation) => rescue(fn () => self::start($automation, $item->id, $created))))->always());
    }

    /**
     * @param  list<int>  $changed
     */
    private static function waitsFor(Automation $automation, Item $item, bool $created, array $changed): bool
    {
        $trigger = $automation->trigger;

        if ($created) {
            return $trigger['type'] === 'entry_created' && (int) ($trigger['collection'] ?? 0) === $item->collection_id;
        }

        [$collection, $property] = self::parse((string) ($trigger['field'] ?? ''));

        if ($trigger['type'] !== 'entry_changed' || $collection !== $item->collection_id || ($property !== null && ! in_array($property, $changed, true))) {
            return false;
        }

        $wanted = mb_strtolower(trim((string) ($trigger['value'] ?? '')));

        return $property === null || $wanted === '' || mb_strtolower(self::text($item, $property)) === $wanted;
    }

    private static function start(Automation $automation, int $itemId, bool $created): void
    {
        $entry = $automation->user ? self::find($automation, $itemId) : null;

        if ($entry === null || ! RateLimiter::attempt('automation-entry:'.$automation->id, self::MOST_PER_MINUTE, fn (): bool => true)) {
            return;
        }

        $collection = $entry->collection instanceof Collection ? $entry->collection->name : '';
        self::quietly(fn () => app(AutomationEngine::class)->run($automation, $created
            ? __('New in “:collection”: :title', ['collection' => $collection, 'title' => $entry->title])
            : __('Changed in “:collection”: :title', ['collection' => $collection, 'title' => $entry->title]), entry: $entry));
    }

    /**
     * An entry the whole household may see; none of a protected collection.
     */
    public static function find(Automation $automation, int $itemId): ?Item
    {
        $entry = $automation->user ? Item::query()->forHousehold($automation->household_id)->visibleTo($automation->user)->with('collection.properties')->find($itemId) : null;

        return $entry?->collection instanceof Collection && ! $entry->collection->protected && ! $entry->collection->isPrivate() && ! $entry->isPrivate() ? $entry : null;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function quietly(\Closure $work): mixed
    {
        $before = self::$working;
        self::$working = true;

        try {
            return $work();
        } finally {
            self::$working = $before;
        }
    }

    // ── Actions ──────────────────────────────────────────────────────────

    /**
     * Adds an entry to a collection the member of the automation can see.
     *
     * @param  array<string, mixed>  $action
     */
    public static function add(Automation $automation, array $action): string
    {
        $user = $automation->user ?? throw new \RuntimeException(__('Unknown action.'));
        $collection = self::collections($user, $automation->household_id)->firstWhere('id', (int) ($action['collection'] ?? 0)) ?? throw new \RuntimeException(__('This collection is no longer there.'));
        $title = mb_substr(trim((string) ($action['title'] ?? '')), 0, 255) ?: $automation->name;

        return self::quietly(function () use ($automation, $collection, $title, $user): string {
            $entry = new Item(['household_id' => $automation->household_id, 'collection_id' => $collection->id, 'type' => Item::TYPE_ENTRY, 'visibility' => $collection->entryVisibility(), 'title' => $title, 'created_by' => $user->id, 'position' => (int) Item::where('collection_id', $collection->id)->max('position') + 1]);

            foreach (CollectionProperty::where('collection_id', $collection->id)->get() as $property) {
                $value = $property->normalizeValue($property->resolvedDefault($user->id), self::members($automation->household_id));
                $value !== null && $entry->setPropertyValue($property, $value);
            }

            $entry->save();

            return '„'.$entry->title.'“';
        });
    }

    /**
     * Sets a field of the entry the automation was started by.
     *
     * @param  array<string, mixed>  $action
     */
    public static function set(Automation $automation, array $action): string
    {
        [$collection, $property] = self::parse((string) ($action['field'] ?? ''));
        $entry = self::find($automation, (int) ($action['entry_id'] ?? 0));
        $column = $property === null ? null : CollectionProperty::where('collection_id', $collection)->find($property);

        if ($entry === null || $column === null || $entry->collection_id !== $collection || ! EntryButton::canSet($column) || $automation->user === null) {
            throw new \RuntimeException(__('This only works for the entry that started the automation.'));
        }

        return self::quietly(function () use ($automation, $entry, $column, $action): string {
            $value = self::stored($column, trim((string) ($action['value'] ?? '')));

            if (! EntryButton::setOne($column, $value, $entry, $automation->user, self::members($automation->household_id))) {
                throw new \RuntimeException(__('This value does not fit “:name”.', ['name' => $column->name]));
            }

            return '„'.$entry->title.'“';
        });
    }

    /**
     * People write the name of an option or "heute", stored is its id.
     */
    private static function stored(CollectionProperty $column, string $value): string
    {
        $plain = mb_strtolower($value);

        if ($column->hasOptions()) {
            foreach ($column->selectOptions() as $option) {
                if (mb_strtolower($option['name']) === $plain) {
                    return $option['id'];
                }
            }
        }

        return match (true) {
            $column->type === CollectionProperty::TYPE_DATE && in_array($plain, [mb_strtolower(__('Today')), 'today'], true) => 'today',
            $column->type === CollectionProperty::TYPE_CHECKBOX && in_array($plain, [mb_strtolower(__('Yes')), 'ja', 'yes'], true) => '1',
            $column->type === CollectionProperty::TYPE_CHECKBOX && in_array($plain, [mb_strtolower(__('No')), 'nein', 'no'], true) => '',
            default => $value,
        };
    }

    // ── Choices for the editors ──────────────────────────────────────────

    /**
     * @return \Illuminate\Support\Collection<int, Collection>
     */
    private static function collections(User $user, int $householdId): \Illuminate\Support\Collection
    {
        return Collection::query()->visibleTo($user, $householdId)->whereNull('system_key')->where('protected', false)->with('properties')->orderBy('name')->get()->toBase()->reject(fn (Collection $collection): bool => $collection->isPrivate())->values();
    }

    /**
     * @return array<int|string, string>
     */
    public static function collectionChoices(User $user, int $householdId): array
    {
        return ['' => __('Please choose')] + self::collections($user, $householdId)->mapWithKeys(fn (Collection $collection): array => [$collection->id => $collection->name])->all();
    }

    /**
     * "5" = any change in a collection, "5:12" = one of its fields.
     *
     * @return array<int|string, string>
     */
    public static function fieldChoices(User $user, int $householdId, bool $toSet = false): array
    {
        $choices = ['' => __('Please choose')];

        foreach (self::collections($user, $householdId) as $collection) {
            if (! $toSet) {
                $choices[(string) $collection->id] = $collection->name.': '.__('anything');
            }

            foreach ($collection->properties as $property) {
                if ($property instanceof CollectionProperty && ($toSet ? EntryButton::canSet($property) : ! $property->isComputed() && ! $property->isFiles())) {
                    $choices[$collection->id.':'.$property->id] = $collection->name.': '.$property->name;
                }
            }
        }

        return $choices;
    }

    /**
     * What a stored choice is called, for descriptions.
     */
    public static function nameOf(string $field): string
    {
        [$collection, $property] = self::parse($field);
        $name = $collection > 0 ? (string) Collection::whereKey($collection)->value('name') : '';

        return $property === null ? $name : $name.': '.CollectionProperty::whereKey($property)->value('name');
    }

    /**
     * @return array{int, ?int}
     */
    private static function parse(string $field): array
    {
        [$collection, $property] = array_pad(explode(':', $field, 2), 2, '');

        return [(int) $collection, ctype_digit($property) ? (int) $property : null];
    }

    /**
     * @return list<int>
     */
    private static function changedColumns(Item $item): array
    {
        if (! $item->wasChanged('properties')) {
            return [];
        }

        $previous = $item->getPrevious()['properties'] ?? null;
        $before = is_string($previous) ? (array) json_decode($previous, true) : (array) $previous;
        $after = $item->properties ?? [];
        $changed = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            // The time and the end of a date have keys of their own ("12:time").
            if (($before[$key] ?? null) != ($after[$key] ?? null)) {
                $changed[] = (int) explode(':', (string) $key)[0];
            }
        }

        return array_values(array_unique($changed));
    }

    private static function text(Item $item, int $propertyId): string
    {
        $property = CollectionProperty::find($propertyId);

        if ($property === null) {
            return '';
        }

        if ($property->type === CollectionProperty::TYPE_CHECKBOX) {
            return $item->propertyValue($property) ? __('Yes') : __('No');
        }

        $display = PropertyDisplay::format($property, $item, $property->type === CollectionProperty::TYPE_PERSON ? User::whereIn('id', self::members($item->household_id))->pluck('name', 'id')->all() : []);

        return $display === null ? '' : (trim($display['text']) ?: implode(', ', array_column($display['options'], 'name')));
    }

    /**
     * @return list<int>
     */
    private static function members(int $householdId): array
    {
        return HouseholdMember::where('household_id', $householdId)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }
}
