<?php

namespace App\Support\Finance\Reports;

use App\Support\Finance\FinancePeriod;
use Illuminate\Support\Carbon;

/**
 * Periods of a finance report. All but the free range move with the day the report is created, so a
 * scheduled report always covers e.g. the month before.
 */
class ReportPeriod
{
    public const CUSTOM = 'custom';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'last_month' => __('Last month'),
            'this_month' => __('This month'),
            'last_quarter' => __('Last quarter'),
            'this_quarter' => __('This quarter'),
            'last_half_year' => __('Last half-year'),
            'ytd' => __('This year'),
            'last_year' => __('Last year'),
            '3m' => __('Last 3 months'),
            '6m' => __('Last 6 months'),
            '12m' => __('Last 12 months'),
            self::CUSTOM => __('Custom range'),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function range(string $period, ?Carbon $customFrom = null, ?Carbon $customTo = null): array
    {
        $today = now();
        $halfStart = $today->copy()->startOfYear()->addMonths($today->month > 6 ? 6 : 0);

        return match ($period) {
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()->endOfDay()],
            'last_month' => [$today->copy()->startOfMonth()->subMonth(), $today->copy()->startOfMonth()->subDay()->endOfDay()],
            'this_quarter' => [$today->copy()->startOfQuarter(), $today->copy()->endOfDay()],
            'last_quarter' => [$today->copy()->startOfQuarter()->subMonths(3), $today->copy()->startOfQuarter()->subDay()->endOfDay()],
            'last_half_year' => [$halfStart->copy()->subMonths(6), $halfStart->copy()->subDay()->endOfDay()],
            self::CUSTOM => FinancePeriod::customRange($customFrom?->toDateString(), $customTo?->toDateString()),
            default => FinancePeriod::range($period),
        };
    }

    /**
     * "November 2026", "3. Quartal 2026", "2025" or the dates.
     */
    public static function label(Carbon $from, Carbon $to): string
    {
        $fullMonths = $from->day === 1 && $to->isSameDay($to->copy()->endOfMonth());

        return match (true) {
            $fullMonths && $from->isSameMonth($to) => $from->translatedFormat('F Y'),
            $fullMonths && $from->month === 1 && $to->month === 12 && $from->year === $to->year => (string) $from->year,
            $fullMonths && $from->isSameQuarter($to) && $from->isSameDay($from->copy()->startOfQuarter()) && $to->isSameDay($to->copy()->endOfQuarter()) => __('Quarter :quarter :year', ['quarter' => $from->quarter, 'year' => $from->year]),
            default => $from->format('d.m.Y').' – '.$to->format('d.m.Y'),
        };
    }

    /**
     * The period to compare with: the full month, quarter … before, otherwise the same number of days before.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function previous(Carbon $from, Carbon $to): array
    {
        if ($from->day === 1 && $to->isSameDay($to->copy()->endOfMonth())) {
            $months = (int) $from->copy()->startOfMonth()->diffInMonths($to->copy()->startOfMonth()) + 1;

            return [$from->copy()->subMonthsNoOverflow($months), $from->copy()->subDay()->endOfDay()];
        }

        return FinancePeriod::previousRange($from, $to);
    }
}
