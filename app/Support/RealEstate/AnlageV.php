<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateTaxYear;
use Illuminate\Support\Carbon;

/**
 * Anlage V of a property line by line (lines and codes of the form for 2025), with an explanation where
 * each figure comes from, and what has changed since the year was handed in.
 */
class AnlageV
{
    /** Year of the form the line numbers are from. */
    public const FORM_YEAR = 2025;

    public const COSTS = 'costs';

    public const INCOME = 'income';

    /**
     * Line and code of each figure, in the order of the form.
     */
    public const LINES = [
        'rent' => ['15', '01'], 'rent_other' => ['18', '02'], 'rent_relatives' => ['19', '03'], 'utilities' => ['20', '04'], 'settlement' => ['21', '11'],
        'utilities_relatives' => ['22', '05'], 'earlier' => ['25', '06'], 'garage' => ['26', '07'], 'grants' => ['31', '08'],
        'afa' => ['35', '30'], 'special' => ['38', '70'], 'monument' => ['41', '31'], 'assets' => ['45', '60'], 'interest' => ['48', '33'], 'financing' => ['51', '34'],
        'maintenance' => ['55', '36'], 'spread' => ['60', '38'], 'spread_4' => ['63', '39'], 'spread_3' => ['66', '40'], 'spread_2' => ['69', '41'], 'spread_1' => ['72', '42'],
        'shared' => ['75', '52'], 'unshared' => ['78', '48'], 'other' => ['82', '49'], 'reduction' => ['88', '51'], 'building_grants' => ['89', ''],
    ];

    public const INCOME_KEYS = ['rent', 'rent_other', 'rent_relatives', 'utilities', 'settlement', 'utilities_relatives', 'earlier', 'garage', 'grants'];

    /**
     * @return list<string>
     */
    public static function costKeys(): array
    {
        return array_values(array_diff(array_keys(self::LINES), self::INCOME_KEYS, ['reduction', 'building_grants']));
    }

