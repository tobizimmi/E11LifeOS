<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateTenant;
use Illuminate\Support\Carbon;

/**
 * Money coming in and going out for a property in the next twelve months. Advance payments of the
 * tenants and the costs they pay for are left out: they cancel each other out.
 */
class LiquidityPlan
{
    public const MONTHS = 12;

    /** @var array<string, list<array{label: string, amount: float, kind: string}>> */
    private array $items = [];

    /** @var list<array{label: string, amount: float, kind: string}> */
    private array $undated = [];

    private Carbon $from;

    private Carbon $until;

    private function __construct(private readonly RealEstate $realEstate)
    {
        $this->from = today()->startOfMonth();
        $this->until = $this->from->copy()->addMonths(self::MONTHS)->subDay();
    }

    /**
     * @return array{funds: ?float, months: list<array{month: Carbon, in: float, out: float, net: float, balance: float, items: list<array{label: string, amount: float, kind: string}>}>, in: float, out: float, lowest: ?array{month: Carbon, balance: float}, undated: list<array{label: string, amount: float, kind: string}>}
     */
    public static function for(RealEstate $realEstate): array
    {
        $realEstate->loadMissing(['loans', 'costs', 'budgetItems.invoices', 'invoices', 'subsidies', 'draws', 'tenants.rentChanges', 'tenants.payments']);
        $plan = new self($realEstate);
        $plan->purchase();
        $plan->rents();
        $plan->loans();
        $plan->trades();
        $plan->invoices();
        $plan->runningCosts();
        $plan->grants();

        return $plan->result();
    }

    private function add(?Carbon $day, string $label, float $amount, string $kind): void
    {
        $amount = round($amount, 2);

        if (abs($amount) < 0.01) {
            return;
        }

        if ($day === null) {
            $this->undated[] = ['label' => $label, 'amount' => $amount, 'kind' => $kind];

            return;
        }

        // What should have happened by now is still to come.
        $day = $day->max($this->from);

        if ($day->lte($this->until)) {
            $this->items[$day->format('Y-m')][] = ['label' => $label, 'amount' => $amount, 'kind' => $kind];
        }
    }

    private function purchase(): void
    {
        $day = $this->realEstate->purchase_date;

        if ($day?->isFuture() && $this->realEstate->purchase_price > 0) {
            $purchase = RealEstatePlan::purchase($this->realEstate);
            $this->add($day, __('Purchase price'), -$purchase['price'], 'purchase');
            $this->add($day, __('Closing costs'), -$purchase['closing'], 'purchase');
        }
    }

    private function rents(): void
    {
        if ($this->realEstate->rentalShare() === 0) {
            return;
        }

        $tenants = $this->realEstate->tenants;

        for ($month = $this->from->copy(); $month->lte($this->until); $month->addMonth()) {
            foreach ($tenants->filter(fn (RealEstateTenant $tenant) => $tenant->livesInMonth($month)) as $tenant) {
                $paid = $month->eq($this->from) && $tenant->payments->contains(fn ($payment) => $payment->month->isSameMonth($month));
                $this->add($paid ? null : $month, __('Rent: :tenant', ['tenant' => $tenant->name]), $paid ? 0.0 : $tenant->rentOn($month)['cold'], 'rent');
            }

            if ($tenants->isEmpty() && $month->gt(today()) && $this->realEstate->purchase_date?->lte($month)) {
                $this->add($month, __('Planned rent'), (float) $this->realEstate->monthly_rent, 'rent');
            }
        }
    }

    private function loans(): void
    {
        $draws = $this->realEstate->draws->where('source', 'loan');

        foreach ($draws as $draw) {
            $this->add($draw->planned_on ? Carbon::parse($draw->planned_on) : null, __('Loan draw: :label', ['label' => $draw->label]), max(0, $draw->planned_amount - $draw->actual_amount), 'loan');
        }

        foreach ($this->realEstate->loans as $loan) {
            $start = $loan->startsOn();

            if ($start === null) {
                continue;
            }

            if ($start->isFuture() && $draws->where('loan_id', $loan->id)->isEmpty()) {
                $this->add($start, __('Loan paid out: :lender', ['lender' => $loan->lender]), $loan->amount, 'loan');
            }

            foreach ($loan->plan()->rows as $row) {
                // Paid by the end of its month; what is behind us is no longer to come.
                if ($row['until']->lte(today()) || $row['month']->gt($this->until)) {
                    continue;
                }

                $this->add($row['month'], __('Instalment: :lender', ['lender' => $loan->lender]), -$row['payment'], 'instalment');
                $this->add($row['month'], __('Extra repayment: :lender', ['lender' => $loan->lender]), -$row['extra'], 'extra');
            }
        }
    }

