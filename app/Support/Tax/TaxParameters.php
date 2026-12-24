<?php

namespace App\Support\Tax;

use Illuminate\Support\Carbon;

/**
 * Amounts and rates of German income tax law per assessment year (enacted law only). Years without
 * own values use the latest known ones and count as provisional: the income tax reform planned for
 * 2027 had not passed parliament in December 2026.
 */
class TaxParameters
{
    public const LATEST = 2026;

    /** Year of the official forms the app has on board. */
    public const FORM_YEAR = 2025;

    /**
     * Tariff per year: basic allowance, end of zone 2, end of zone 3, start of the top rate, and the
     * factors of § 32a (1) EStG.
     *
     * @var array<int, array<string, int|float>>
     */
    private const YEARS = [
        2024 => [
            'basic' => 11784, 'zone2' => 17005, 'zone3' => 66760, 'zone4' => 277825,
            'a2' => 954.80, 'a3' => 181.19, 'c3' => 991.21, 'c4' => 10636.31, 'c5' => 18971.06,
            'soli_free' => 18130, 'child' => 9540, 'child_benefit' => 250, 'basic_pension_max' => 27566,
            'km' => 0.30, 'km_far' => 0.38, 'childcare_rate' => 2 / 3, 'childcare_max' => 4000,
        ],
        2025 => [
            'basic' => 12096, 'zone2' => 17443, 'zone3' => 68480, 'zone4' => 277825,
            'a2' => 932.30, 'a3' => 176.64, 'c3' => 1015.13, 'c4' => 10911.92, 'c5' => 19246.67,
            'soli_free' => 19950, 'child' => 9600, 'child_benefit' => 255, 'basic_pension_max' => 29344,
            'km' => 0.30, 'km_far' => 0.38, 'childcare_rate' => 0.8, 'childcare_max' => 4800,
        ],
        2026 => [
            'basic' => 12348, 'zone2' => 17799, 'zone3' => 69878, 'zone4' => 277825,
            'a2' => 914.51, 'a3' => 173.10, 'c3' => 1034.87, 'c4' => 11135.63, 'c5' => 19470.38,
            'soli_free' => 20350, 'child' => 9756, 'child_benefit' => 259, 'basic_pension_max' => 30826,
            'km' => 0.38, 'km_far' => 0.38, 'childcare_rate' => 0.8, 'childcare_max' => 4800,
        ],
    ];

    public const EMPLOYEE_FLAT_RATE = 1230;

    public const HOME_OFFICE_DAY = 6;

    public const HOME_OFFICE_MAX = 1260;

    public const PUBLIC_TRANSPORT_CAP = 4500;

    public const SAVER_ALLOWANCE = 1000;

    public const TRADE_TAX_ALLOWANCE = 24500;

    /**
     * @return array<string, float>
     */
    public static function for(int $year): array
    {
        return array_map(floatval(...), self::YEARS[$year] ?? self::YEARS[$year > self::LATEST ? self::LATEST : min(array_keys(self::YEARS))]);
    }

    public static function isProvisional(int $year): bool
    {
        return ! isset(self::YEARS[$year]);
    }

    /**
     * Last day for the return without and with a tax adviser (weekends move it to the next working day).
     *
     * @return array{own: string, adviser: string, voluntary: string}
     */
    public static function deadlines(int $year): array
    {
        $next = function (string $date): string {
            $day = Carbon::parse($date);

            while ($day->isWeekend()) {
                $day->addDay();
            }

            return $day->toDateString();
        };

        $own = $year === 2024 ? '2025-07-31' : ($year + 1).'-07-31';
        $adviser = $year === 2024 ? '2026-04-30' : ($year + 2).'-02-'.(((($year + 2) % 4) === 0) ? '29' : '28');

        return ['own' => $next($own), 'adviser' => $next($adviser), 'voluntary' => $next(($year + 4).'-12-31')];
    }
}
