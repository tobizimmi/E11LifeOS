<?php

namespace App\Support\RealEstate;

use App\Models\RealEstateRentChange;
use App\Models\RealEstateTenant;
use App\Models\RealEstateUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Rent increases for flats under German law (as of December 2026): up to the local comparative rent
 * (§ 558 BGB), after a modernisation (§§ 559 and 559c BGB), steps of a graduated rent (§ 557a BGB),
 * by agreement (§ 557 BGB) and the advance payment for utilities (§ 560 BGB). The index rent has its
 * own calculation in RentalAccounting. A help for calculating, not legal advice; the increase after a
 * new heating (§ 559e BGB) is not covered.
 */
class RentIncrease
{
    /** Most a rent may rise within three years, in percent (§ 558 Abs. 3 BGB). */
    public const CAP = 20;

    public const CAP_TIGHT = 15;

    /** Part of the modernisation costs a year of rent may rise by, in percent (§ 559 Abs. 1 BGB). */
    public const MODERNISATION_RATE = 8;

    /** Most a rent may rise by modernisation within six years, per m² (§ 559 Abs. 3a BGB). */
    public const MODERNISATION_CAP = 3.0;

    public const MODERNISATION_CAP_LOW = 2.0;

    public const LOW_RENT = 7.0;

    /** Costs per flat up to which the simplified procedure is possible (§ 559c Abs. 1 BGB). */
    public const SIMPLIFIED_LIMIT = 10000;

    /** Flat-rate deduction for maintenance in the simplified procedure, in percent. */
    public const SIMPLIFIED_DEDUCTION = 30;

    /** How the local comparative rent is proven (§ 558a Abs. 2 BGB). */
    public const REASONS = ['rent_index', 'database', 'expert', 'comparables'];

    /**
     * What can be entered here; the index rent goes through its calculator.
     *
     * @return list<string>
     */
    public static function kinds(): array
    {
        return array_values(array_diff(RealEstateRentChange::KINDS, [RealEstateRentChange::INDEX]));
    }

