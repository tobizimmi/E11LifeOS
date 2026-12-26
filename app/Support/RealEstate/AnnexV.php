<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;

/**
 * The lines of Anlage V (form 2025) and their figures for a property – for the tax return, its PDF and
 * the list to type into WISO, ELSTER or another program.
 */
class AnnexV
{
    public const INCOME = ['rent', 'utilities', 'utilities_settled', 'back_rent', 'garages', 'grants'];

    /** Shown on the form but not added up: the whole spread amount and the cut in percent. */
    public const INFO = ['spread_total', 'cut'];

    /**
     * @return array<string, array{label: string, line: string, code: string, hint: string, type: string}>
     */
    public static function lines(int $year): array
    {
        $line = fn (string $label, string $line, string $code, string $hint = '', string $type = 'money'): array => ['label' => $label, 'line' => $line, 'code' => $code, 'hint' => $hint, 'type' => $type];

        return [
            'rent' => $line(__('Rent without utilities'), '15', '01'),
            'utilities' => $line(__('Utilities paid by tenants'), '20', '04'),
            'utilities_settled' => $line(__('Utility statements settled'), '21', '11', __('Back payments received; repaid credit with a minus sign')),
            'back_rent' => $line(__('Rent for earlier years, retained deposits'), '25', '06'),
            'garages' => $line(__('Garages, advertising space'), '26', '07'),
            'grants' => $line(__('Grants for maintenance, other income'), '31', '08'),
            'afa' => $line(__('Depreciation of the building'), '35', '30'),
            'afa_special' => $line(__('Special depreciation for new rental homes (§ 7b)'), '38', '70'),
            'afa_monument' => $line(__('Depreciation of listed buildings (§§ 7h, 7i)'), '41', '31'),
            'afa_items' => $line(__('Depreciation of kitchen, furniture and the like'), '45', '60'),
            'interest' => $line(__('Loan interest'), '48', '33'),
            'financing' => $line(__('Costs of getting the loan'), '51', '34'),
            'annuities' => $line(__('Annuities and lasting burdens'), '54', '35'),
            'maintenance' => $line(__('Maintenance deducted in full'), '55', '36'),
            'spread_total' => $line(__('Maintenance to be spread: total of the year'), '57', '57', __('Only for information, not added up')),
            'spread_0' => $line(__('Maintenance spread: part of this year'), '60', '38'),
            'spread_4' => $line(__('Maintenance spread, from :year', ['year' => $year - 4]), '63', '39'),
            'spread_3' => $line(__('Maintenance spread, from :year', ['year' => $year - 3]), '66', '40'),
            'spread_2' => $line(__('Maintenance spread, from :year', ['year' => $year - 2]), '69', '41'),
            'spread_1' => $line(__('Maintenance spread, from :year', ['year' => $year - 1]), '72', '42'),
            'shared' => $line(__('Running costs passed on to tenants'), '75', '52', __('Property tax, water, insurance, heating …')),
            'unshared' => $line(__('Costs not passed on'), '78', '48', __('Administration, bank fees')),
            'other' => $line(__('Other costs'), '82', '49', __('Trips to the property, adverts, tax advice for it')),
            'cut' => $line(__('Cut of the costs because of a low rent'), '87', '50', __('Below 50 % of the local rent'), 'percent'),
        ];
    }

    /**
     * @param  array<string, mixed>  $rental  the "rental" part of {@see RealEstateTax::forYear()}
     * @return array<string, float>
     */
    public static function values(RealEstate $realEstate, int $year, array $rental): array
    {
        $utilities = self::utilities($realEstate, $year);
        $garages = self::garages($realEstate, $year);
        $recoverable = $rental['costs_recoverable'];
        // Without single costs nobody knows what is passed on: all of it once the tenants pay in advance.
        $shared = $realEstate->costs->isNotEmpty() ? $recoverable : ($utilities > 0 ? $rental['costs'] : 0.0);

        return [
            'rent' => round($rental['rent'] - $utilities - $garages, 2),
            'utilities' => $utilities,
            ...array_map(fn (string $key): float => $rental['entries'][$key] ?? 0.0, array_combine(TaxEntries::INCOME, TaxEntries::INCOME)),
            'garages' => round(($rental['entries']['garages'] ?? 0.0) + $garages, 2),
            'afa' => $rental['depreciation'],
            'afa_special' => $rental['special'],
            'afa_monument' => $rental['monument'],
            'afa_items' => $rental['items'],
            'interest' => $rental['interest'],
            'financing' => $rental['entries']['financing'] ?? 0.0,
            'annuities' => $rental['entries']['annuities'] ?? 0.0,
            'maintenance' => $rental['maintenance'],
            'spread_total' => $rental['spread_total'],
            ...array_combine(array_map(fn (int $ago): string => 'spread_'.$ago, array_keys($rental['spread'])), $rental['spread']),
            'shared' => round($shared, 2),
            'unshared' => round($rental['costs'] - $shared, 2),
            'other' => $rental['other'],
            'cut' => $rental['cut'],
        ];
    }

    /**
     * The filled lines in the order of the form.
     *
     * @return list<array{key: string, label: string, line: string, code: string, hint: string, type: string, value: float}>
     */
    public static function filled(RealEstate $realEstate, int $year, array $rental): array
    {
        $values = self::values($realEstate, $year, $rental);
        $rows = [];

        foreach (self::lines($year) as $key => $line) {
            if (abs($values[$key]) >= 0.005) {
                $rows[] = ['key' => $key] + $line + ['value' => $values[$key]];
            }
        }

        return $rows;
    }

    /**
     * Income, costs and result from the lines.
     *
     * @param  callable(string): float  $value
     * @return array{income: float, costs: float, result: float}
     */
    public static function total(callable $value): array
    {
        $income = $costs = 0.0;

        foreach (array_diff(array_keys(self::lines(2025)), self::INFO) as $key) {
            in_array($key, self::INCOME, true) ? $income += $value($key) : $costs += $value($key);
        }

        // The form keeps the full costs; the tax office takes the cut off.
        return ['income' => round($income, 2), 'costs' => round($costs, 2), 'result' => round($income - $costs * (1 - $value('cut') / 100), 2)];
    }

    /**
     * The part of the received rent that is advance payment for utilities.
     */
    public static function utilities(RealEstate $realEstate, int $year): float
    {
        return self::partOfRent($realEstate, $year, fn (RealEstateTenant $tenant, array $rent): float => $rent['advance']);
    }

    /**
     * The part of the received rent for garages and parking spaces.
     */
    public static function garages(RealEstate $realEstate, int $year): float
    {
        return self::partOfRent($realEstate, $year, fn (RealEstateTenant $tenant, array $rent): float => min((float) $tenant->garage_rent, $rent['cold']));
    }

    /**
     * @param  callable(RealEstateTenant, array{cold: float, advance: float}): float  $part  of the monthly rent
     */
    private static function partOfRent(RealEstate $realEstate, int $year, callable $part): float
    {
        $sum = 0.0;

        foreach (RealEstateTenant::where('real_estate_id', $realEstate->id)->with('rentChanges')->get() as $tenant) {
            // The rent of the month a payment is for decides how much of it belongs to the part.
            foreach (RealEstateRentPayment::where('tenant_id', $tenant->id)->whereBetween('paid_on', [$year.'-01-01', $year.'-12-31'])->get() as $payment) {
                $rent = $tenant->rentOn($payment->month);
                $total = $rent['cold'] + $rent['advance'];
                $sum += $total > 0 ? $payment->amount * $part($tenant, $rent) / $total : 0;
            }
        }

        return round($sum, 2);
    }
}