    /**
     * @param  array<string, mixed>  $tax  of {@see RealEstateTax::forYear()}
     * @return list<array{key: string, group: string, line: string, code: string, label: string, value: float, hint: string}>
     */
    public static function lines(RealEstate $realEstate, array $tax): array
    {
        $rental = $tax['rental'];

        if ($rental === null) {
            return [];
        }

        $year = $tax['year'];
        $income = $tax['income'];
        $entries = $realEstate->taxYears->firstWhere('year', $year) ?? new RealEstateTaxYear;
        $euro = fn (float $value): string => number_format($value, 2, ',', '.').' €';
        $lines = [];
        $labels = self::labels($year);
        $add = function (string $key, float $value, string $hint = '') use (&$lines, $labels): void {
            if (abs($value) >= 0.005) {
                [$line, $code] = self::LINES[$key];
                $group = match (true) {
                    in_array($key, self::INCOME_KEYS, true) => self::INCOME,
                    $key === 'reduction' => 'reduction',
                    $key === 'building_grants' => 'info',
                    default => self::COSTS,
                };
                $lines[] = ['key' => $key, 'group' => $group, 'line' => $line, 'code' => $code, 'label' => $labels[$key], 'value' => round($value, 2), 'hint' => $hint];
            }
        };

        $add('rent', $income['flats'], $tax['income_planned'] ? __('Planned rent – no payments entered') : __('Rent received in the year'));
        $add('rent_other', $income['rooms']);
        $add('rent_relatives', $income['relatives']);
        $add('utilities', $income['utilities'], __('Advance payments of the tenants'));
        $add('settlement', $entries->entry('settlement'));
        $add('utilities_relatives', $income['relatives_utilities']);
        $add('earlier', $entries->entry('other_income'));
        $add('garage', $income['garages'] + $entries->entry('garage'));
        $add('grants', $entries->entry('grants'));

        $depreciation = $tax['depreciation'];
        $method = ['linear' => __('linear'), 'declining' => __('declining'), 'rest' => __('over the remaining life')][$depreciation['method'] ?? 'linear'];
        $rate = ($depreciation['method'] ?? '') === 'declining' ? BuildingDepreciation::DECLINING_RATE : $rental['depreciation_rate'];
        $months = $depreciation['months'] ?? 12;
        $add('afa', $rental['depreciation'], number_format($rate, 1, ',', '').' % '.$method.', '.__('base :amount', ['amount' => $euro($rental['depreciation_base'])]).($months < 12 ? ', '.trans_choice(':count month|:count months', $months) : ''));
        $add('special', $rental['special']);
        $add('monument', $rental['monument'], __('certified: :amount', ['amount' => $euro(TaxProfile::for($realEstate)->amount('monument_amount'))]));
        $add('assets', $rental['assets'], collect($tax['assets'])->map(fn (array $asset) => $asset['label'].' '.$euro($asset['amount']))->implode(', '));
        $add('interest', $rental['interest'], self::lenders($realEstate, $year));
        $add('financing', $rental['financing']);
        $spread = $tax['spread'];
        $add('maintenance', $rental['maintenance'] - array_sum($spread), __('Invoices paid in the year'));

        foreach ([0, 4, 3, 2, 1] as $ago) {
            $total = $ago === 0 ? (float) $realEstate->invoices->filter(fn (RealEstateInvoice $invoice) => $invoice->spread_years > 1 && $invoice->paid_on?->year === $year)->sum('amount') : 0;
            $add('spread'.($ago ? '_'.$ago : ''), (float) ($spread[$year - $ago] ?? 0), $ago || $total <= 0 ? '' : __('Line 57: :amount in total', ['amount' => $euro($total)]));
        }

        // The flat monthly amount of a property is not split; with advance payments it is what the tenants pay back.
        $shared = $realEstate->costs->isEmpty() && $income['utilities'] > 0 ? $rental['costs'] : $rental['costs_recoverable'];
        $add('shared', $shared, __('Property tax, water, insurance, heating …'));
        $add('unshared', $rental['costs'] - $shared, __('Administration, bank fees'));
        $km = $entries->entry('travel_km');
        $add('other', $rental['other'], $km > 0 ? __(':km km at 0.30 €: :amount', ['km' => number_format($km, 0, ',', '.'), 'amount' => $euro($km * RealEstateTax::TRAVEL_RATE)]) : '');
        $add('reduction', $rental['reduction'], __('The tax office takes it off the costs itself.'));
        $add('building_grants', $entries->entry('building_grants'), __('Lowers the depreciation, no income.'));

        return $lines;
    }

    private static function lenders(RealEstate $realEstate, int $year): string
    {
        $names = $realEstate->loans->pluck('lender')->filter()->unique()->implode(', ');
        $discount = (float) $realEstate->loans->sum(fn (RealEstateLoan $loan) => RealEstateTax::discount($loan, $year));

        return $names.($discount > 0 ? ' ('.__('including a discount of :amount', ['amount' => number_format($discount, 2, ',', '.').' €']).')' : '');
    }