    /**
     * What a trade will still cost, spread over its remaining time.
     */
    private function trades(): void
    {
        foreach ($this->realEstate->budgetItems->where('status', '!=', 'done') as $item) {
            $open = round($item->planned_amount - (float) $item->invoices->sum('amount'), 2);

            if ($open <= 0) {
                continue;
            }

            if ($item->start_on === null && $item->end_on === null) {
                $this->add(null, $item->title, -$open, 'trade');

                continue;
            }

            $first = Carbon::parse($item->start_on ?? $item->end_on)->startOfMonth()->max($this->from);
            $last = Carbon::parse($item->end_on ?? $item->start_on)->startOfMonth()->max($first);
            $count = (int) $first->diffInMonths($last) + 1;

            for ($number = 0; $number < $count; $number++) {
                $this->add($first->copy()->addMonths($number), $item->title, -$open / $count, 'trade');
            }
        }
    }

    private function invoices(): void
    {
        foreach ($this->realEstate->invoices->reject(fn (RealEstateInvoice $invoice) => $invoice->isPaid()) as $invoice) {
            $this->add($invoice->due_on ? Carbon::parse($invoice->due_on) : $this->from, __('Invoice: :vendor', ['vendor' => $invoice->vendor]), -$invoice->amount, 'invoice');
        }
    }

    private function runningCosts(): void
    {
        $next = $this->from->copy()->addMonth();

        if ($this->realEstate->costs->isEmpty()) {
            for ($month = $next; $month->lte($this->until); $month->addMonth()) {
                $this->add($month, __('Running costs'), $this->realEstate->purchase_date?->lte($month) ? -(float) $this->realEstate->monthly_costs : 0.0, 'cost');
            }

            return;
        }

        foreach ($this->realEstate->costs as $cost) {
            foreach (RunningCosts::dueMonths($this->realEstate, $cost, $next, $this->until) as $month) {
                $this->add($month, $cost->label, $cost->isRecoverableOn($month->copy()->endOfMonth()) ? 0.0 : -$cost->amount, 'cost');
            }
        }
    }

    /**
     * Granted, but nobody knows the day it arrives.
     */
    private function grants(): void
    {
        foreach ($this->realEstate->subsidies->where('kind', 'grant')->where('status', 'approved') as $subsidy) {
            $this->add(null, __('Subsidy: :title', ['title' => $subsidy->title]), $subsidy->amount, 'grant');
        }
    }

    /**
     * @return array{funds: ?float, months: list<array{month: Carbon, in: float, out: float, net: float, balance: float, items: list<array{label: string, amount: float, kind: string}>}>, in: float, out: float, lowest: ?array{month: Carbon, balance: float}, undated: list<array{label: string, amount: float, kind: string}>}
     */
    private function result(): array
    {
        $balance = (float) $this->realEstate->liquid_funds;
        $months = [];
        $lowest = null;

        for ($month = $this->from->copy(); $month->lte($this->until); $month->addMonth()) {
            $items = collect($this->items[$month->format('Y-m')] ?? [])->sortBy(fn (array $item) => -abs($item['amount']))->values()->all();
            $in = round((float) collect($items)->where('amount', '>', 0)->sum('amount'), 2);
            $out = round(-(float) collect($items)->where('amount', '<', 0)->sum('amount'), 2);
            $balance = round($balance + $in - $out, 2);
            $months[] = ['month' => $month->copy(), 'in' => $in, 'out' => $out, 'net' => round($in - $out, 2), 'balance' => $balance, 'items' => $items];

            if ($lowest === null || $balance < $lowest['balance']) {
                $lowest = ['month' => $month->copy(), 'balance' => $balance];
            }
        }

        return [
            'funds' => $this->realEstate->liquid_funds,
            'months' => $months,
            'in' => round(array_sum(array_column($months, 'in')), 2),
            'out' => round(array_sum(array_column($months, 'out')), 2),
            'lowest' => $lowest,
            'undated' => $this->undated,
        ];
    }
}
