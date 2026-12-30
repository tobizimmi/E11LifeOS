<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\Recipe;
use App\Models\User;
use App\Support\Concerns\AssignsNextPosition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * The household's pantry (the "Pantry" collection) together with recipes and the shopping list:
 * which ingredients are in stock, what cooking a recipe uses up, what runs out or expires soon.
 *
 * The crisis stock is the part put aside for emergencies. Recipes and meal suggestions leave it alone, and the
 * same thing with another use-by date is an entry of its own, so it stays visible what has to be used up when.
 */
class Pantry
{
    use AssignsNextPosition;

    public const SYSTEM_KEY = 'pantry';

    /** Names of the pantry fields in German and English (collections made from the template before). */
    private const FIELD_NAMES = [
        'quantity' => ['menge', 'quantity', 'bestand'],
        'unit' => ['einheit', 'unit'],
        'minimum' => ['mindestbestand', 'minimum stock', 'minimum'],
        'best_before' => ['mindestens haltbar bis', 'mhd', 'best before', 'haltbar bis', 'mindesthaltbarkeit'],
        'kind' => ['art', 'kind', 'typ', 'type'],
        'place' => ['ort', 'place', 'lagerort'],
        // Never guessed by name: a field of the member's own may mean something else.
        'reserve' => [],
    ];

    /** Option ids of the "Kind" field. */
    public const KIND_FOOD = 'food';

    public const KIND_SUPPLIES = 'supplies';

    /** Option ids of the "Stock type" field; an entry without a value is normal stock. */
    public const RESERVE_NORMAL = 'normal';

    public const RESERVE_CRISIS = 'crisis';

    /** From this many months before its use-by date the crisis stock is brought up once a month. */
    public const CRISIS_MONTHS = 6;

    /**
     * The pantry collection of the household (a collection made from the pantry template is adopted).
     */
    public static function collectionFor(int $householdId): ?Collection
    {
        $collection = Collection::where('household_id', $householdId)->where('system_key', self::SYSTEM_KEY)->with('properties')->first();

        if ($collection) {
            return $collection;
        }

        $candidate = Collection::where('household_id', $householdId)->whereNull('system_key')->with('properties')->get()
            ->first(fn (Collection $collection) => self::fieldFor($collection, 'quantity') && self::fieldFor($collection, 'best_before'));

        if ($candidate) {
            self::adopt($candidate);
        }

        return $candidate;
    }

    /**
     * Marks a collection as the pantry and its fields as quantity, unit, minimum and best-before date.
     */
    public static function adopt(Collection $collection): void
    {
        $collection->update(['system_key' => self::SYSTEM_KEY]);

        foreach (array_keys(self::FIELD_NAMES) as $key) {
            self::fieldFor($collection, $key)?->update(['system_key' => $key]);
        }

        $collection->load('properties');
    }

    private static function fieldFor(Collection $collection, string $key): ?CollectionProperty
    {
        $type = match ($key) {
            'quantity', 'minimum' => CollectionProperty::TYPE_NUMBER,
            'best_before' => CollectionProperty::TYPE_DATE,
            'kind', 'place', 'reserve' => CollectionProperty::TYPE_SELECT,
            default => CollectionProperty::TYPE_TEXT,
        };

        $properties = CollectionProperty::where('collection_id', $collection->id)->get();

        return $properties->firstWhere('system_key', $key)
            ?? $properties->first(fn (CollectionProperty $property) => $property->type === $type && $property->system_key === null
                && in_array(mb_strtolower(trim($property->name)), self::FIELD_NAMES[$key], true));
    }

    /**
     * Everything in the pantry the user sees; the crisis stock only when asked for.
     *
     * @return SupportCollection<int, array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: ?Carbon, crisis: bool}>
     */
    public static function stock(User $user, int $householdId, bool $withCrisis = false): SupportCollection
    {
        $collection = self::collectionFor($householdId);

        if (! $collection) {
            return collect();
        }

        $fields = collect(array_keys(self::FIELD_NAMES))->mapWithKeys(fn (string $key) => [$key => self::fieldFor($collection, $key)]);

        return Item::query()->where('collection_id', $collection->id)->visibleTo($user)->where('title', '!=', '')->orderBy('title')->get()
            ->map(function (Item $item) use ($fields) {
                $value = fn (string $key) => $fields[$key] ? $item->propertyValue($fields[$key]) : null;
                $date = $value('best_before');

                return [
                    'item' => $item,
                    'name' => (string) $item->title,
                    'key' => IngredientUnits::nameKey((string) $item->title),
                    'quantity' => is_numeric($value('quantity')) ? (float) $value('quantity') : null,
                    'unit' => IngredientUnits::normalize((string) $value('unit')),
                    'minimum' => is_numeric($value('minimum')) ? (float) $value('minimum') : null,
                    'best_before' => is_string($date) && $date !== '' ? Carbon::parse($date) : null,
                    'crisis' => $value('reserve') === self::RESERVE_CRISIS,
                ];
            })
            ->filter(fn (array $entry) => $withCrisis || ! $entry['crisis'])
            ->values();
    }

