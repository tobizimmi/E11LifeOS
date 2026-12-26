<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstatePart;

/**
 * When the expensive parts of a building are due and what to put aside for them every month.
 */
class BuildingParts
{
    /**
     * Within so many years a part counts as due soon.
     */
    public const SOON = 2;

    /**
     * Common parts with the years they last on average.
     *
     * @return array<string, array{name: string, lifetime: int}>
     */
    public static function common(): array
    {
        $part = fn (string $name, int $lifetime): array => ['name' => $name, 'lifetime' => $lifetime];

        return [
            'roof' => $part(__('Roof'), 50), 'heating' => $part(__('Heating'), 20), 'windows' => $part(__('Windows'), 30), 'facade' => $part(__('Facade'), 40), 'bathroom' => $part(__('Bathroom'), 30),
            'pipes' => $part(__('Water pipes'), 40), 'electrics' => $part(__('Electrics'), 40), 'floors' => $part(__('Floors'), 20), 'elevator' => $part(__('Elevator'), 25),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'max:100'],
            $prefix.'built_year' => ['required', 'integer', 'min:1800', 'max:'.((int) now()->year + 1)],
            $prefix.'lifetime' => ['required', 'integer', 'min:1', 'max:200'],
            $prefix.'cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Sorted by what is due first. The money for a part is spread over the months it still lasts, at least twelve.
     *
     * @return array{parts: list<array{id: int, name: string, built_year: int, lifetime: int, cost: ?float, notes: ?string, due_year: int, used: int, left: int, due: bool, monthly: ?float}>, monthly: float, cost: float, reserve: float, missing: float}
     */
    public static function overview(RealEstate $realEstate): array
    {
        $year = (int) now()->year;
        $parts = array_values($realEstate->parts()->get()->sortBy(fn (RealEstatePart $part): int => $part->dueYear())->map(function (RealEstatePart $part) use ($year): array {
            $left = $part->dueYear() - $year;

            return [
                'id' => $part->id, 'name' => $part->name, 'built_year' => $part->built_year, 'lifetime' => $part->lifetime, 'cost' => $part->cost, 'notes' => $part->notes,
                'due_year' => $part->dueYear(), 'used' => max(0, min(100, (int) round(($year - $part->built_year) / $part->lifetime * 100))), 'left' => $left, 'due' => $left <= self::SOON,
                'monthly' => $part->cost ? round($part->cost / (max(1, $left) * 12), 2) : null,
            ];
        })->all());
        $monthly = round((float) array_sum(array_column($parts, 'monthly')), 2);
        // What is already put aside as a running cost.
        $reserve = round((float) $realEstate->costs()->where('type', 'reserve')->get()->filter->isActiveOn(today())->sum(fn ($cost): float => $cost->monthly()), 2);

        return ['parts' => $parts, 'monthly' => $monthly, 'cost' => round((float) array_sum(array_column($parts, 'cost')), 2), 'reserve' => $reserve, 'missing' => round(max(0, $monthly - $reserve), 2)];
    }
}
