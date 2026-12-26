<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Models\RealEstateCost;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTaxYear;
use App\Support\Finance\AmountInput;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where each line of Anlage V comes from: the calculation and the single amounts, and next to it the
 * figure another tax program shows.
 */
class AnnexVDetails
{
    /** Differences up to this many euros come from rounding. */
    private const TOLERANCE = 1.0;

    /**
     * The filled lines with their steps and items; items are before the let share.
     *
     * @param  array<string, mixed>  $rental  the "rental" part of {@see RealEstateTax::forYear()}
     * @return list<array{key: string, label: string, line: string, type: string, value: float, steps: list<string>, items: list<array{label: string, date: ?string, amount: float}>, other: ?float, difference: ?float}>
     */
    public static function of(RealEstate $realEstate, int $year, array $rental): array
    {
        $compared = self::compared($realEstate, $year);
        $classified = RealEstateTax::classify($realEstate, RealEstateTax::buildingCost($realEstate));
        $rows = [];

        foreach (AnnexV::filled($realEstate, $year, $rental) as $row) {
            [$steps, $items] = self::origin($realEstate, $year, $row['key'], $rental, $classified);
            $other = $compared[$row['key']] ?? null;
            $rows[] = ['key' => $row['key'], 'label' => $row['label'], 'line' => $row['line'], 'type' => $row['type'], 'value' => $row['value'], 'steps' => $steps, 'items' => $items, 'other' => $other, 'difference' => $other === null ? null : round($row['value'] - $other, 2)];
        }

        return $rows;
    }

    public static function differs(?float $difference): bool
    {
        return $difference !== null && abs($difference) > self::TOLERANCE;
    }

    /**
     * @param  array<string, mixed>  $rental
     * @param  array<string, mixed>  $classified  {@see RealEstateTax::classify()}
     * @return array{0: list<string>, 1: list<array{label: string, date: ?string, amount: float}>}
     */
    private static function origin(RealEstate $realEstate, int $year, string $key, array $rental, array $classified): array
    {
        $share = $rental['cost_share'] < 100 ? [__(':percent % of it belong to the letting', ['percent' => self::number($rental['cost_share'])])] : [];
        $invoices = fn (Collection $found): array => array_values($found->sortBy('paid_on')->map(fn (RealEstateInvoice $invoice): array => self::item((string) $invoice->vendor, $invoice->paid_on, $invoice->amount))->all());

        return match (true) {
            in_array($key, ['rent', 'utilities', 'garages'], true) => [$key === 'garages' && ($own = $rental['entries']['garages'] ?? 0) > 0 ? [__('Entered by you: :amount', ['amount' => self::euro($own)])] : [], self::rents($realEstate, $year, $key)],
            $key === 'afa' => [[...self::building($realEstate, $year, $rental), ...$share], array_values($classified['capitalized_invoices']->filter(fn (RealEstateInvoice $invoice): bool => $invoice->workDate()->year <= $year)->map(fn (RealEstateInvoice $invoice): array => self::item((string) $invoice->vendor, $invoice->workDate(), $invoice->amount))->all())],
            $key === 'afa_special' => [[__(':rate % of :base', ['rate' => 5, 'base' => self::euro((float) $realEstate->special_depreciation_base)]), ...$share], []],
            $key === 'afa_monument' => [$share, self::assets($realEstate, $year, RealEstateAsset::MONUMENT)],
            $key === 'afa_items' => [[], self::assets($realEstate, $year, RealEstateAsset::ITEM)],
            $key === 'interest' => [$share, self::interest($realEstate, $year)],
            $key === 'maintenance' => [$share, $invoices($classified['maintenance']->filter(fn (RealEstateInvoice $invoice): bool => $invoice->paid_on?->year === $year && ! RealEstateTax::isSpread($invoice)))],
            str_starts_with($key, 'spread_') => [$share, self::spread($classified['maintenance'], $year, $key)],
            $key === 'shared' || $key === 'unshared' => [$share, self::costs($realEstate, $year, $key === 'shared')],
            $key === 'other' => [array_values(array_filter([($km = $rental['entries']['trips_km'] ?? 0) > 0 ? __(':km km × 0.30 € = :amount', ['km' => self::number($km), 'amount' => self::euro($km * TaxEntries::KM_RATE)]) : null, ($other = $rental['entries']['other'] ?? 0) > 0 ? __('Entered by you: :amount', ['amount' => self::euro($other)]) : null])), []],
            default => [[__('Entered by you under “Further figures”')], []],
        };
    }

