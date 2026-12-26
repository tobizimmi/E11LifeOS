<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An extra repayment of a property loan, once or every year.
 *
 * @property Carbon $paid_on
 * @property ?Carbon $ends_on
 */
#[Fillable(['loan_id', 'paid_on', 'amount', 'yearly', 'ends_on'])]
class RealEstateLoanExtra extends Model
{
    protected $attributes = ['yearly' => false];

    protected function casts(): array
    {
        return ['paid_on' => 'date', 'amount' => 'float', 'yearly' => 'boolean', 'ends_on' => 'date'];
    }

    /**
     * @return BelongsTo<RealEstateLoan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(RealEstateLoan::class, 'loan_id');
    }

    /**
     * What is paid from a day (included) until another (excluded).
     */
    public function amountBetween(Carbon $from, Carbon $until): float
    {
        if (! $this->yearly) {
            return $this->paid_on->gte($from) && $this->paid_on->lt($until) ? $this->amount : 0.0;
        }

        $sum = 0.0;

        for ($year = max(0, $from->year - $this->paid_on->year); $year <= $until->year - $this->paid_on->year; $year++) {
            $day = $this->paid_on->copy()->addYearsNoOverflow($year);

            if ($day->gte($from) && $day->lt($until) && ($this->ends_on === null || $day->lte($this->ends_on))) {
                $sum += $this->amount;
            }
        }

        return $sum;
    }
}
