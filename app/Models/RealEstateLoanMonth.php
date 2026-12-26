<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A month of a property loan as the bank statement has it: interest, repayment and debt left.
 *
 * @property Carbon $month
 */
#[Fillable(['loan_id', 'month', 'interest', 'principal', 'balance'])]
class RealEstateLoanMonth extends Model
{
    protected function casts(): array
    {
        return ['month' => 'date', 'interest' => 'float', 'principal' => 'float', 'balance' => 'float'];
    }

    /**
     * @return BelongsTo<RealEstateLoan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(RealEstateLoan::class, 'loan_id');
    }
}
