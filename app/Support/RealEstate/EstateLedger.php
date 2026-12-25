<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateDraw;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateLoan;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * The account of a property: every movement of money of a year in one list. Rent, invoices and grants
 * are real payments; running costs and loan instalments come from the plan, until today.
 */
class EstateLedger
{
    /** What belongs to the letting; the rest is buying, building and funding. */
    public const OPERATING = ['rent', 'running', 'upkeep', 'loan'];

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            'rent' => __('Rent'), 'running' => __('Running costs'), 'upkeep' => __('Repairs and maintenance'), 'loan' => __('Loan instalments'),
            'building' => __('Renovation and purchases'), 'purchase' => __('Purchase'), 'funding' => __('Loans and grants paid out'),
        ];
    }

    /**
     * @return array{rows: list<array{date: string, kind: string, label: string, amount: float, planned: bool}>, income: float, expenses: float, balance: float, operating: float, months: list<array{month: int, income: float, expenses: float, balance: float}>}
     */
    public static function for(RealEstate $realEstate, int $year): array
    {
        $realEstate->loadMissing(['invoices.budgetItem', 'invoices.maintenance', 'costs', 'loans.extras', 'loans.corrections', 'subsidies']);
        $rows = array_values(array_filter([
            ...self::rents($realEstate), ...self::invoices($realEstate), ...self::running($realEstate, $year), ...self::loans($realEstate), ...self::purchase($realEstate),
        ], fn (array $row): bool => abs($row['amount']) >= 0.005 && str_starts_with($row['date'], $year.'-') && $row['date'] <= today()->toDateString()));
        usort($rows, fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        $sum = fn (array $rows, int $sign): float => round(array_sum(array_map(fn (array $row): float => $row['amount'] * $sign > 0 ? $row['amount'] : 0.0, $rows)), 2);
        $months = [];

        for ($month = 1; $month <= 12; $month++) {
            $of = array_filter($rows, fn (array $row): bool => (int) substr($row['date'], 5, 2) === $month);
            $months[] = ['month' => $month, 'income' => $sum($of, 1), 'expenses' => $sum($of, -1), 'balance' => round($sum($of, 1) + $sum($of, -1), 2)];
        }

        return [
            'rows' => $rows, 'income' => $sum($rows, 1), 'expenses' => $sum($rows, -1), 'balance' => round($sum($rows, 1) + $sum($rows, -1), 2),
            'operating' => round(array_sum(array_map(fn (array $row): float => in_array($row['kind'], self::OPERATING, true) ? $row['amount'] : 0.0, $rows)), 2),
            'months' => $months,
        ];
    }

    /**
     * What was planned in the purchase details and what has happened this year so far; null without a planned rent.
     *
     * @return array{months: int, rows: list<array{label: string, plan: float, actual: float, difference: float}>}|null
     */
    public static function planned(RealEstate $realEstate, int $year): ?array
    {
        $from = Carbon::create($year, 1, 1)->max($realEstate->purchase_date?->copy()->startOfMonth() ?? Carbon::create($year, 1, 1));
        $until = Carbon::create($year, 12, 1)->min(today()->startOfMonth());

        if ($realEstate->rentalShare() === 0 || (float) $realEstate->monthly_rent <= 0 || $from->gt($until)) {
            return null;
        }

        $months = (int) $from->diffInMonths($until) + 1;
        $rows = collect(self::for($realEstate, $year)['rows']);
        $received = (float) $rows->where('kind', 'rent')->sum('amount');
        // Costs the tenants pay back are no costs of the owner; their advance payments are no rent.
        $paidBack = RunningCosts::paidBetween($realEstate, $from, $until->copy()->endOfMonth())['recoverable'];
        $plan = ['rent' => $realEstate->monthly_rent * $months, 'costs' => -(float) $realEstate->monthly_costs * $months, 'loan' => -(float) $realEstate->loans->sum(fn (RealEstateLoan $loan): float => $loan->monthlyRate() * self::monthsRunning($loan, $from, $until))];
        $actual = ['rent' => $received - AnnexV::utilities($realEstate, $year), 'costs' => (float) $rows->whereIn('kind', ['running', 'upkeep'])->sum('amount') + $paidBack, 'loan' => (float) $rows->where('kind', 'loan')->sum('amount')];
        $labels = ['rent' => __('Cold rent'), 'costs' => __('Costs you bear, with repairs'), 'loan' => __('Loan instalments')];
        $result = array_map(fn (string $key): array => ['label' => $labels[$key], 'plan' => round($plan[$key], 2), 'actual' => round($actual[$key], 2), 'difference' => round($actual[$key] - $plan[$key], 2)], array_keys($labels));
        $result[] = ['label' => __('Left before tax'), 'plan' => round(array_sum($plan), 2), 'actual' => round(array_sum($actual), 2), 'difference' => round(array_sum($actual) - array_sum($plan), 2)];

        return ['months' => $months, 'rows' => $result];
    }

    /**
     * Months between the first and the last one (inclusive) in which a loan is running; its last instalment
     * counts at the end of the month.
     */
    private static function monthsRunning(RealEstateLoan $loan, Carbon $from, Carbon $until): int
    {
        $start = $loan->startsOn()?->copy()->startOfMonth()->max($from);
        $end = $until->isSameMonth(today()) && ! today()->isSameDay(today()->endOfMonth()) ? $until->copy()->subMonth() : $until;

        return $start === null || $start->gt($end) ? 0 : (int) $start->diffInMonths($end) + 1;
    }

    /**
     * Semicolon CSV (Excel, German numbers).
     */
    public static function csv(RealEstate $realEstate, int $year): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\u{FEFF}");
        fputcsv($out, [__('Date'), __('Kind'), __('Description'), __('Amount (€)'), __('Source')], ';', '"', '');
        $kinds = self::kinds();

        foreach (array_reverse(self::for($realEstate, $year)['rows']) as $row) {
            fputcsv($out, [Carbon::parse($row['date'])->format('d.m.Y'), $kinds[$row['kind']], self::safe($row['label']), number_format($row['amount'], 2, ',', ''), $row['planned'] ? __('from the plan') : __('Payment')], ';', '"', '');
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Excel would run a text that starts like a formula.
     */
    public static function safe(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }

    // ── Movements ────────────────────────────────────────────────────────

    /**
     * @return list<array{date: string, kind: string, label: string, amount: float, planned: bool}>
     */
    private static function rents(RealEstate $realEstate): array
    {
        $names = $realEstate->tenants()->get()->keyBy('id');

        return array_values(RealEstateRentPayment::whereIn('tenant_id', $names->keys())->get()->map(function (RealEstateRentPayment $payment) use ($names): array {
            /** @var RealEstateTenant $tenant */
            $tenant = $names->get($payment->tenant_id);

            return self::row($payment->paid_on, 'rent', $tenant->name.', '.$payment->month->translatedFormat('F Y'), (float) $payment->amount);
        })->all());
    }

    /**
     * @return list<array{date: string, kind: string, label: string, amount: float, planned: bool}>
     */
    private static function invoices(RealEstate $realEstate): array
    {
        return array_values($realEstate->invoices->filter(fn (RealEstateInvoice $invoice): bool => $invoice->paid_on !== null)->map(fn (RealEstateInvoice $invoice): array => self::row(
            $invoice->paid_on,
            match (true) {
                $invoice->upkeep !== null || $invoice->tax_treatment === 'running' => 'upkeep',
                $invoice->budgetItem?->phase === 'purchase' => 'purchase',
                default => 'building',
            },
            trim($invoice->vendor.($invoice->budgetItem ? ', '.$invoice->budgetItem->title : '')), -$invoice->amount))->all());
    }

    /**
     * @return list<array{date: string, kind: string, label: string, amount: float, planned: bool}>
     */
    private static function running(RealEstate $realEstate, int $year): array
    {
        $rows = [];
        $from = Carbon::create($year, 1, 1);
        $until = Carbon::create($year, 12, 31)->min(today());

        if ($from->gt(today())) {
            return [];
        }

        foreach ($realEstate->costs as $cost) {
            foreach (RunningCosts::dueMonths($realEstate, $cost, $from, $until) as $month) {
                $day = $cost->starts_on ? min($cost->starts_on->day, $month->daysInMonth) : 1;
                $rows[] = self::row($month->copy()->day($day), 'running', $cost->label, -$cost->amount, true);
            }
        }

        // Without single costs the flat amount of the purchase details counts.
        if ($realEstate->costs->isEmpty() && $realEstate->monthly_costs > 0 && $realEstate->purchase_date) {
            for ($month = $from->copy()->max($realEstate->purchase_date->copy()->startOfMonth()); $month->lte($until); $month->addMonth()) {
                $rows[] = self::row($month->copy(), 'running', __('Costs that are not allocated'), -(float) $realEstate->monthly_costs, true);
            }
        }

        return $rows;
    }

    /**
     * @return list<array{date: string, kind: string, label: string, amount: float, planned: bool}>
     */
    private static function loans(RealEstate $realEstate): array
    {
        $rows = [];
        $draws = $realEstate->draws()->where('source', 'loan')->get()->groupBy('loan_id');

        foreach ($realEstate->loans->filter(fn ($loan): bool => $loan->startsOn() !== null) as $loan) {
            foreach ($loan->plan()->rows as $row) {
                $day = $row['month']->copy()->endOfMonth();
                $rows[] = self::row($day, 'loan', __('Instalment :lender', ['lender' => $loan->lender]), -$row['payment'], ! $row['corrected']);
                $rows[] = self::row($day, 'loan', __('Extra repayment :lender', ['lender' => $loan->lender]), -$row['extra']);
            }

            if ($draws->has($loan->id)) {
                foreach ($draws->get($loan->id)->whereNotNull('actual_on') as $draw) {
                    /** @var RealEstateDraw $draw */
                    $rows[] = self::row(Carbon::parse($draw->actual_on), 'funding', $draw->label ?: $loan->lender, $draw->actual_amount);
                }
            } else {
                $rows[] = self::row($loan->startsOn(), 'funding', __('Loan paid out: :lender', ['lender' => $loan->lender]), $loan->amount, true);
            }
        }

        foreach ($realEstate->subsidies->where('kind', 'grant')->whereNotNull('paid_on') as $subsidy) {
            $rows[] = self::row(Carbon::parse($subsidy->paid_on), 'funding', $subsidy->title, $subsidy->amount);
        }

        return $rows;
    }

    /**
     * @return list<array{date: string, kind: string, label: string, amount: float, planned: bool}>
     */
    private static function purchase(RealEstate $realEstate): array
    {
        if (! $realEstate->purchase_date || (float) $realEstate->purchase_price <= 0) {
            return [];
        }

        $purchase = RealEstatePlan::purchase($realEstate);

        return [self::row($realEstate->purchase_date, 'purchase', __('Purchase price'), -$purchase['price']), self::row($realEstate->purchase_date, 'purchase', __('Closing costs'), -$purchase['closing'], true)];
    }

    /**
     * @return array{date: string, kind: string, label: string, amount: float, planned: bool}
     */
    private static function row(Carbon $date, string $kind, string $label, float $amount, bool $planned = false): array
    {
        return ['date' => $date->toDateString(), 'kind' => $kind, 'label' => $label, 'amount' => round($amount, 2), 'planned' => $planned];
    }
}