    /**
     * The pantry entry for an ingredient ("Weizenmehl Type 405" finds "Mehl"), or null.
     *
     * @param  SupportCollection<int, array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: ?Carbon, crisis: bool}>  $stock
     * @return ?array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: ?Carbon, crisis: bool}
     */
    public static function match(SupportCollection $stock, string $ingredient): ?array
    {
        $key = IngredientUnits::nameKey($ingredient);

        if ($key === '') {
            return null;
        }

        // Otherwise a word of the ingredient that is or ends with the pantry name (German compounds:
        // "Weizenmehl Type 405" → "Mehl"); names of several words have to appear as they are.
        $words = preg_split('/[\s\-\/]+/u', $key) ?: [];

        // The same thing twice (moved over from the crisis stock): first what is left and has to go first.
        return $stock->filter(fn (array $entry) => $entry['key'] === $key)
            ->sortBy(fn (array $entry) => [$entry['quantity'] === 0.0 ? 1 : 0, $entry['best_before'] === null ? PHP_INT_MAX : $entry['best_before']->timestamp])->first()
            ?? $stock->filter(fn (array $entry) => mb_strlen($entry['key']) >= 3 && (str_contains($entry['key'], ' ')
                ? str_contains($key, $entry['key'])
                : collect($words)->contains(fn (string $word) => $word === $entry['key'] || (mb_strlen($entry['key']) >= 4 && str_ends_with($word, $entry['key'])))))
                ->sortByDesc(fn (array $entry) => mb_strlen($entry['key']))->first();
    }

    /**
     * How much of an ingredient amount is in the unit of the pantry entry (null if not comparable).
     */
    private static function inPantryUnit(?string $amount, string $unit, array $entry): ?float
    {
        $value = IngredientAmount::parse((string) $amount);

        if ($value === null || IngredientUnits::family($unit) !== IngredientUnits::family($entry['unit'])) {
            return null;
        }

        return (float) IngredientUnits::toBase($value, $unit) / (float) IngredientUnits::toBase(1, $entry['unit']);
    }

    /**
     * What cooking the recipe (for these servings) takes from the pantry.
     *
     * @return list<array{item_id: int, name: string, ingredient: string, before: float, used: float, after: float, unit: string, low: bool}>
     */
    public static function usage(Recipe $recipe, int $servings, User $user, int $householdId): array
    {
        $stock = self::stock($user, $householdId);
        $usage = [];

        foreach ($recipe->scaledIngredients($servings) as $ingredient) {
            if ($ingredient['isSection'] || ! ($entry = self::match($stock, $ingredient['name'])) || $entry['quantity'] === null) {
                continue;
            }

            $used = self::inPantryUnit($ingredient['amount'], IngredientUnits::normalize($ingredient['unit']), $entry);

            if ($used === null || $used <= 0) {
                continue;
            }

            $id = $entry['item']->id;
            $before = isset($usage[$id]) ? $usage[$id]['after'] : $entry['quantity'];
            $after = max(0.0, round($before - $used, 3));
            $usage[$id] = [
                'item_id' => $id, 'name' => $entry['name'], 'ingredient' => $ingredient['name'],
                'before' => $usage[$id]['before'] ?? $entry['quantity'], 'used' => round(($usage[$id]['used'] ?? 0) + $used, 3), 'after' => $after,
                'unit' => $entry['unit'], 'low' => $entry['minimum'] !== null ? $after < $entry['minimum'] : $after <= 0,
            ];
        }

        return array_values($usage);
    }

