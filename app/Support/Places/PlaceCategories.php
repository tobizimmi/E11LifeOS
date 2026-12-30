<?php

namespace App\Support\Places;

use App\Models\Place;
use App\Models\PlaceCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;

/**
 * The categories of places: the fixed ones and those the household made itself.
 */
class PlaceCategories
{
    private const ICON = '📍';

    /**
     * To choose from: fixed ones first, then the own ones by name.
     *
     * @return array<string, array{label: string, icon: string, id: ?int}>
     */
    public static function of(int $householdId): array
    {
        $own = PlaceCategory::where('household_id', $householdId)->orderBy('name')->get();
        $fixed = array_map(fn (array $category): array => $category + ['id' => null], Place::categories());
        $other = array_splice($fixed, -1);

        return $fixed + $own->mapWithKeys(fn (PlaceCategory $category): array => [$category->key() => self::entry($category)])->all() + $other;
    }

    /**
     * The same, plus own ones of other households whose places the member sees through a group.
     *
     * @param  iterable<string>  $used  category keys of these places
     * @return array<string, array{label: string, icon: string, id: ?int}>
     */
    public static function shown(int $householdId, iterable $used): array
    {
        $categories = self::of($householdId);
        $foreign = collect($used)->unique()->reject(fn (string $key): bool => isset($categories[$key]))
            ->filter(fn (string $key): bool => (bool) preg_match('/^c\d+$/', $key))->map(fn (string $key): int => (int) substr($key, 1));

        return $foreign->isEmpty() ? $categories : $categories + PlaceCategory::whereIn('id', $foreign)->get()
            ->mapWithKeys(fn (PlaceCategory $category): array => [$category->key() => ['id' => null] + self::entry($category)])->all();
    }

    /**
     * Label and icon of the category of one place.
     *
     * @return array{label: string, icon: string, id: ?int}
     */
    public static function find(string $key): array
    {
        $own = preg_match('/^c(\d+)$/', $key, $match) ? PlaceCategory::find((int) $match[1]) : null;

        return $own ? self::entry($own) : (Place::categories()[$key] ?? Place::categories()['other']) + ['id' => null];
    }

    public static function save(int $householdId, ?int $id, string $name, ?string $icon): PlaceCategory
    {
        $name = mb_substr(trim($name), 0, 40);
        $query = PlaceCategory::where('household_id', $householdId);
        $isTaken = (clone $query)->when($id, fn ($query) => $query->whereKeyNot($id))->pluck('name')->merge(array_column(Place::categories(), 'label'))
            ->contains(fn (string $taken): bool => mb_strtolower($taken) === mb_strtolower($name));

        if ($name === '' || $isTaken || (! $id && $query->count() >= PlaceCategory::MAX)) {
            throw ValidationException::withMessages(['name' => $name === '' ? __('Please enter a name.') : ($isTaken ? __('This category already exists.') : __('There are already :count categories.', ['count' => PlaceCategory::MAX]))]);
        }

        $category = $id ? (PlaceCategory::where('household_id', $householdId)->find($id) ?? abort(404)) : new PlaceCategory(['household_id' => $householdId]);
        $category->fill(['name' => $name, 'icon' => mb_substr(trim((string) $icon), 0, 16) ?: null])->save();

        return $category;
    }

    /**
     * The places stay and move to "Other".
     */
    public static function delete(int $householdId, int $id): void
    {
        $category = PlaceCategory::where('household_id', $householdId)->find($id) ?? abort(404);

        DB::transaction(function () use ($category): void {
            Place::where('category', $category->key())->toBase()->update(['category' => 'other']);
            $category->delete();
        });
    }

    /**
     * What a place may be saved with; a shared one of another household keeps its own.
     */
    public static function rule(int $householdId, ?Place $place = null): In
    {
        return Rule::in([...array_keys(self::of($householdId)), ...($place ? [$place->category] : [])]);
    }

    /**
     * @return array{label: string, icon: string, id: ?int}
     */
    private static function entry(PlaceCategory $category): array
    {
        return ['label' => $category->name, 'icon' => $category->icon ?: self::ICON, 'id' => $category->id];
    }
}
