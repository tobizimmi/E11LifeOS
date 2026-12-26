<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * Keeps the rent of a tenant and its changes together: changes that apply by now become the current
 * rent, and a rent corrected by hand corrects the change it comes from.
 */
class RentHistory
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function add(RealEstateTenant $tenant, array $attributes): RealEstateRentChange
    {
        $old = $tenant->rentOn(Carbon::parse($attributes['effective_on'])->subDay());
        $change = $tenant->rentChanges()->create($attributes + [
            'real_estate_id' => $tenant->real_estate_id,
            'old_cold_rent' => $old['cold'],
            'old_advance' => $old['advance'],
            'new_cold_rent' => $old['cold'],
            'new_advance' => $old['advance'],
        ]);
        self::apply($tenant);

        return $change;
    }

    /**
     * Writes the rent of today to the tenant.
     */
    public static function apply(RealEstateTenant $tenant): void
    {
        $tenant->unsetRelation('rentChanges');
        $rent = $tenant->rentOn(today());
        $last = $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)
            ->where('kind', '!=', RealEstateRentChange::ADVANCE)->last();
        $values = ['cold_rent' => $rent['cold'], 'utilities_advance' => $rent['advance']];

        if ($last) {
            $values['last_rent_change_on'] = $last->effective_on->toDateString();
        }

        $tenant->forceFill($values)->saveQuietly();
    }

    /**
     * Daily: rent changes that start today.
     */
    public static function applyDue(): int
    {
        $tenants = RealEstateTenant::whereHas('rentChanges', fn ($query) => $query->where('status', RealEstateRentChange::ACCEPTED)->whereDate('effective_on', '<=', today()))->with('rentChanges')->get()
            ->filter(function (RealEstateTenant $tenant): bool {
                $rent = $tenant->rentOn(today());

                return abs($rent['cold'] - $tenant->cold_rent) >= 0.01 || abs($rent['advance'] - $tenant->utilities_advance) >= 0.01;
            });
        $tenants->each(fn (RealEstateTenant $tenant) => self::apply($tenant));

        return $tenants->count();
    }

    /**
     * Takes a change back, together with the index values it had set.
     */
    public static function remove(RealEstateRentChange $change): void
    {
        $tenant = $change->tenant;
        $before = $tenant->rentOn($tenant->move_in_on->copy()->subDay());
        $details = $change->details ?? [];
        $change->delete();
        $tenant->unsetRelation('rentChanges');

        if (isset($details['old_index'])) {
            $tenant->forceFill(['index_base' => $details['old_index'], 'index_base_month' => $details['old_index_month'] ?? null]);
        }

        if ($change->status === RealEstateRentChange::ACCEPTED) {
            $tenant->forceFill(['last_rent_change_on' => $details['previous_change_on'] ?? null]);

            if ($tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)->isEmpty()) {
                $tenant->forceFill(['cold_rent' => $before['cold'], 'utilities_advance' => $before['advance']]);
            }
        }

        self::apply($tenant);
    }

    public static function corrected(RealEstateTenant $tenant): void
    {
        $tenant->unsetRelation('rentChanges');
        $changes = $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)->values();

        foreach (['cold_rent' => [$tenant->cold_rent, 'changesColdRent'], 'advance' => [$tenant->utilities_advance, 'changesAdvance']] as $field => [$value, $changed]) {
            // The last change that brought today's rent; everything after it starts from the corrected one.
            $source = $changes->filter(fn (RealEstateRentChange $change) => $change->effective_on->lte(today()) && $change->{$changed}())->last();
            $source?->forceFill(['new_'.$field => $value]);

            foreach ($changes as $change) {
                if ($source && ($change->effective_on->lt($source->effective_on) || $change->is($source) || ($change->effective_on->eq($source->effective_on) && $change->id < $source->id))) {
                    continue;
                }

                $ends = $change->{$changed}();
                $change->forceFill(['old_'.$field => $value] + ($ends ? [] : ['new_'.$field => $value]));

                if ($ends) {
                    break;
                }
            }
        }

        $changes->each->save();
        $tenant->unsetRelation('rentChanges');
    }
}
