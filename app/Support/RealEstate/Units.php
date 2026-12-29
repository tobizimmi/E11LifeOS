<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateOwner;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use App\Support\Editing\OverwriteGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The flats of a property: who lives there, what is empty since when and what it brings in, and the
 * co-owners with their share of the rent.
 */
class Units
{
    /**
     * The unit with this name (upper and lower case do not matter), created if there is none.
     */
    public static function named(int $realEstateId, string $name, ?float $area = null): RealEstateUnit
    {
        $units = RealEstateUnit::where('real_estate_id', $realEstateId)->get();

        return $units->first(fn (RealEstateUnit $unit) => mb_strtolower($unit->name) === mb_strtolower($name))
            ?? RealEstateUnit::create(['real_estate_id' => $realEstateId, 'name' => $name, 'area' => $area, 'position' => (int) $units->max('position') + 1]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(int $realEstateId, ?int $unitId = null, string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'max:100', Rule::unique('real_estate_units', 'name')->where('real_estate_id', $realEstateId)->ignore($unitId)],
            $prefix.'kind' => ['required', Rule::in(RealEstateUnit::KINDS)],
            $prefix.'floor' => ['nullable', 'string', 'max:50'],
            $prefix.'area' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            $prefix.'rooms' => ['nullable', 'numeric', 'gt:0', 'max:99'],
            $prefix.'target_rent' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array{units: list<array{unit: RealEstateUnit, tenant: ?RealEstateTenant, next: ?RealEstateTenant, rent: float, per_area: ?float, vacant_since: ?Carbon, status: string}>, rent: float, target: float, vacant: int, lettable: int, area: float, without_unit: int}
     */
    public static function overview(RealEstate $realEstate): array
    {
        $today = today();
        $tenants = $realEstate->tenants()->with('rentChanges')->get();
        $rows = [];

        foreach ($realEstate->units()->get() as $unit) {
            $own = $tenants->where('unit_id', $unit->id);
            $tenant = $own->first(fn (RealEstateTenant $tenant) => $tenant->isActiveOn($today));
            $next = $own->filter(fn (RealEstateTenant $tenant) => $tenant->move_in_on->gt($today))->sortBy('move_in_on')->first();
            $last = $own->filter(fn (RealEstateTenant $tenant) => $tenant->move_out_on?->lt($today))->sortByDesc('move_out_on')->first();
            $rent = $tenant ? $tenant->rentOn($today)['cold'] : 0.0;
            $area = $unit->area ?: $tenant?->area;

            $rows[] = [
                'unit' => $unit,
                'tenant' => $tenant,
                'next' => $next,
                'rent' => $rent,
                'per_area' => $rent > 0 && $area ? round($rent / $area, 2) : null,
                'vacant_since' => $tenant ? null : $last?->move_out_on?->copy()->addDay(),
                'status' => match (true) {
                    $tenant?->move_out_on !== null => 'leaving',
                    $tenant !== null => 'let',
                    $unit->kind === RealEstateUnit::OWN => 'own',
                    default => 'vacant',
                },
            ];
        }

        $lettable = collect($rows)->where('status', '!=', 'own');

        return [
            'units' => $rows,
            'rent' => round((float) $lettable->sum('rent'), 2),
            'target' => round((float) $lettable->sum(fn (array $row) => $row['unit']->target_rent ?: $row['rent']), 2),
            'vacant' => $lettable->where('status', 'vacant')->count(),
            'lettable' => $lettable->count(),
            'area' => round((float) collect($rows)->sum(fn (array $row) => $row['unit']->kind === RealEstateUnit::PARKING ? 0 : (float) $row['unit']->area), 2),
            'without_unit' => $tenants->filter(fn (RealEstateTenant $tenant) => $tenant->unit_id === null && $tenant->isActiveOn($today))->count(),
        ];
    }

    /**
     * Replaces the co-owners. The shares have to add up to 100 % (rounded thirds are fine).
     *
     * @param  list<array{name: string, address?: ?string, share: float|int|string}>  $owners
     */
    public static function saveOwners(RealEstate $realEstate, array $owners): void
    {
        $rows = array_map(fn (array $owner): array => ['name' => trim($owner['name']), 'address' => trim((string) ($owner['address'] ?? '')) ?: null, 'share' => (float) $owner['share']], $owners);
        $rows = OverwriteGuard::rows($realEstate, 'owners', $rows, self::ownerRows($realEstate->owners()->get()));

        if ($rows !== null) {
            DB::transaction(function () use ($realEstate, $rows): void {
                $realEstate->owners()->delete();

                foreach ($rows as $position => $owner) {
                    RealEstateOwner::create(['real_estate_id' => $realEstate->id, 'position' => $position] + $owner);
                }
            });
        }

        $realEstate->unsetRelation('owners');
    }

    /**
     * @param  iterable<int, RealEstateOwner>  $owners
     * @return list<array{name: string, address: ?string, share: float}>
     */
    public static function ownerRows(iterable $owners): array
    {
        return array_values(collect($owners)->map(fn (RealEstateOwner $owner): array => ['name' => $owner->name, 'address' => $owner->address ?: null, 'share' => (float) $owner->share])->all());
    }

    /**
     * @param  list<array<string, mixed>>  $owners
     */
    public static function sharesAddUp(array $owners): bool
    {
        return $owners === [] || abs(array_sum(array_map(fn (array $owner) => (float) ($owner['share'] ?? 0), $owners)) - 100) < 0.05;
    }

    /**
     * The rent received in a year, split by the shares.
     *
     * @return list<array{owner: RealEstateOwner, received: float}>
     */
    public static function rentPerOwner(RealEstate $realEstate, int $year): array
    {
        $received = RentalAccounting::receivedIn($realEstate, $year);

        return array_values($realEstate->owners->map(fn (RealEstateOwner $owner) => ['owner' => $owner, 'received' => round($received * $owner->share / 100, 2)])->all());
    }
}
