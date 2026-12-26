<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateCost;
use App\Models\RealEstateInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The running costs of a property: what they come to per month and year, and what happens with each
 * of them once the first tenant moves in. The flat monthly amount of the property only counts as long
 * as there are no single costs.
 */
class RunningCosts
{
    /** The check opens this many days before the first tenant moves in. */
    private const CHECK_DAYS = 60;

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'type' => ['required', Rule::in(array_keys(RealEstateCost::typeLabels()))],
            $prefix.'label' => ['required', 'string', 'max:255'],
            $prefix.'amount' => ['required', 'numeric', 'min:0', 'max:10000000'],
            $prefix.'frequency' => ['required', Rule::in(array_keys(RealEstateCost::FREQUENCIES))],
            $prefix.'starts_on' => ['nullable', 'date'],
            $prefix.'ends_on' => ['nullable', 'date', 'after_or_equal:'.$prefix.'starts_on'],
            $prefix.'recoverable' => ['boolean'],
            $prefix.'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(RealEstate $realEstate, array $data, ?int $userId, ?RealEstateCost $cost = null): RealEstateCost
    {
        $data['recoverable'] = ($data['recoverable'] ?? false) && ! in_array($data['type'], RealEstateCost::OWN_TYPES, true);
        $data['amount'] = round((float) $data['amount'], 2);

        // Who pays has been chosen knowingly once there are tenants.
        if ($data['recoverable'] || self::firstLetOn($realEstate) !== null) {
            $data['checked_on'] = $cost?->checked_on?->toDateString() ?? today()->toDateString();
        }

        if ($cost) {
            $cost->update($data + ($data['recoverable'] ? [] : ['recoverable_from' => null]));
        } else {
            $cost = RealEstateCost::create($data + ['real_estate_id' => $realEstate->id, 'created_by' => $userId]);
        }

        $realEstate->unsetRelation('costs');

        return $cost;
    }

    /**
     * Turns the flat monthly amount of the property into a single cost.
     */
    public static function adoptFlatAmount(RealEstate $realEstate, ?int $userId): void
    {
        abort_if((float) $realEstate->monthly_costs <= 0 || $realEstate->costs()->exists(), 422);
        self::save($realEstate, ['type' => 'own', 'label' => __('Costs that are not allocated'), 'amount' => $realEstate->monthly_costs, 'frequency' => 'monthly', 'recoverable' => false], $userId);
    }

    /**
     * What stays with the owner per month on a day.
     */
    public static function monthlyOwn(RealEstate $realEstate, ?Carbon $on = null): float
    {
        $on ??= today();
        $realEstate->loadMissing('costs');

        if ($realEstate->costs->isEmpty()) {
            return (float) $realEstate->monthly_costs;
        }

        return round((float) $realEstate->costs->filter(fn (RealEstateCost $cost) => $cost->isActiveOn($on) && ! $cost->isRecoverableOn($on))->sum(fn (RealEstateCost $cost) => $cost->monthly()), 2);
    }

    /**
     * What is paid in a year: a yearly cost counts in the month it is due (§ 11 EStG), not in twelfths.
     *
     * @return array{own: float, recoverable: float}
     */
    public static function paidIn(RealEstate $realEstate, int $year): array
    {
        return self::paidBetween($realEstate, Carbon::create($year, 1, 1), Carbon::create($year, 12, 31));
    }

    /**
     * @return array{own: float, recoverable: float}
     */
    public static function paidBetween(RealEstate $realEstate, Carbon $from, Carbon $until): array
    {
        $realEstate->loadMissing('costs');
        $sums = ['own' => 0.0, 'recoverable' => 0.0];

        foreach ($realEstate->costs as $cost) {
            foreach (self::dueMonths($realEstate, $cost, $from, $until) as $month) {
                $sums[$cost->isRecoverableOn($month->copy()->endOfMonth()) ? 'recoverable' : 'own'] += $cost->amount;
            }
        }

        return array_map(fn (float $sum) => round($sum, 2), $sums);
    }