    /**
     * Takes the used amounts out of the pantry; returns the entries that are now low on stock.
     *
     * @param  list<array{item_id: int, name: string, ingredient: string, before: float, used: float, after: float, unit: string, low: bool}>  $usage
     * @return list<string> names of entries below their minimum (or empty)
     */
    public static function take(array $usage, int $householdId): array
    {
        $collection = self::collectionFor($householdId);
        $field = $collection ? self::fieldFor($collection, 'quantity') : null;

        if (! $collection || ! $field) {
            return [];
        }

        $low = [];

        foreach ($usage as $use) {
            $item = Item::where('collection_id', $collection->id)->find($use['item_id']);

            if (! $item) {
                continue;
            }

            $item->setPropertyValue($field, $use['after'] + 0);
            $item->save();

            if ($use['low']) {
                $low[] = $use['name'];
            }
        }

        return $low;
    }

    /**
     * Ingredients of the recipe that the pantry covers completely (indexes of scaledIngredients()).
     *
     * @return list<int>
     */
    public static function covered(Recipe $recipe, int $servings, User $user, int $householdId): array
    {
        $stock = self::stock($user, $householdId);
        $covered = [];

        foreach ($recipe->scaledIngredients($servings) as $index => $ingredient) {
            $entry = $ingredient['isSection'] ? null : self::match($stock, $ingredient['name']);

            if (! $entry || $entry['quantity'] === null || $entry['quantity'] <= 0) {
                continue;
            }

            $needed = self::inPantryUnit($ingredient['amount'], IngredientUnits::normalize($ingredient['unit']), $entry);

            // Without a comparable amount (e.g. "etwas Salz") anything in stock is enough.
            if ($needed === null ? trim((string) $ingredient['amount']) === '' || IngredientAmount::parse((string) $ingredient['amount']) === null : $needed <= $entry['quantity']) {
                $covered[] = $index;
            }
        }

        return $covered;
    }

    /**
     * Pantry entries whose best-before date is within the next days (or has passed), crisis stock included.
     *
     * @return SupportCollection<int, array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: Carbon, crisis: bool}>
     */
    public static function expiring(User $user, int $householdId, int $days = 3): SupportCollection
    {
        return self::stock($user, $householdId, true)
            ->filter(fn (array $entry) => $entry['best_before'] && $entry['best_before']->lte(today()->addDays($days)) && ($entry['quantity'] === null || $entry['quantity'] > 0))
            ->sortBy(fn (array $entry) => $entry['best_before']->timestamp)
            ->values();
    }

    /**
     * The pantry collection, created from the template when the household has none yet; it always
     * gets the "Kind" field (groceries or household supplies like toilet paper and detergent).
     */
    public static function ensure(User $user, int $householdId): Collection
    {
        $collection = self::collectionFor($householdId);

        if (! $collection) {
            $collection = Collection::create([
                'household_id' => $householdId,
                'name' => __('Pantry'),
                'icon' => '🥫',
                'visibility' => Item::VISIBILITY_SHARED,
                'created_by' => $user->id,
            ]);
            CollectionTemplates::apply($collection, 'pantry');
            $collection = self::collectionFor($householdId) ?? $collection;
        }

        if (! self::fieldFor($collection, 'kind')) {
            DB::transaction(function () use ($collection) {
                $collection->properties()->create([
                    'name' => __('Kind'),
                    'type' => CollectionProperty::TYPE_SELECT,
                    'system_key' => 'kind',
                    'position' => self::nextPosition($collection->properties()),
                    'options' => self::kindOptions(),
                ]);
            });
        }

        if (! self::fieldFor($collection, 'reserve')) {
            DB::transaction(function () use ($collection) {
                $collection->properties()->create([
                    'name' => __('Stock type'),
                    'type' => CollectionProperty::TYPE_SELECT,
                    'system_key' => 'reserve',
                    'position' => self::nextPosition($collection->properties()),
                    'options' => [
                        ['id' => self::RESERVE_NORMAL, 'name' => __('Normal stock'), 'color' => 'gray'],
                        ['id' => self::RESERVE_CRISIS, 'name' => __('Crisis stock'), 'color' => 'orange'],
                    ],
                ]);
            });
        }

        return $collection->load('properties');
    }

    /**
     * Crisis stock to use up: everything whose use-by date is up to half a year after the end of this month (or
     * has passed), so the first of the monthly reminders never comes later than half a year before.
     *
     * @return SupportCollection<int, array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: Carbon, crisis: bool}>
     */
    public static function crisisDue(User $user, int $householdId): SupportCollection
    {
        $until = today()->endOfMonth()->addMonthsNoOverflow(self::CRISIS_MONTHS)->endOfMonth();

        return self::expiring($user, $householdId, (int) today()->diffInDays($until))->where('crisis', true)->values();
    }

