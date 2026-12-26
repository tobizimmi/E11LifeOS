<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateTenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * How the running year will end for the tax: what has come in plus what the leases still bring. For one
 * property, and for all of them against the prepayments of the tax office.
 */
class EstateTaxYear
{
    /** Below this difference a letter to the tax office is not worth it. */
    private const WORTH_IT = 200;

    /**
     * Null when nothing is let.
     *
     * @return array{year: int, received: float, expected: float, result_now: float, result: float, effect: float, spend: float, per_thousand: float}|null
     */
    public static function forecast(RealEstate $realEstate, ?int $year = null): ?array
    {
        $year ??= (int) now()->year;
        $rental = RealEstateTax::forYear($realEstate, $year)['rental'];

        if ($rental === null) {
            return null;
        }

        $received = RentalAccounting::receivedIn($realEstate, $year);
        // Without any payment the planned rents of the whole year are counted already.
        $expected = $received > 0 && $year === (int) now()->year ? self::expected($realEstate, $year) : 0.0;
        $result = round($rental['result'] + $expected, 2);
        $rate = $realEstate->tax_rate / 100;

        return [
            'year' => $year, 'received' => $received > 0 ? $received : $rental['rent'], 'expected' => $expected, 'result_now' => $rental['result'], 'result' => $result, 'effect' => round(-$result * $rate, 2),
            // Costs that still fit in before the letting no longer adds to the tax.
            'spend' => round(max(0, $result), 2), 'per_thousand' => round(1000 * $rate, 2),
        ];
    }

    /**
     * What the leases still bring this year. Arrears of earlier months are left out.
     */
    private static function expected(RealEstate $realEstate, int $year): float
    {
        $until = TaxCase::of($realEstate)->lastDayIn($year);
        $sum = 0.0;

        foreach ($realEstate->tenants()->with(['rentChanges', 'payments'])->get() as $tenant) {
            /** @var RealEstateTenant $tenant */
            for ($month = today()->startOfMonth(); $until && $month->lte($until); $month->addMonth()) {
                $paid = (float) $tenant->payments->filter(fn ($payment): bool => $payment->month->isSameMonth($month))->sum('amount');
                $sum += max(0, $tenant->owedIn($month) - $paid);
            }
        }

        return round($sum, 2);
    }

    // ── All properties ───────────────────────────────────────────────────

    /**
     * @return array{year: int, rows: list<array{id: int, name: string, result: float, effect: float, counts: bool, filed: bool}>, total: float, effect: float, prepayment: ?array{assumed: float, expected: float, difference: float, tax: float, per_quarter: float, quarters: list<string>, advice: string}}
     */
    public static function all(User $user, int $householdId, int $year): array
    {
        $rows = [];
        $estates = RealEstateLink::properties($user, $householdId)->filter(fn (RealEstate $realEstate): bool => $realEstate->rentalShare() > 0 && ! in_array($realEstate->status, ['search', 'planning'], true));

        foreach ($estates as $realEstate) {
            $forecast = self::forecast($realEstate, $year);

            if ($forecast === null || ($forecast['result'] == 0.0 && TaxCase::of($realEstate)->monthsIn($year) === 0)) {
                continue;
            }

            $rows[] = [
                'id' => $realEstate->id, 'name' => $realEstate->name, 'result' => $forecast['result'], 'effect' => $forecast['effect'],
                // § 37 Abs. 3 EStG: a loss of the year of the purchase does not lower the prepayments.
                'counts' => $forecast['result'] >= 0 || $realEstate->purchase_date?->year !== $year,
                'filed' => $realEstate->taxYears->firstWhere('year', $year)?->filed !== null,
            ];
        }

        return [
            'year' => $year, 'rows' => $rows, 'total' => round((float) array_sum(array_column($rows, 'result')), 2), 'effect' => round((float) array_sum(array_column($rows, 'effect')), 2),
            'prepayment' => $year === (int) now()->year && $rows !== [] ? self::prepayment($user, $rows, (float) ($user->tax_rate ?: $estates->avg('tax_rate'))) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{assumed: float, expected: float, difference: float, tax: float, per_quarter: float, quarters: list<string>, advice: string}|null
     */
    private static function prepayment(User $user, array $rows, float $rate): ?array
    {
        $assumed = $user->estate_prepayment['income'] ?? null;

        if ($assumed === null) {
            return null;
        }

        $expected = round((float) array_sum(array_map(fn (array $row): float => $row['counts'] ? $row['result'] : 0.0, $rows)), 2);
        $tax = round(($expected - $assumed) * $rate / 100, 2);
        $quarters = array_values(array_filter(['03-10', '06-10', '09-10', '12-10'], fn (string $day): bool => Carbon::parse(now()->year.'-'.$day)->gte(today())));

        return [
            'assumed' => (float) $assumed, 'expected' => $expected, 'difference' => round($expected - $assumed, 2), 'tax' => $tax, 'per_quarter' => $quarters === [] ? 0.0 : round(abs($tax) / count($quarters), 2),
            'quarters' => array_map(fn (string $day): string => now()->year.'-'.$day, $quarters),
            'advice' => match (true) {
                abs($tax) < self::WORTH_IT => 'fits',
                $tax < 0 => 'lower',
                default => 'reserve',
            },
        ];
    }

    public static function savePrepayment(User $user, ?float $income): void
    {
        $user->update(['estate_prepayment' => $income === null ? null : ['income' => round($income, 2)]]);
    }
}