    /**
     * The months in which a cost is paid. The first payment sets the rhythm; without one it is January.
     *
     * @return list<Carbon>
     */
    public static function dueMonths(RealEstate $realEstate, RealEstateCost $cost, Carbon $from, Carbon $until): array
    {
        $step = RealEstateCost::FREQUENCIES[$cost->frequency];
        $anchor = $cost->starts_on->month ?? 1;
        $start = ($cost->starts_on ?? $realEstate->purchase_date)?->copy()->startOfMonth();
        $months = [];

        for ($month = $from->copy()->startOfMonth(); $month->lte($until); $month->addMonth()) {
            if (($start === null || $month->gte($start)) && ($cost->ends_on === null || $month->lte($cost->ends_on)) && ($month->month - $anchor) % $step === 0) {
                $months[] = $month->copy();
            }
        }

        return $months;
    }

    // ── Check when the letting starts ────────────────────────────────────

    public static function firstLetOn(RealEstate $realEstate): ?Carbon
    {
        $first = $realEstate->tenants()->reorder()->min('move_in_on');

        return $first ? Carbon::parse((string) $first)->startOfDay() : null;
    }

    /**
     * Costs from before the first tenant nobody has decided about yet.
     *
     * @return Collection<int, RealEstateCost>
     */
    public static function toCheck(RealEstate $realEstate): Collection
    {
        $letOn = self::firstLetOn($realEstate);

        if ($letOn === null || $letOn->gt(today()->addDays(self::CHECK_DAYS))) {
            return collect();
        }

        $realEstate->loadMissing('costs');

        return $realEstate->costs->filter(fn (RealEstateCost $cost) => $cost->checked_on === null && ($cost->ends_on === null || $cost->ends_on->gte($letOn)))->values()->toBase();
    }

    /**
     * "own": it goes on as the owner's cost, "recoverable": the tenants pay it from the first move-in
     * on, "ends": it stops the day before.
     */
    public static function decide(RealEstateCost $cost, string $decision): void
    {
        $letOn = self::firstLetOn($cost->realEstate);
        abort_if($letOn === null || ($decision === 'recoverable' && in_array($cost->type, RealEstateCost::OWN_TYPES, true)), 422);
        $cost->update(['checked_on' => today()->toDateString()] + match ($decision) {
            'recoverable' => ['recoverable' => true, 'recoverable_from' => $letOn->toDateString()],
            'ends' => ['ends_on' => $letOn->copy()->subDay()->max($cost->starts_on ?? $letOn->copy()->subDay())->toDateString()],
            default => ['recoverable' => false, 'recoverable_from' => null],
        });
    }

    // ── Overview ─────────────────────────────────────────────────────────

    /**
     * @return array{year: int, monthly_own: float, monthly_recoverable: float, own: float, recoverable: float, repairs: float, maintenance: float, total: float}
     */
    public static function summary(RealEstate $realEstate, int $year): array
    {
        $paid = self::paidIn($realEstate, $year);
        $today = today();
        $upkeep = RealEstateInvoice::where('real_estate_id', $realEstate->id)->whereNotNull('upkeep')->whereBetween('paid_on', [$year.'-01-01', $year.'-12-31'])->get();
        $repairs = round((float) $upkeep->where('upkeep', RealEstateInvoice::REPAIR)->sum('amount'), 2);
        $maintenance = round((float) $upkeep->where('upkeep', RealEstateInvoice::MAINTENANCE)->sum('amount'), 2);

        return [
            'year' => $year,
            'monthly_own' => self::monthlyOwn($realEstate),
            'monthly_recoverable' => round((float) $realEstate->costs->filter(fn (RealEstateCost $cost) => $cost->isActiveOn($today) && $cost->isRecoverableOn($today))->sum(fn (RealEstateCost $cost) => $cost->monthly()), 2),
            'own' => $paid['own'],
            'recoverable' => $paid['recoverable'],
            'repairs' => $repairs,
            'maintenance' => $maintenance,
            'total' => round($paid['own'] + $paid['recoverable'] + $repairs + $maintenance, 2),
        ];
    }
}
