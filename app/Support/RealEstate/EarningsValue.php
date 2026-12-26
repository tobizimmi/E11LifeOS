<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;
use App\Models\RealEstateUnit;

/**
 * What a residential building is worth going by its rent (earnings value, simplified after the
 * ImmoWertV 2021): the net rent minus the interest on the land, for as long as the building lasts,
 * plus the land. An estimate, not an appraisal.
 */
class EarningsValue
{
    /**
     * Years a residential building lasts (annex 1).
     */
    public const LIFESPAN = 80;

    public const DEFAULT_INTEREST = 2.5;

    /**
     * Costs of the owner per year (annex 3, values for 2026).
     */
    private const ADMIN_FLAT = 367.0;

    private const ADMIN_PARKING = 48.0;

    private const UPKEEP_SQM = 14.40;

    private const UPKEEP_PARKING = 108.0;

    private const LOSS_RATE = 2.0;

    /**
     * Points for modernisation (annex 2, table 1).
     */
    public const MAX_POINTS = ['roof' => 4, 'windows' => 2, 'pipes' => 2, 'heating' => 2, 'facade' => 4, 'bathroom' => 2, 'interior' => 2, 'layout' => 2];

    /**
     * Trades of the budget that stand for a modernisation.
     */
    private const TRADES = [
        'roof' => ['roof'], 'windows' => ['windows'], 'pipes' => ['plumbing', 'electrical'], 'heating' => ['heating'], 'facade' => ['facade', 'insulation'],
        'bathroom' => ['bathroom'], 'interior' => ['drywall', 'plaster', 'floors', 'painting', 'carpentry'], 'layout' => ['structure'],
    ];

    /**
     * Factors a, b, c and the relative age in % from which they apply, by points (annex 2, table 3).
     */
    private const LIFE = [
        [1.2500, 2.6250, 1.5250, 60], [1.2500, 2.6250, 1.5250, 60], [1.0767, 2.2757, 1.3878, 55], [0.9033, 1.9263, 1.2505, 55], [0.7300, 1.5770, 1.1133, 40],
        [0.6725, 1.4578, 1.0850, 35], [0.6150, 1.3385, 1.0567, 30], [0.5575, 1.2193, 1.0283, 25], [0.5000, 1.1000, 1.0000, 20], [0.4660, 1.0270, 0.9906, 19],
        [0.4320, 0.9540, 0.9811, 18], [0.3980, 0.8810, 0.9717, 17], [0.3640, 0.8080, 0.9622, 16], [0.3300, 0.7350, 0.9528, 15], [0.3040, 0.6760, 0.9506, 14],
        [0.2780, 0.6170, 0.9485, 13], [0.2520, 0.5580, 0.9463, 12], [0.2260, 0.4990, 0.9442, 11], [0.2000, 0.4400, 0.9420, 10], [0.2000, 0.4400, 0.9420, 10], [0.2000, 0.4400, 0.9420, 10],
    ];

    /**
     * Modernisation lengthens the life to at most this share.
     */
    private const LIFE_CAP = 0.7;