    /**
     * @return array<string, string>
     */
    public static function reasonLabels(): array
    {
        return ['rent_index' => __('Rent index of the town'), 'database' => __('Rent database'), 'expert' => __('Expert opinion'), 'comparables' => __('Three comparable flats')];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:10000000'];

        return [
            $prefix.'kind' => ['required', Rule::in(self::kinds())],
            $prefix.'declared_on' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            $prefix.'local_rent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            $prefix.'reason' => ['nullable', Rule::in(self::REASONS)],
            $prefix.'reason_text' => ['nullable', 'string', 'max:3000'],
            $prefix.'costs' => $money,
            $prefix.'maintenance' => $money,
            $prefix.'subsidies' => $money,
            $prefix.'whole_house' => ['nullable', 'boolean'],
            $prefix.'simplified' => ['nullable', 'boolean'],
            $prefix.'announced' => ['nullable', 'boolean'],
            $prefix.'measure' => ['nullable', 'string', 'max:3000'],
            $prefix.'effective_on' => ['nullable', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            $prefix.'cold_rent' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            $prefix.'advance' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ];
    }

    /**
     * Calculates an increase from the form. "problems" say why it is not possible (yet), "notes" what
     * to look at before sending the letter.
     *
     * @param  array<string, mixed>  $input
     * @return array{kind: string, old: float, new: ?float, max: ?float, increase: ?float, percent: ?float, old_advance: float, new_advance: float, effective_on: Carbon, consent_until: ?Carbon, lawsuit_until: ?Carbon, allowed: bool, problems: list<string>, notes: list<string>, steps: list<array{label: string, value: string}>, details: array<string, mixed>}
     */
    public static function calculate(RealEstateTenant $tenant, array $input): array
    {
        $received = Carbon::parse((string) $input['declared_on'])->startOfDay();

        $result = match ($input['kind']) {
            RealEstateRentChange::COMPARISON => self::comparison($tenant, $input, $received),
            RealEstateRentChange::MODERNISATION => self::modernisation($tenant, $input, $received),
            default => self::agreed($tenant, $input, $received),
        };

        if ($tenant->rentedUnit?->kind === RealEstateUnit::COMMERCIAL && in_array($input['kind'], [RealEstateRentChange::COMPARISON, RealEstateRentChange::MODERNISATION], true)) {
            $result['problems'][] = __('These rules are for flats. For business premises the contract decides.');
        }

        if ($tenant->move_out_on && $result['effective_on']->gt($tenant->move_out_on)) {
            $result['problems'][] = __('The tenant has moved out by then.');
        }

        $change = $result['new'] === null ? null : round($result['new'] - $result['old'], 2);

        return $result + [
            'kind' => $input['kind'],
            'increase' => $change,
            'percent' => $change === null || $result['old'] <= 0 ? null : round($change / $result['old'] * 100, 2),
            'allowed' => $result['problems'] === [] && $result['new'] !== null,
        ];
    }

    /**
     * Calculates and writes down the increase. A request up to the local comparative rent waits for the
     * tenant's consent, everything else applies from its day on.
     *
     * @param  array<string, mixed>  $input
     */
    public static function save(RealEstateTenant $tenant, array $input): RealEstateRentChange
    {
        $result = self::calculate($tenant, $input);
        abort_unless($result['allowed'], 422, $result['problems'][0] ?? __('Enter the new rent.'));

        // The local rent is entered once and stays with the property.
        if ($result['kind'] === RealEstateRentChange::COMPARISON && (float) ($input['local_rent'] ?? 0) > 0) {
            $tenant->realEstate->update(['local_rent' => (float) $input['local_rent']]);
        }

        return DB::transaction(fn () => RentHistory::add($tenant, [
            'created_by' => Auth::id(),
            'kind' => $result['kind'],
            'status' => $result['kind'] === RealEstateRentChange::COMPARISON ? RealEstateRentChange::REQUESTED : RealEstateRentChange::ACCEPTED,
            'declared_on' => Carbon::parse((string) $input['declared_on'])->toDateString(),
            'effective_on' => $result['effective_on']->toDateString(),
            'consent_until' => $result['consent_until']?->toDateString(),
            'lawsuit_until' => $result['lawsuit_until']?->toDateString(),
            'new_cold_rent' => $result['new'],
            'new_advance' => $result['new_advance'],
            'details' => $result['details'] + ['steps' => $result['steps'], 'previous_change_on' => $tenant->last_rent_change_on?->toDateString()],
        ]));
    }

    /**
     * The tenant's answer to a request; a partial consent can name a lower rent.
     */
    public static function answer(RealEstateRentChange $change, bool $accepted, ?float $coldRent = null): void
    {
        abort_unless($change->status === RealEstateRentChange::REQUESTED, 422);
        $change->update([
            'status' => $accepted ? RealEstateRentChange::ACCEPTED : RealEstateRentChange::REJECTED,
            'new_cold_rent' => $accepted && $coldRent !== null ? round(min(max($coldRent, $change->old_cold_rent), $change->new_cold_rent), 2) : $change->new_cold_rent,
        ]);

        if ($accepted) {
            RentHistory::apply($change->tenant);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{old: float, new: ?float, max: ?float, old_advance: float, new_advance: float, effective_on: Carbon, consent_until: ?Carbon, lawsuit_until: ?Carbon, problems: list<string>, notes: list<string>, steps: list<array{label: string, value: string}>, details: array<string, mixed>}
     */
    private static function comparison(RealEstateTenant $tenant, array $input, Carbon $received): array
    {
        $problems = [];
        $notes = [];
        $area = self::area($tenant);
        $local = (float) ($input['local_rent'] ?? 0);
        $last = self::lastIncreaseOn($tenant);
        $earliestRequest = $last->copy()->addYear();
        // Consent until the end of the second month after the request, the new rent from the third month on.
        $consentUntil = $received->copy()->startOfMonth()->addMonths(2)->endOfMonth()->startOfDay();
        $effective = $received->copy()->startOfMonth()->addMonths(3);
        $unchanged = $last->copy()->addMonths(15);

        if ($effective->lt($unchanged)) {
            $effective = $unchanged->day === 1 ? $unchanged : $unchanged->copy()->startOfMonth()->addMonth();
        }

        $current = $tenant->rentOn($effective->copy()->subDay());
        $base = $tenant->rentOn($effective->copy()->subYears(3)->max($tenant->move_in_on))['cold'];
        // Increases after a modernisation come on top of the cap.
        $modernised = (float) $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)->where('kind', RealEstateRentChange::MODERNISATION)
            ->filter(fn (RealEstateRentChange $change) => $change->effective_on->gt($effective->copy()->subYears(3)) && $change->effective_on->lt($effective))->sum(fn (RealEstateRentChange $change) => $change->increase());
        $percent = $tenant->realEstate->tight_market ? self::CAP_TIGHT : self::CAP;
        $capped = round($base * (1 + $percent / 100) + $modernised, 2);
        $localTotal = $area ? round($area * $local, 2) : 0.0;
        $max = $local > 0 && $area ? min($capped, $localTotal) : null;

        if ($tenant->rent_adjustment === 'index') {
            $problems[] = __('With an index rent this increase is not possible (§ 557b BGB).');
        } elseif ($tenant->rent_adjustment === 'graduated') {
            $problems[] = __('With a graduated rent this increase is not possible (§ 557a BGB).');
        }

        if (! $area) {
            $problems[] = __('Enter the living area of the flat first.');
        }

        if ($received->lt($earliestRequest)) {
            $problems[] = __('You can ask for more rent from :date on, one year after the last increase.', ['date' => $earliestRequest->format('d.m.Y')]);
        }

        if ($max !== null && $max <= $current['cold'] + 0.004) {
            $problems[] = $localTotal <= $capped ? __('The rent already reaches the local comparative rent.') : __('The cap within three years is already used up.');
        }

        if (($input['reason'] ?? '') === 'comparables') {
            $notes[] = __('Name three flats with address, floor and rent per m², so that the tenant can find them.');
        }

        if ($percent === self::CAP) {
            $notes[] = __('Check whether your state has set the lower cap of :percent % for the town. You can switch it on under “Flats”.', ['percent' => self::CAP_TIGHT]);
        }

        $wanted = (float) ($input['cold_rent'] ?? 0);
        $new = $max === null ? null : ($wanted > 0 ? min($wanted, $max) : $max);

        if ($max !== null && $wanted > $max + 0.004) {
            $notes[] = __('Your wish is above the limit, so the highest possible rent is used.');
        }

        if ($new !== null && $problems === [] && $new <= $current['cold'] + 0.004) {
            $problems[] = __('The new rent has to be higher than the old one.');
        }

        return [
            'old' => $current['cold'], 'new' => $new, 'max' => $max, 'old_advance' => $current['advance'], 'new_advance' => $current['advance'],
            'effective_on' => $effective, 'consent_until' => $consentUntil, 'lawsuit_until' => $consentUntil->copy()->addDay()->addMonths(3)->subDay(),
            'problems' => $problems, 'notes' => $notes,
            'steps' => $local > 0 && $area ? [
                ['label' => __('Local comparative rent (:area m² × :price)', ['area' => self::decimal($area), 'price' => self::euro($local)]), 'value' => self::euro($localTotal)],
                ['label' => __('Rent three years before'), 'value' => self::euro($base)],
                ['label' => __('Cap: at most :percent % more within three years', ['percent' => $percent]).($modernised > 0 ? ' + '.__('modernisation').' '.self::euro($modernised) : ''), 'value' => self::euro($capped)],
            ] : [],
            'details' => ['local_rent' => $local ?: null, 'area' => $area, 'cap' => $percent, 'base' => $base, 'capped' => $capped, 'reason' => $input['reason'] ?? null, 'reason_text' => trim((string) ($input['reason_text'] ?? '')) ?: null],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{old: float, new: ?float, max: ?float, old_advance: float, new_advance: float, effective_on: Carbon, consent_until: ?Carbon, lawsuit_until: ?Carbon, problems: list<string>, notes: list<string>, steps: list<array{label: string, value: string}>, details: array<string, mixed>}
     */
    private static function modernisation(RealEstateTenant $tenant, array $input, Carbon $received): array
    {
        $problems = [];
        $notes = [__('Leave out what would have been repaired anyway, and check whether the increase is a hardship for the tenant (§ 559 Abs. 4 BGB).')];
        $area = self::area($tenant);
        $announced = (bool) ($input['announced'] ?? true);
        $simplified = (bool) ($input['simplified'] ?? false);
        $effective = $received->copy()->startOfMonth()->addMonths($announced ? 3 : 9);
        $current = $tenant->rentOn($effective->copy()->subDay());
        $houseArea = (float) ($tenant->realEstate->living_area ?: $tenant->realEstate->units()->where('kind', '!=', RealEstateUnit::PARKING)->sum('area'));
        $share = ($input['whole_house'] ?? false) && $area && $houseArea > $area ? $area / $houseArea : 1.0;
        $costs = round((float) ($input['costs'] ?? 0) * $share, 2);
        $subsidies = round((float) ($input['subsidies'] ?? 0) * $share, 2);
        $claimed = max(0.0, round($costs - $subsidies, 2));
        $earlier = $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)->where('kind', RealEstateRentChange::MODERNISATION);
        $recent = $earlier->filter(fn (RealEstateRentChange $change) => ($change->declared_on ?? $change->effective_on)->gt($received->copy()->subYears(5)));

        if ($recent->contains(fn (RealEstateRentChange $change) => (bool) ($change->details['simplified'] ?? false))) {
            $problems[] = __('After a simplified increase no other one after a modernisation is possible for five years (§ 559c BGB).');
        }

        if ($simplified) {
            $maintenance = round($claimed * self::SIMPLIFIED_DEDUCTION / 100, 2);

            if ($claimed + (float) $recent->sum(fn (RealEstateRentChange $change) => (float) ($change->details['claimed'] ?? 0)) > self::SIMPLIFIED_LIMIT) {
                $problems[] = __('The simplified procedure is only possible up to :amount of costs per flat within five years.', ['amount' => self::euro(self::SIMPLIFIED_LIMIT)]);
            }
        } else {
            $maintenance = round((float) ($input['maintenance'] ?? 0) * $share, 2);
        }

        if ($tenant->rent_adjustment === 'graduated') {
            $problems[] = __('With a graduated rent this increase is not possible (§ 557a BGB).');
        } elseif ($tenant->rent_adjustment === 'index') {
            $notes[] = __('With an index rent this is only allowed if you had to do the work for reasons beyond your control (§ 557b BGB).');
        }

        if (! $area) {
            $problems[] = __('Enter the living area of the flat first.');
        }

        $eligible = max(0.0, round($claimed - $maintenance, 2));
        $byCosts = round($eligible * self::MODERNISATION_RATE / 100 / 12, 2);
        $perArea = $area && $current['cold'] / $area < self::LOW_RENT ? self::MODERNISATION_CAP_LOW : self::MODERNISATION_CAP;
        $used = (float) $earlier->filter(fn (RealEstateRentChange $change) => $change->effective_on->gt($effective->copy()->subYears(6)))->sum(fn (RealEstateRentChange $change) => $change->increase());
        $limit = $area ? max(0.0, round($area * $perArea - $used, 2)) : 0.0;
        $increase = min($byCosts, $limit);

        if ($costs > 0 && $area && $increase <= 0) {
            $problems[] = $byCosts <= 0 ? __('Nothing is left of the costs after the deductions.') : __('The limit within six years is already used up.');
        }

        if (! $announced) {
            $notes[] = __('Without a proper announcement the increase starts six months later.');
        }

        $max = $costs > 0 && $area ? round($current['cold'] + $increase, 2) : null;
        $wanted = (float) ($input['cold_rent'] ?? 0);

        return [
            'old' => $current['cold'], 'new' => $max === null ? null : ($wanted > $current['cold'] ? min($wanted, $max) : $max), 'max' => $max, 'old_advance' => $current['advance'], 'new_advance' => $current['advance'],
            'effective_on' => $effective, 'consent_until' => null, 'lawsuit_until' => null, 'problems' => $problems, 'notes' => $notes,
            'steps' => $costs > 0 && $area ? array_values(array_filter([
                ['label' => $share < 1 ? __('Costs for this flat (:area of :total m²)', ['area' => self::decimal($area), 'total' => self::decimal($houseArea)]) : __('Costs for this flat'), 'value' => self::euro($costs)],
                $subsidies > 0 ? ['label' => __('Less subsidies'), 'value' => '– '.self::euro($subsidies)] : null,
                $maintenance > 0 ? ['label' => $simplified ? __('Less :percent % for maintenance (simplified procedure)', ['percent' => self::SIMPLIFIED_DEDUCTION]) : __('Less maintenance'), 'value' => '– '.self::euro($maintenance)] : null,
                ['label' => __(':percent % of :amount a year, per month', ['percent' => self::MODERNISATION_RATE, 'amount' => self::euro($eligible)]), 'value' => self::euro($byCosts)],
                ['label' => __('Limit within six years: :price per m²', ['price' => self::euro($perArea)]), 'value' => self::euro($limit)],
            ])) : [],
            'details' => ['costs' => $costs, 'claimed' => $claimed, 'maintenance' => $maintenance, 'subsidies' => $subsidies, 'eligible' => $eligible, 'simplified' => $simplified, 'announced' => $announced, 'area' => $area, 'measure' => trim((string) ($input['measure'] ?? '')) ?: null],
        ];
    }

    /**
     * Steps of a graduated rent, agreements with the tenant and new advance payments: the rent is entered.
     *
     * @param  array<string, mixed>  $input
     * @return array{old: float, new: ?float, max: ?float, old_advance: float, new_advance: float, effective_on: Carbon, consent_until: ?Carbon, lawsuit_until: ?Carbon, problems: list<string>, notes: list<string>, steps: list<array{label: string, value: string}>, details: array<string, mixed>}
     */
    private static function agreed(RealEstateTenant $tenant, array $input, Carbon $received): array
    {
        $kind = $input['kind'];
        // A new advance payment applies from the start of the second month after the letter (§ 560 BGB).
        $effective = ($input['effective_on'] ?? '') ? Carbon::parse((string) $input['effective_on'])->startOfDay() : $received->copy()->startOfMonth()->addMonths($kind === RealEstateRentChange::ADVANCE ? 2 : 1);
        $current = $tenant->rentOn($effective->copy()->subDay());
        $problems = [];
        $notes = [];
        $cold = ($input['cold_rent'] ?? '') === '' || $input['cold_rent'] === null ? null : round((float) $input['cold_rent'], 2);
        $advance = ($input['advance'] ?? '') === '' || $input['advance'] === null ? null : round((float) $input['advance'], 2);

        if ($effective->lte($tenant->move_in_on)) {
            $problems[] = __('The change has to start after the move-in.');
        }

        if ($kind === RealEstateRentChange::GRADUATED) {
            $advance = null;
            $others = $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED)->where('kind', RealEstateRentChange::GRADUATED)->pluck('effective_on')->push($tenant->move_in_on);

            if ($tenant->rent_adjustment !== 'graduated') {
                $problems[] = __('Choose the graduated rent in the lease first.');
            }

            if ($others->contains(fn (Carbon $date) => $effective->gt($date->copy()->subYear()) && $effective->lt($date->copy()->addYear()))) {
                $problems[] = __('There has to be at least one year between two steps (§ 557a BGB).');
            }

            if ($cold !== null && $cold <= $current['cold']) {
                $problems[] = __('The new rent has to be higher than the old one.');
            }

            $notes[] = __('Steps only count if they are in the signed lease.');
        }

        if ($kind === RealEstateRentChange::AGREEMENT) {
            $notes[] = __('Have the tenant confirm the agreement in writing.');
        }

        if ($kind === RealEstateRentChange::ADVANCE) {
            $cold = $current['cold'];

            if ($advance === null) {
                $cold = null;
            }

            $notes[] = __('A new advance payment is possible after a utility statement and has to fit its result (§ 560 BGB).');
        } elseif ($cold === null && $advance !== null) {
            $cold = $current['cold'];
        }

        if ($cold !== null && $cold === $current['cold'] && ($advance ?? $current['advance']) === $current['advance']) {
            $problems[] = __('Nothing changes with these numbers.');
        }

        return [
            'old' => $current['cold'], 'new' => $cold, 'max' => null, 'old_advance' => $current['advance'], 'new_advance' => $advance ?? $current['advance'],
            'effective_on' => $effective, 'consent_until' => null, 'lawsuit_until' => null, 'problems' => $problems, 'notes' => $notes, 'steps' => [], 'details' => [],
        ];
    }

    /**
     * The day the rent rose last, apart from modernisation and utilities; the move-in without any.
     */
    public static function lastIncreaseOn(RealEstateTenant $tenant): Carbon
    {
        $changes = $tenant->rentChanges->where('status', RealEstateRentChange::ACCEPTED);
        $last = $changes->reject(fn (RealEstateRentChange $change) => in_array($change->kind, [RealEstateRentChange::MODERNISATION, RealEstateRentChange::ADVANCE], true))
            ->filter(fn (RealEstateRentChange $change) => $change->changesColdRent())->last()?->effective_on;

        // Entered before there was a history.
        return ($last ?? ($changes->isEmpty() ? $tenant->last_rent_change_on : null) ?? $tenant->move_in_on)->copy();
    }

    private static function area(RealEstateTenant $tenant): ?float
    {
        return ($tenant->area ?: $tenant->rentedUnit?->area) ?: null;
    }

    private static function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private static function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
