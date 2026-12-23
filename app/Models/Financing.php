<?php

namespace App\Models;

use App\Models\Concerns\HasDocumentLinks;
use App\Support\Finance\LoanSchedule;
use Database\Factories\FinancingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A loan or leasing contract of a member (car loan, instalment loan, student loan, leasing …).
 * Loans on properties are kept with the property (RealEstateLoan).
 *
 * @property Carbon $starts_on
 * @property ?Carbon $balance_on
 * @property ?Carbon $cancel_by
 * @property ?Carbon $closed_on
 * @property ?list<array{date: string, amount: float}> $extra_payments
 */
#[Fillable([
    'user_id', 'household_id', 'vehicle_id', 'kind', 'name', 'lender', 'contract_number', 'amount', 'down_payment', 'interest_rate', 'monthly_rate',
    'final_payment', 'starts_on', 'term_months', 'balance', 'balance_on', 'extra_payments', 'km_per_year', 'km_start', 'km_extra_cost',
    'cancel_by', 'remind_days', 'payment_key', 'closed_on', 'notes',
])]
class Financing extends Model
{
    /** @use HasFactory<FinancingFactory> */
    use HasDocumentLinks, HasFactory;

    public const LEASING = 'leasing';

    public const KINDS = ['car', 'consumer', 'zero', 'student', 'private', 'credit_line', self::LEASING, 'other'];

    private ?LoanSchedule $schedule = null;

    protected static function booted(): void
    {
        static::saved(fn (Financing $financing) => $financing->schedule = null);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'down_payment' => 'float',
            'interest_rate' => 'float',
            'monthly_rate' => 'float',
            'final_payment' => 'float',
            'starts_on' => 'date',
            'term_months' => 'integer',
            'balance' => 'float',
            'balance_on' => 'date',
            'extra_payments' => 'array',
            'km_per_year' => 'integer',
            'km_start' => 'integer',
            'km_extra_cost' => 'float',
            'cancel_by' => 'date',
            'remind_days' => 'integer',
            'closed_on' => 'date',
        ];
    }

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public static function kinds(): array
    {
        return [
            'car' => ['label' => __('Car loan'), 'icon' => '🚗'],
            'consumer' => ['label' => __('Instalment loan'), 'icon' => '💳'],
            'zero' => ['label' => __('0 % financing'), 'icon' => '🛋️'],
            'student' => ['label' => __('Student loan / BAföG'), 'icon' => '🎓'],
            'private' => ['label' => __('Private loan'), 'icon' => '🤝'],
            'credit_line' => ['label' => __('Credit line / overdraft'), 'icon' => '🏧'],
            self::LEASING => ['label' => __('Leasing'), 'icon' => '🔑'],
            'other' => ['label' => __('Other loan'), 'icon' => '📄'],
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('closed_on');
    }

    public function isLeasing(): bool
    {
        return $this->kind === self::LEASING;
    }

    public function icon(): string
    {
        return self::kinds()[$this->kind]['icon'] ?? '📄';
    }

    public function kindLabel(): string
    {
        return self::kinds()[$this->kind]['label'] ?? $this->kind;
    }

    /**
     * The repayment plan (loans only; for leasing it is empty).
     */
    public function schedule(): LoanSchedule
    {
        return $this->schedule ??= LoanSchedule::for($this);
    }

    /**
     * Interest rate used for the calculation: as entered, otherwise worked out from amount, instalment and term.
     */
    public function effectiveRate(): float
    {
        return $this->interest_rate ?? LoanSchedule::impliedRate($this->financedAmount(), $this->monthly_rate, (int) $this->term_months, $this->final_payment);
    }

    public function financedAmount(): float
    {
        return max(0.0, round($this->amount - $this->down_payment, 2));
    }

    /**
     * Debt left on a day (default today). Leasing is no debt: only the instalments still to pay count, see remainingPayments().
     */
    public function remainingDebt(?Carbon $on = null): float
    {
        $on ??= today();

        // Paid out about a month before the first instalment; a loan agreed for later is no debt yet.
        if ($this->isLeasing() || $this->closed_on !== null || $this->starts_on->copy()->subMonthNoOverflow()->gt($on)) {
            return 0.0;
        }

        return $this->schedule()->balanceOn($on);
    }

    /**
     * Everything still to be paid until the end (instalments and, for loans, the final payment).
     */
    public function remainingPayments(): float
    {
        if ($this->closed_on !== null) {
            return 0.0;
        }

        if ($this->isLeasing()) {
            return round($this->monthsLeft() * $this->monthly_rate, 2);
        }

        return $this->schedule()->paymentsAfter(today());
    }

    /**
     * Day of the last instalment (leasing: the day the object goes back).
     */
    public function endsOn(): ?Carbon
    {
        if ($this->isLeasing()) {
            return $this->term_months ? $this->starts_on->copy()->addMonthsNoOverflow($this->term_months) : null;
        }

        return $this->schedule()->endsOn();
    }

    public function monthsLeft(): int
    {
        if (! $this->isLeasing()) {
            return $this->schedule()->monthsAfter(today());
        }

        if (! $this->term_months) {
            return 0;
        }

        // The first instalment is due on the first day, the last one a month before the return.
        $paid = $this->starts_on->isFuture() ? 0 : (int) $this->starts_on->diffInMonths(today()) + 1;

        return max(0, $this->term_months - $paid);
    }

    /**
     * Share of the term (leasing) or of the debt (loan) that is behind you, in percent.
     */
    public function progress(): float
    {
        if ($this->isLeasing()) {
            return $this->term_months ? round(min(100, ($this->term_months - $this->monthsLeft()) / $this->term_months * 100), 1) : 0.0;
        }

        $amount = $this->financedAmount();

        return $amount > 0 ? round(max(0, min(100, (1 - $this->remainingDebt() / $amount) * 100)), 1) : 0.0;
    }

    /**
     * Whether an instalment is due every month right now.
     */
    public function isRunning(): bool
    {
        return $this->closed_on === null && ! $this->starts_on->isFuture() && (! $this->endsOn() || $this->endsOn()->gte(today()));
    }

    /**
     * Kilometres of a leased vehicle: allowed so far and in total, driven, and what the excess would cost at the end.
     *
     * @return ?array{allowed: int, allowed_total: int, driven: ?int, projected: ?int, excess: ?int, cost: ?float}
     */
    public function mileage(): ?array
    {
        if (! $this->isLeasing() || ! $this->km_per_year || ! $this->term_months) {
            return null;
        }

        $days = $this->starts_on->isFuture() ? 0 : (int) $this->starts_on->diffInDays(today());
        $totalDays = max(1, (int) $this->starts_on->diffInDays($this->endsOn()));
        $allowedTotal = (int) round($this->km_per_year * $this->term_months / 12);
        $odometer = $this->vehicle?->currentOdometer();
        $driven = $odometer !== null ? max(0, $odometer - (int) $this->km_start) : null;
        // A projection from only a few days would be far off.
        $projected = $driven !== null && $days >= 30 ? (int) round($driven / min($days, $totalDays) * $totalDays) : null;
        $excess = $projected !== null ? max(0, $projected - $allowedTotal) : null;

        return [
            'allowed' => (int) round($allowedTotal * min($days, $totalDays) / $totalDays),
            'allowed_total' => $allowedTotal,
            'driven' => $driven,
            'projected' => $projected,
            'excess' => $excess,
            'cost' => $excess !== null && $this->km_extra_cost ? round($excess * $this->km_extra_cost, 2) : null,
        ];
    }
}