    /**
     * @return array<string, string>
     */
    public static function pointLabels(): array
    {
        return [
            'roof' => __('Roof renewed and insulated'), 'windows' => __('Windows and outer doors'), 'pipes' => __('Pipes and cables'), 'heating' => __('Heating'),
            'facade' => __('Outer walls insulated'), 'bathroom' => __('Bathrooms'), 'interior' => __('Floors, ceilings and stairs'), 'layout' => __('Floor plan improved'),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [
            $prefix.'market_rent' => ['required', 'numeric', 'gt:0', 'max:200'],
            $prefix.'area' => ['required', 'numeric', 'gt:0', 'max:100000'],
            $prefix.'land_price' => ['required', 'numeric', 'min:0', 'max:100000'],
            $prefix.'plot' => ['required', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'interest' => ['required', 'numeric', 'min:0.1', 'max:15'],
            $prefix.'construction_year' => ['required', 'integer', 'min:1500', 'max:'.((int) now()->year + 5)],
            $prefix.'remaining' => ['nullable', 'integer', 'min:1', 'max:120'],
            $prefix.'points' => ['array'],
        ];

        foreach (self::MAX_POINTS as $key => $max) {
            $rules[$prefix.'points.'.$key] = ['nullable', 'integer', 'min:0', 'max:'.$max];
        }

        return $rules;
    }

    /**
     * What is saved, or what the property tells.
     *
     * @return array{market_rent: ?float, area: ?float, land_price: ?float, plot: ?float, interest: float, construction_year: ?int, remaining: ?int, points: array<string, int>}
     */
    public static function inputs(RealEstate $realEstate): array
    {
        $saved = $realEstate->earnings_inputs ?? [];
        $units = $realEstate->units->where('kind', '!=', RealEstateUnit::PARKING);
        $area = $realEstate->living_area ?: ((float) $units->sum('area') ?: null);
        $done = $realEstate->budgetItems->filter(fn (RealEstateBudgetItem $item): bool => $item->status === 'done')->pluck('trade')->all();
        $number = fn (string $key, float|int|null $default): ?float => isset($saved[$key]) ? (float) $saved[$key] : ($default === null ? null : (float) $default);
        $points = [];

        foreach (self::MAX_POINTS as $key => $max) {
            $points[$key] = (int) ($saved['points'][$key] ?? (array_intersect(self::TRADES[$key], $done) !== [] ? $max : 0));
        }

        return [
            'market_rent' => $number('market_rent', $realEstate->local_rent ?? self::currentRent($realEstate, (float) $area)),
            'area' => $number('area', $area),
            'land_price' => $number('land_price', null),
            'plot' => $number('plot', $realEstate->plot_area),
            'interest' => (float) $number('interest', self::DEFAULT_INTEREST),
            'construction_year' => ($year = $number('construction_year', $realEstate->construction_year)) === null ? null : (int) $year,
            'remaining' => isset($saved['remaining']) ? (int) $saved['remaining'] : null,
            'points' => $points,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with {@see rules()}
     */
    public static function save(RealEstate $realEstate, array $data): void
    {
        $realEstate->update(['earnings_inputs' => [
            'market_rent' => (float) $data['market_rent'], 'area' => (float) $data['area'], 'land_price' => (float) $data['land_price'], 'plot' => (float) $data['plot'], 'interest' => (float) $data['interest'],
            'construction_year' => (int) $data['construction_year'], 'remaining' => ($data['remaining'] ?? null) ? (int) $data['remaining'] : null,
            'points' => array_map(fn (string $key): int => (int) ($data['points'][$key] ?? 0), array_combine(array_keys(self::MAX_POINTS), array_keys(self::MAX_POINTS))),
        ]]);
    }

    /**
     * Null while something is missing.
     *
     * @param  array<string, mixed>  $in  as from {@see inputs()}
     * @return array{gross: float, parking: float, admin: float, upkeep: float, loss: float, net: float, land: float, land_interest: float, building_yield: float, remaining: int, factor: float, building: float, value: float, rounded: float, per_sqm: float, multiple: float}|null
     */
    public static function of(RealEstate $realEstate, array $in): ?array
    {
        foreach (['market_rent', 'area', 'land_price', 'plot', 'interest', 'construction_year'] as $key) {
            if (! is_numeric($in[$key] ?? null)) {
                return null;
            }
        }

        $spots = $realEstate->units->where('kind', RealEstateUnit::PARKING);
        $flats = max(1, $realEstate->units->where('kind', '!=', RealEstateUnit::PARKING)->count());
        $area = (float) $in['area'];
        $parking = round((float) $spots->sum('target_rent') * 12, 2);
        $gross = round((float) $in['market_rent'] * $area * 12, 2) + $parking;
        $admin = self::ADMIN_FLAT * $flats + self::ADMIN_PARKING * $spots->count();
        $upkeep = round(self::UPKEEP_SQM * $area + self::UPKEEP_PARKING * $spots->count(), 2);
        $loss = round($gross * self::LOSS_RATE / 100, 2);
        $net = round($gross - $admin - $upkeep - $loss, 2);
        $land = round((float) $in['land_price'] * (float) $in['plot'], 2);
        $rate = (float) $in['interest'] / 100;
        $landInterest = round($land * $rate, 2);
        $remaining = (int) (($in['remaining'] ?? null) ?: self::remainingLife((int) $in['construction_year'], (int) array_sum(array_map('intval', $in['points'] ?? []))));
        $factor = (1 - (1 + $rate) ** -$remaining) / $rate;
        $building = round(max(0, $net - $landInterest) * $factor, 2);
        $value = round($building + $land, 2);

        return [
            'gross' => round($gross, 2), 'parking' => $parking, 'admin' => round($admin, 2), 'upkeep' => $upkeep, 'loss' => $loss, 'net' => $net, 'land' => $land, 'land_interest' => $landInterest,
            'building_yield' => round($net - $landInterest, 2), 'remaining' => $remaining, 'factor' => round($factor, 2), 'building' => $building, 'value' => $value, 'rounded' => round($value, -3),
            'per_sqm' => round($value / $area, 2), 'multiple' => $gross > 0 ? round($value / $gross, 1) : 0.0,
        ];
    }

    /**
     * Years the building still lasts, longer after modernisation.
     */
    public static function remainingLife(int $constructionYear, int $points): int
    {
        $age = max(0, (int) now()->year - $constructionYear);
        $plain = self::LIFESPAN - $age;
        [$a, $b, $c, $from] = self::LIFE[max(0, min(20, $points))];
        // An old building does not fall below what the model gives at the end of its life.
        $age = min($age, self::LIFESPAN);

        if ($age / self::LIFESPAN * 100 < $from) {
            return max(1, $plain);
        }

        $modern = $a * $age ** 2 / self::LIFESPAN - $b * $age + $c * self::LIFESPAN;

        return (int) max(1, $plain, round(min(self::LIFESPAN * self::LIFE_CAP, $modern)));
    }

    /**
     * Cold rent per m² that is paid now.
     */
    private static function currentRent(RealEstate $realEstate, float $area): ?float
    {
        $rows = collect(Units::overview($realEstate)['units'])->filter(fn (array $row): bool => $row['per_area'] !== null && $row['unit']->kind !== RealEstateUnit::PARKING);
        $let = (float) $rows->sum(fn (array $row): float => $row['rent'] / $row['per_area']);

        if ($let > 0) {
            return round((float) $rows->sum('rent') / $let, 2);
        }

        return $realEstate->monthly_rent > 0 && $area > 0 ? round($realEstate->monthly_rent / $area, 2) : null;
    }
}