    // ── Single amounts ───────────────────────────────────────────────────

    /**
     * @return list<array{label: string, date: ?string, amount: float}>
     */
    private static function rents(RealEstate $realEstate, int $year, string $key): array
    {
        $items = [];

        foreach ($realEstate->tenants()->with('rentChanges')->get() as $tenant) {
            $sum = 0.0;

            foreach (RealEstateRentPayment::where('tenant_id', $tenant->id)->whereBetween('paid_on', [$year.'-01-01', $year.'-12-31'])->get() as $payment) {
                $rent = $tenant->rentOn($payment->month);
                $total = $rent['cold'] + $rent['advance'];
                $garage = min((float) $tenant->garage_rent, $rent['cold']);
                $part = match ($key) {
                    'utilities' => $rent['advance'],
                    'garages' => $garage,
                    default => $rent['cold'] - $garage,
                };
                $sum += $total > 0 ? $payment->amount * $part / $total : ($key === 'rent' ? $payment->amount : 0.0);
            }

            if ($sum >= 0.005) {
                $items[] = self::item($tenant->name.($tenant->unit ? ' · '.$tenant->unit : ''), null, $sum);
            }
        }

        return $items === [] && $key === 'rent' ? [self::item(__('Planned monthly rent of the property'), null, (float) $realEstate->monthly_rent)] : $items;
    }

    /**
     * @param  array<string, mixed>  $rental
     * @return list<string>
     */
    private static function building(RealEstate $realEstate, int $year, array $rental): array
    {
        $case = TaxCase::of($realEstate);
        $months = $case->monthsIn($year);
        $rate = BuildingDepreciation::rate($realEstate);
        $purchase = RealEstatePlan::purchase($realEstate);
        $base = $case->isFree()
            ? __('Value of the building taken over: :amount', ['amount' => self::euro((float) $case->building())])
            : __(':price price + :closing closing costs, of it :share % building = :building', ['price' => self::euro($purchase['price']), 'closing' => self::euro($purchase['closing']), 'share' => self::number(100 - $realEstate->land_share), 'building' => self::euro(RealEstateTax::buildingCost($realEstate))]);
        $steps = [$base];

        if (abs($rental['depreciation_base'] - RealEstateTax::buildingCost($realEstate)) >= 0.01) {
            $steps[] = __('with later work on the building: :amount', ['amount' => self::euro($rental['depreciation_base'])]);
        }

        $steps[] = $realEstate->depreciation_method === 'degressive' ? __(':rate % of what is left', ['rate' => self::number($rate)]) : __('× :rate %', ['rate' => self::number($rate)]).($months < 12 ? ' '.__('× :months of 12 months', ['months' => $months]) : '');

        if ($case->written() > 0) {
            $steps[] = __('Already depreciated before you: :amount', ['amount' => self::euro($case->written())]);
        }

        return $steps;
    }

    /**
     * @return list<array{label: string, date: ?string, amount: float}>
     */
    private static function assets(RealEstate $realEstate, int $year, string $kind): array
    {
        return array_values($realEstate->assets->where('kind', $kind)->map(fn (RealEstateAsset $asset): array => self::item($asset->label, $asset->acquired_on, $asset->depreciationIn($year)))->filter(fn (array $item): bool => $item['amount'] > 0)->all());
    }