    /**
     * Details about the property at the top of the form.
     *
     * @return list<array{line: string, label: string, value: string}>
     */
    public static function details(RealEstate $realEstate, int $year): array
    {
        $profile = TaxProfile::for($realEstate);
        $shares = LetShare::for($realEstate, $year);
        $area = $realEstate->living_area ? number_format($realEstate->living_area, 2, ',', '.').' m²' : '';
        $yes = fn (bool $value): string => $value ? '1 = '.__('Yes') : '2 = '.__('No');
        $uses = $realEstate->units->map(fn ($unit) => $unit->useIn($year)?->kind);
        $rows = [
            ['4–5', __('Address'), $realEstate->address()],
            ['6', __('Reference of the property tax notice'), (string) $profile->text('reference')],
            ['7', __('Notary contract of the purchase'), $profile->date('contract_on')?->format('d.m.Y') ?? ''],
            ['7', __('Handed over to you on'), $realEstate->purchase_date?->format('d.m.Y') ?? ''],
            ['7', __('Completed on'), $profile->date('completed_on')?->format('d.m.Y') ?? ''],
            ['8', __('Notary contract of the sale'), $realEstate->sold_on?->year === $year ? ($profile->date('sale_contract_on')?->format('d.m.Y') ?? '') : ''],
            ['8', __('Handed over to the buyer on'), $realEstate->sold_on?->year === $year ? $realEstate->sold_on->format('d.m.Y') : ''],
            ['10', __('Holiday flat'), $yes($uses->contains('holiday'))],
            ['10', __('Let to relatives'), $yes($realEstate->tenants->contains(fn ($tenant) => $tenant->is_relative && $tenant->daysIn(Carbon::create($year, 1, 1), Carbon::create($year, 12, 31)) > 0))],
            ['11', __('Living area'), $area],
            ['12', __('Part of it used by yourself or given away'), $realEstate->living_area && $shares->let < 0.9995 ? number_format($realEstate->living_area * (1 - $shares->let), 2, ',', '.').' m²' : ''],
        ];

        return array_values(array_map(fn (array $row) => ['line' => $row[0], 'label' => $row[1], 'value' => $row[2]], array_filter($rows, fn (array $row) => $row[2] !== '')));
    }

    /**
     * The figures as they are kept when a year is closed.
     *
     * @param  array<string, mixed>  $tax
     * @return array<string, float>
     */
    public static function snapshot(RealEstate $realEstate, array $tax): array
    {
        return array_column(self::lines($realEstate, $tax), 'value', 'key') + ['result' => $tax['rental']['result'] ?? 0.0];
    }

    /**
     * What is different from the return as it was handed in.
     *
     * @param  array<string, mixed>  $tax
     * @return list<array{key: string, label: string, before: float, now: float}>
     */
    public static function changes(RealEstate $realEstate, array $tax, RealEstateTaxYear $closed): array
    {
        $now = self::snapshot($realEstate, $tax);
        $before = $closed->frozen ?? [];
        $labels = self::labels($tax['year']) + ['result' => __('Result')];
        $rows = [];

        foreach (array_unique([...array_keys($before), ...array_keys($now)]) as $key) {
            $old = (float) ($before[$key] ?? 0);
            $new = (float) ($now[$key] ?? 0);

            if (abs($old - $new) >= 0.01) {
                $rows[] = ['key' => $key, 'label' => $labels[$key] ?? $key, 'before' => $old, 'now' => $new];
            }
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(int $year): array
    {
        return [
            'rent' => __('Rent without utilities'), 'rent_other' => __('Rent of business premises'), 'rent_relatives' => __('Rent of relatives without utilities'),
            'utilities' => __('Utilities paid by tenants'), 'settlement' => __('Settlement of utilities (+ received, − paid back)'), 'utilities_relatives' => __('Utilities paid by relatives'),
            'earlier' => __('Rent for earlier years, deposits kept'), 'garage' => __('Rent for garages and advertising space'), 'grants' => __('Public grants for maintenance'),
            'afa' => __('Depreciation of the building'), 'special' => __('Special depreciation for new rental homes (§ 7b)'), 'monument' => __('Monument or redevelopment area (§ 7i, § 7h)'),
            'assets' => __('Depreciation of kitchen, furniture and devices'), 'interest' => __('Loan interest'), 'financing' => __('Costs of the loan (land charge, valuation)'),
            'maintenance' => __('Maintenance deducted in full'), 'spread' => __('Maintenance spread over several years, share of this year'),
            'spread_1' => __('Share of the maintenance of :year', ['year' => $year - 1]), 'spread_2' => __('Share of the maintenance of :year', ['year' => $year - 2]),
            'spread_3' => __('Share of the maintenance of :year', ['year' => $year - 3]), 'spread_4' => __('Share of the maintenance of :year', ['year' => $year - 4]),
            'shared' => __('Running costs passed on to tenants'), 'unshared' => __('Costs not passed on'), 'other' => __('Other costs'),
            'reduction' => __('Reduction for cheap letting'), 'building_grants' => __('Grants for purchase or construction'),
        ];
    }
}
