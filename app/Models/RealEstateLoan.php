<?php

namespace App\Models;

use App\Support\RealEstate\LoanPlan;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A loan financing a property (annuity loan, KfW loan, building society, private loan).
 *
 * @property ?Carbon $start_on
 */
#[Fillable(['real_estate_id', 'lender', 'kind', 'amount', 'interest_rate', 'repayment_rate', 'fixed_years', 'start_on', 'monthly_payment', 'follow_up_rate', 'follow_up_repayment', 'payment_key', 'disagio'])]
class RealEstateLoan extends Model
{
    public const KINDS = ['annuity', 'kfw', 'building_society', 'private'];

    protected $attributes = ['kind' => 'annuity', 'repayment_rate' => 2, 'fixed_years' => 10];

    private ?LoanPlan $plan = null;

    protected static function booted(): void
    {
        static::saved(fn (RealEstateLoan $loan) => $loan->plan = null);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'interest_rate' => 'float',
            'repayment_rate' => 'float',
            'fixed_years' => 'integer',
            'start_on' => 'date',
            'monthly_payment' => 'float',
            'follow_up_rate' => 'float',
            'disagio' => 'float',
            'follow_up_repayment' => 'float',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return ['annuity' => __('Annuity loan'), 'kfw' => __('KfW loan'), 'building_society' => __('Building society'), 'private' => __('Private loan')];
    }

    /**
     * Payees that take the instalments of property loans from the accounts of a household.
     *
     * @return list<string>
     */
    public static function paymentKeys(int $householdId): array
    {
        return array_values(self::query()->whereNotNull('payment_key')->whereHas('realEstate', fn ($query) => $query->where('household_id', $householdId))->pluck('payment_key')->all());
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return HasMany<RealEstateLoanExtra, $this>
     */
    public function extras(): HasMany
    {
        return $this->hasMany(RealEstateLoanExtra::class, 'loan_id')->orderBy('paid_on')->orderBy('id');
    }

    /**
     * Months corrected from the bank statement.
     *
     * @return HasMany<RealEstateLoanMonth, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(RealEstateLoanMonth::class, 'loan_id')->orderBy('month');
    }

    /**
     * @return HasMany<RealEstateDraw, $this>
     */
    public function draws(): HasMany
    {
        return $this->hasMany(RealEstateDraw::class, 'loan_id');
    }

    public function startsOn(): ?Carbon
    {
        return $this->start_on ?? $this->realEstate?->purchase_date;
    }

    /**
     * End of the fixed interest.
     */
    public function fixedUntil(): ?Carbon
    {
        return $this->startsOn()?->copy()->addYearsNoOverflow($this->fixed_years);
    }

    /**
     * The repayment plan with everything entered so far; load the loan again after changing its extra repayments.
     */
    public function plan(): LoanPlan
    {
        return $this->plan ??= LoanPlan::for($this);
    }

    /**
     * Monthly instalment in the fixed period: as the bank charges it, or interest plus initial repayment.
     */
    public function monthlyRate(): float
    {
        return $this->monthly_payment ?? round($this->amount * ($this->interest_rate + $this->repayment_rate) / 100 / 12, 2);
    }

    /**
     * Debt left today (the full amount before the start or without a date).
     */
    public function balance(?Carbon $on = null): float
    {
        return $this->startsOn() !== null ? $this->plan()->balanceOn($on ?? today()) : $this->amount;
    }

    /**
     * Remaining debt after the given number of months, and the interest paid in that time.
     *
     * @return array{balance: float, interest: float}
     */
    public function after(int $months): array
    {
        return $this->plan()->after($months);
    }

    /**
     * Interest paid in a calendar year (0 before the loan starts).
     */
    public function interestIn(int $year, ?Carbon $until = null): float
    {
        return $this->startsOn() !== null ? $this->plan()->totals(Carbon::create($year, 1, 1), $until?->year === $year ? $until : Carbon::create($year, 12, 1))['interest'] : 0.0;
    }

    /**
     * The part of the disagio that counts as interest in a year: at once when it is usual (at most 5 % with
     * at least five years fixed), otherwise spread over the fixed period (§ 11 Abs. 2 EStG).
     */
    public function disagioIn(int $year): float
    {
        $start = $this->startsOn();

        if (! $this->disagio || $start === null || $year < $start->year) {
            return 0.0;
        }

        if ($this->fixed_years >= 5 && $this->disagio <= $this->amount * 0.05 + 0.005) {
            return $year === $start->year ? $this->disagio : 0.0;
        }

        $months = $this->fixed_years * 12;
        $until = fn (int $end): int => max(0, min($months, ($end - $start->year) * 12 + 13 - $start->month));

        return round($this->disagio * ($until($year) - $until($year - 1)) / $months, 2);
    }
}