    /**
     * @return list<array{id: string, name: string, color: string}>
     */
    public static function kindOptions(): array
    {
        return [
            ['id' => self::KIND_FOOD, 'name' => __('Groceries'), 'color' => 'green'],
            ['id' => self::KIND_SUPPLIES, 'name' => __('Household supplies'), 'color' => 'blue'],
        ];
    }

    /**
     * Everything in stock with kind and storage place, for the pantry page.
     *
     * @return SupportCollection<int, array{item: Item, name: string, key: string, quantity: ?float, unit: string, minimum: ?float, best_before: ?Carbon, crisis: bool, kind: string, place: string, place_id: string, low: bool, available: float}>
     */
    public static function inventory(User $user, int $householdId): SupportCollection
    {
        $collection = self::collectionFor($householdId);

        if (! $collection) {
            return collect();
        }

        $kind = self::fieldFor($collection, 'kind');
        $place = self::fieldFor($collection, 'place');

        $stock = self::stock($user, $householdId, true);
        $counted = [];

        return $stock->map(function (array $entry) use ($kind, $place, $stock, &$counted) {
            $kindOption = $kind?->option((string) $entry['item']->propertyValue($kind));
            $placeOption = $place?->option((string) $entry['item']->propertyValue($place));
            $isSupplies = $kindOption && ($kindOption['id'] === self::KIND_SUPPLIES || preg_match('/verbrauch|haushalt|supplies|drogerie/i', (string) $kindOption['name']));

            $available = (float) $entry['quantity'];
            $isLow = $entry['minimum'] !== null && $available <= $entry['minimum'];

            // The crisis stock has one entry per use-by date: together they make up the minimum, asked for once.
            if ($entry['crisis'] && $entry['minimum'] !== null) {
                $available = (float) $stock->filter(fn (array $other) => $other['crisis'] && $other['key'] === $entry['key'] && $other['unit'] === $entry['unit'])->sum('quantity');
                $group = $entry['key'].'|'.$entry['unit'];
                $isLow = $available <= $entry['minimum'] && ! isset($counted[$group]);
                $counted[$group] = true;
            }

            return [
                'item' => $entry['item'],
                'name' => $entry['name'],
                'key' => $entry['key'],
                'quantity' => $entry['quantity'],
                'unit' => $entry['unit'],
                'minimum' => $entry['minimum'],
                'best_before' => $entry['best_before'],
                'crisis' => $entry['crisis'],
                'kind' => $isSupplies ? self::KIND_SUPPLIES : self::KIND_FOOD,
                'place' => (string) ($placeOption['name'] ?? ''),
                'place_id' => (string) ($placeOption['id'] ?? ''),
                'low' => $isLow,
                'available' => $available,
            ];
        })->values();
    }

    /**
     * Adds an entry, or adds the quantity to an existing one with the same name (crisis stock: and the same date).
     *
     * @param  array{name: string, kind: string, quantity: ?float, unit: string, minimum: ?float, place: string, best_before: ?string, crisis?: bool}  $data
     */
    public static function add(User $user, int $householdId, array $data): Item
    {
        $collection = self::ensure($user, $householdId);

        // The position read (for a genuinely new entry) and the insert that makes it visible to
        // the next caller's own position read must commit together, or two concurrent adds of
        // different new ingredients can still both land on the same position.
        return DB::transaction(function () use ($user, $householdId, $data, $collection) {
            $key = IngredientUnits::nameKey($data['name']);
            $isCrisis = $data['crisis'] ?? false;
            $item = self::stock($user, $householdId, true)->first(fn (array $entry) => $entry['key'] === $key && $entry['crisis'] === $isCrisis
                && (! $isCrisis || $entry['best_before']?->toDateString() === ($data['best_before'] ?: null)))['item'] ?? null;
            $quantityField = self::fieldFor($collection, 'quantity');

            if ($item) {
                if ($quantityField && $data['quantity'] !== null) {
                    $item->setPropertyValue($quantityField, (float) $item->propertyValue($quantityField) + $data['quantity']);
                }
            } else {
                $item = new Item([
                    'household_id' => $householdId,
                    'collection_id' => $collection->id,
                    'type' => Item::TYPE_ENTRY,
                    'visibility' => $collection->entryVisibility(),
                    'title' => mb_substr(trim($data['name']), 0, 255),
                    'created_by' => $user->id,
                    'position' => self::nextPosition(Item::where('collection_id', $collection->id)),
                ]);

                if ($quantityField && $data['quantity'] !== null) {
                    $item->setPropertyValue($quantityField, $data['quantity']);
                }

                if (($field = self::fieldFor($collection, 'unit')) && $data['unit'] !== '') {
                    $item->setPropertyValue($field, $data['unit']);
                }

                if ($field = self::fieldFor($collection, 'kind')) {
                    $item->setPropertyValue($field, self::kindOptionId($field, $data['kind']));
                }

                if ($isCrisis && ($field = self::fieldFor($collection, 'reserve'))) {
                    $item->setPropertyValue($field, self::RESERVE_CRISIS);
                }
            }

            if (($field = self::fieldFor($collection, 'minimum')) && $data['minimum'] !== null) {
                $item->setPropertyValue($field, $data['minimum']);
            }

            if (($field = self::fieldFor($collection, 'best_before')) && $data['best_before']) {
                $item->setPropertyValue($field, $data['best_before']);
            }

            if (($field = self::fieldFor($collection, 'place')) && $data['place'] !== '' && $field->option($data['place'])) {
                $item->setPropertyValue($field, $data['place']);
            }

            $item->save();

            return $item;
        });
    }

