<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use Illuminate\Support\Carbon;

/**
 * The rent received in a tax year, split the way Anlage V asks for it.
 */
class RentIncome
{
    /** Rent for January counts in the new year when it arrives from this day of December on (§ 11 (1) EStG). */
    private const EARLY_FROM = '-12-22';

    /**
     * @return array{total: float, flats: float, rooms: float, garages: float, relatives: float, utilities: float, relatives_utilities: float}
     */
    public static function in(RealEstate $realEstate, int $year): array
    {
        $sums = ['flats' => 0.0, 'rooms' => 0.0, 'garages' => 0.0, 'relatives' => 0.0, 'utilities' => 0.0, 'relatives_utilities' => 0.0];
        $realEstate->loadMissing('units');

        foreach ($realEstate->tenants()->with(['rentChanges', 'payments' => fn ($query) => $query->whereBetween('paid_on', [($year - 1).self::EARLY_FROM, $year.'-12-31'])])->get() as $tenant) {
            $kind = $realEstate->units->firstWhere('id', $tenant->unit_id)?->kind;

            foreach ($tenant->payments as $payment) {
                if (self::yearOf($payment, $tenant) !== $year) {
                    continue;
                }

                // The rent of the month a payment is for decides how much of it is advance payment.
                $rent = $tenant->rentOn($payment->month);
                $total = $rent['cold'] + $rent['advance'];
                $advance = $total > 0 ? $payment->amount * $rent['advance'] / $total : 0.0;
                $sums[$tenant->is_relative ? 'relatives_utilities' : 'utilities'] += $advance;
                $sums[match (true) {
                    $tenant->is_relative => 'relatives',
                    $kind === RealEstateUnit::COMMERCIAL => 'rooms',
                    $kind === RealEstateUnit::PARKING => 'garages',
                    default => 'flats',
                }] += $payment->amount - $advance;
            }
        }

        $sums = array_map(fn (float $sum) => round($sum, 2), $sums);

        return ['total' => round(array_sum($sums), 2)] + $sums;
    }

    private static function yearOf(RealEstateRentPayment $payment, RealEstateTenant $tenant): int
    {
        $paid = Carbon::parse($payment->paid_on);
        $isEarly = $payment->month->month === 1 && $payment->month->year === $paid->year + 1 && $paid->toDateString() >= $paid->year.self::EARLY_FROM && $tenant->due_day <= 10;

        return $isEarly ? $paid->year + 1 : $paid->year;
    }

    /**
     * Rent of the year that is agreed but has not arrived yet.
     */
    public static function open(RealEstate $realEstate, int $year): float
    {
        $sum = 0.0;

        foreach (RentalAccounting::rentOverview($realEstate, $year)['tenants'] as $row) {
            foreach ($row['months'] as $number => $month) {
                $isOwned = $realEstate->sold_on === null || Carbon::create($year, $number, 1)->lte($realEstate->sold_on);
                $sum += $isOwned && $month['expected'] !== null ? max(0, $month['expected'] - $month['paid']) : 0;
            }
        }

        return round($sum, 2);
    }

    /**
     * How much of the costs of cheaply let flats does not count (§ 21 (2) EStG): below half of the usual
     * rent only the paid share counts. Between 50 and 66 % a forecast has to show a surplus.
     *
     * @return array{share: float, percent: ?float, check: list<string>, reduced: list<string>}
     */
    public static function cheap(RealEstate $realEstate, int $year): array
    {
        $from = Carbon::create($year, 1, 1);
        $until = $from->copy()->endOfYear();
        $units = $realEstate->units->reject(fn (RealEstateUnit $unit) => $unit->kind === RealEstateUnit::PARKING);
        $let = (float) $units->sum(fn (RealEstateUnit $unit) => (float) $unit->area * LetShare::ofUnit($unit, $year));
        $share = 0.0;
        $check = $reduced = [];

        foreach ($realEstate->tenants()->with('rentChanges')->where('usual_rent', '>', 0)->get() as $tenant) {
            $days = $tenant->daysIn($from, $until);

            if ($days === 0 || $tenant->usual_rent <= 0) {
                continue;
            }

            $ratio = $tenant->monthlyTotal($tenant->move_out_on?->min($until) ?? $until) / $tenant->usual_rent;
            $label = $tenant->name.' ('.number_format($ratio * 100, 0).' %)';

            if ($ratio < 0.5) {
                $area = (float) ($units->firstWhere('id', $tenant->unit_id)->area ?? 0);
                $share += ($let > 0 && $area > 0 ? min(1, $area / $let) : 1 / max(1, $units->count())) * (1 - $ratio) * $days / $from->daysInYear;
                $reduced[] = $label;
            } elseif ($ratio < 0.66) {
                $check[] = $label;
            }
        }

        return ['share' => min(1.0, $share), 'percent' => $share > 0 ? round($share * 100, 1) : null, 'check' => $check, 'reduced' => $reduced];
    }
}