    /**
     * @return list<array{label: string, date: ?string, amount: float}>
     */
    private static function interest(RealEstate $realEstate, int $year): array
    {
        $until = TaxCase::of($realEstate)->lastDayIn($year);
        $items = [];

        foreach ($realEstate->loans as $loan) {
            /** @var RealEstateLoan $loan */
            $items[] = self::item((string) ($loan->lender ?: __('Loan')), null, $loan->interestIn($year, $until));
            $items[] = self::item(__('Disagio :lender', ['lender' => (string) $loan->lender]), $loan->startsOn(), $loan->disagioIn($year));
        }

        return array_values(array_filter($items, fn (array $item): bool => $item['amount'] > 0));
    }

    /**
     * @param  Collection<int, RealEstateInvoice>  $maintenance
     * @return list<array{label: string, date: ?string, amount: float}>
     */
    private static function spread(Collection $maintenance, int $year, string $key): array
    {
        $ago = $key === 'spread_total' ? 0 : (int) substr($key, 7);
        $found = $maintenance->filter(fn (RealEstateInvoice $invoice): bool => RealEstateTax::isSpread($invoice) && $invoice->paid_on?->year === $year - $ago && $ago < min(5, (int) $invoice->spread_years));

        return array_values($found->map(fn (RealEstateInvoice $invoice): array => self::item((string) $invoice->vendor, $invoice->paid_on, $key === 'spread_total' ? $invoice->amount : $invoice->amount / (int) $invoice->spread_years))->all());
    }

    /**
     * @return list<array{label: string, date: ?string, amount: float}>
     */
    private static function costs(RealEstate $realEstate, int $year, bool $recoverable): array
    {
        $until = TaxCase::of($realEstate)->lastDayIn($year);

        if ($realEstate->costs->isEmpty()) {
            return [self::item(__('Monthly costs of the property'), null, (float) $realEstate->monthly_costs)];
        }

        if ($until === null) {
            return [];
        }

        return array_values($realEstate->costs->map(fn (RealEstateCost $cost): array => self::item((string) $cost->label, null, $cost->amount * count(array_filter(
            RunningCosts::dueMonths($realEstate, $cost, Carbon::create($year, 1, 1), $until),
            fn (Carbon $month): bool => $cost->isRecoverableOn($month->copy()->endOfMonth()) === $recoverable,
        ))))->filter(fn (array $item): bool => $item['amount'] > 0)->all());
    }

    /**
     * @return array{label: string, date: ?string, amount: float}
     */
    private static function item(string $label, ?Carbon $date, float $amount): array
    {
        return ['label' => $label, 'date' => $date?->toDateString(), 'amount' => round($amount, 2)];
    }

    private static function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }

    // ── Another program ──────────────────────────────────────────────────

    /**
     * @return array<string, float>
     */
    private static function compared(RealEstate $realEstate, int $year): array
    {
        $realEstate->loadMissing('taxYears');

        return $realEstate->taxYears->firstWhere('year', $year)->compared ?? [];
    }

    /**
     * Notes the figure of another program for a line; empty removes it. False: no usable number.
     */
    public static function compare(RealEstate $realEstate, int $year, string $key, string $value): bool
    {
        abort_unless(array_key_exists($key, AnnexV::lines($year)) && $year >= 2000 && $year <= 2100, 404);
        $value = trim(str_replace(['€', '%', ' '], '', $value));
        $compared = self::compared($realEstate, $year);

        if ($value === '') {
            unset($compared[$key]);
        } else {
            $negative = str_starts_with($value, '-');
            $number = AmountInput::normalise(ltrim($value, '-'));

            if (! is_numeric($number) || (float) $number > 1000000000) {
                return false;
            }

            $compared[$key] = round((float) $number * ($negative ? -1 : 1), 2);
        }

        RealEstateTaxYear::updateOrCreate(['real_estate_id' => $realEstate->id, 'year' => $year], ['compared' => $compared ?: null]);
        $realEstate->unsetRelation('taxYears');

        return true;
    }
}