    /**
     * Changes an entry to exactly what the form says; an empty field is cleared.
     *
     * @param  array{name: string, kind: string, quantity: ?float, unit: string, minimum: ?float, place: string, best_before: ?string, crisis: bool}  $data
     */
    public static function update(User $user, Item $item, array $data): Item
    {
        $collection = self::ensure($user, (int) $item->household_id);
        abort_unless($item->collection_id === $collection->id, 404);
        $values = ['quantity' => $data['quantity'], 'unit' => $data['unit'] !== '' ? $data['unit'] : null, 'minimum' => $data['minimum'], 'best_before' => $data['best_before'] ?: null];

        foreach ($values as $key => $value) {
            if ($field = self::fieldFor($collection, $key)) {
                $item->setPropertyValue($field, $value);
            }
        }

        if ($field = self::fieldFor($collection, 'kind')) {
            $item->setPropertyValue($field, self::kindOptionId($field, $data['kind']));
        }

        if (($field = self::fieldFor($collection, 'place')) && ($data['place'] === '' || $field->option($data['place']))) {
            $item->setPropertyValue($field, $data['place'] ?: null);
        }

        $item->title = mb_substr(trim($data['name']), 0, 255);
        self::setCrisis($item, $data['crisis'], $collection);

        return $item;
    }

    /**
     * Puts an entry aside for emergencies, or back to the normal stock to use it up.
     */
    public static function setCrisis(Item $item, bool $isCrisis, ?Collection $collection = null): void
    {
        $collection ??= self::collectionFor((int) $item->household_id);

        if ($collection && $item->collection_id === $collection->id && ($field = self::fieldFor($collection, 'reserve'))) {
            $item->setPropertyValue($field, $isCrisis ? self::RESERVE_CRISIS : null);
        }

        $item->save();
    }

    /**
     * How much to buy of an entry running low ("3 Rollen"), or null without a minimum.
     *
     * @param  array{minimum: ?float, available: float, unit: string, ...}  $row
     */
    public static function missing(array $row): ?string
    {
        return $row['minimum'] !== null ? trim((max(1, $row['minimum'] - $row['available'] + 1) + 0).' '.$row['unit']) : null;
    }

    /**
     * One more or one less of an entry (never below zero); returns the new quantity.
     */
    public static function adjust(Item $item, float $delta): float
    {
        $collection = self::collectionFor($item->household_id);
        $field = $collection && $item->collection_id === $collection->id ? self::fieldFor($collection, 'quantity') : null;

        if (! $field) {
            return 0;
        }

        $quantity = max(0, (float) $item->propertyValue($field) + $delta);
        $item->setPropertyValue($field, $quantity + 0);
        $item->save();

        return $quantity;
    }

    /**
     * The storage places of the pantry ("Fridge", "Cupboard", …) by option id.
     *
     * @return array<string, string>
     */
    public static function places(Collection $collection): array
    {
        return collect(self::fieldFor($collection, 'place')?->selectOptions() ?? [])->pluck('name', 'id')->all();
    }

    /**
     * The option of the "Kind" field for groceries or supplies (adopted fields have own ids).
     */
    private static function kindOptionId(CollectionProperty $field, string $kind): ?string
    {
        foreach ($field->selectOptions() as $option) {
            $isSupplies = $option['id'] === self::KIND_SUPPLIES || preg_match('/verbrauch|haushalt|supplies|drogerie/i', (string) $option['name']);

            if ($isSupplies === ($kind === self::KIND_SUPPLIES)) {
                return $option['id'];
            }
        }

        return null;
    }
}
