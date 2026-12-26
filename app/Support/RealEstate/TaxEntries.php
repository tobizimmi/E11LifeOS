<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateTaxYear;
use App\Support\Finance\AmountInput;

/**
 * What the owner adds to the tax figures of a year, only for the let part of the property.
 */
class TaxEntries
{
    /** Per driven kilometre by car. */
    public const KM_RATE = 0.30;

    public const INCOME = ['utilities_settled', 'back_rent', 'garages', 'grants'];

    /**
     * @return array<string, array{label: string, hint: string, unit: string}>
     */
    public static function all(): array
    {
        return [
            'utilities_settled' => ['label' => __('Utility statements settled'), 'hint' => __('Back payments received; repaid credit with a minus sign'), 'unit' => '€'],
            'back_rent' => ['label' => __('Rent for earlier years, retained deposits'), 'hint' => '', 'unit' => '€'],
            'garages' => ['label' => __('Garages, advertising space'), 'hint' => __('If they are not part of the rent'), 'unit' => '€'],
            'grants' => ['label' => __('Grants for maintenance, other income'), 'hint' => '', 'unit' => '€'],
            'financing' => ['label' => __('Costs of getting the loan'), 'hint' => __('Valuation, notary and land register for the mortgage'), 'unit' => '€'],
            'annuities' => ['label' => __('Annuities and lasting burdens'), 'hint' => '', 'unit' => '€'],
            'trips_km' => ['label' => __('Kilometres driven for the property'), 'hint' => __('There and back, 0.30 € each'), 'unit' => 'km'],
            'other' => ['label' => __('Other costs'), 'hint' => __('Adverts, tax adviser, landlord association'), 'unit' => '€'],
            'let_days' => ['label' => __('Holiday flat: nights let'), 'hint' => __('Only when you also use it yourself'), 'unit' => __('days')],
            'own_days' => ['label' => __('Holiday flat: used by yourself'), 'hint' => __('Family for free counts as well'), 'unit' => __('days')],
            'rent_ratio' => ['label' => __('Rent in % of the local rent'), 'hint' => __('Only when you let below the local rent, e.g. to family'), 'unit' => '%'],
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function of(RealEstate $realEstate, int $year): array
    {
        $realEstate->loadMissing('taxYears');

        return array_map(floatval(...), $realEstate->taxYears->firstWhere('year', $year)->entries ?? []);
    }

    /**
     * Saves one figure; empty removes it. False: no usable number.
     */
    public static function set(RealEstate $realEstate, int $year, string $key, string $value): bool
    {
        abort_unless(array_key_exists($key, self::all()) && $year >= 2000 && $year <= 2100, 404);
        $value = trim(str_replace(['€', '%', 'km', ' '], '', $value));
        $entries = self::of($realEstate, $year);

        if ($value === '') {
            unset($entries[$key]);
        } else {
            $negative = str_starts_with($value, '-');
            $number = AmountInput::normalise(ltrim($value, '-'));

            if (! is_numeric($number) || (float) $number > match ($key) {
                'rent_ratio' => 100,
                'let_days', 'own_days' => 366,
                default => 100000000,
            } || ($negative && $key !== 'utilities_settled')) {
                return false;
            }

            $entries[$key] = round((float) $number * ($negative ? -1 : 1), 2);
        }

        RealEstateTaxYear::updateOrCreate(['real_estate_id' => $realEstate->id, 'year' => $year], ['entries' => $entries]);
        $realEstate->unsetRelation('taxYears');

        return true;
    }

    /**
     * The part of the costs that belongs to the letting when the owner also uses the flat: days let to days
     * used by anyone. Empty days are split the same way.
     *
     * @param  array<string, float>  $entries
     */
    public static function letShare(array $entries): float
    {
        $own = $entries['own_days'] ?? 0.0;
        $let = $entries['let_days'] ?? 0.0;

        return $own > 0 ? $let / ($let + $own) : 1.0;
    }

    /**
     * By how many percent the costs are cut because the rent is too low (§ 21 Abs. 2 EStG): below half
     * of the local rent only the paid part of the costs counts.
     *
     * @param  array<string, float>  $entries
     */
    public static function cut(array $entries): float
    {
        $ratio = $entries['rent_ratio'] ?? 0.0;

        return $ratio > 0 && $ratio < 50 ? round(100 - $ratio, 2) : 0.0;
    }
}
