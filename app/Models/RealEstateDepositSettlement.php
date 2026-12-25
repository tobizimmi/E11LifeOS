<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What happens with the deposit after the tenant has moved out.
 *
 * @property Carbon $settled_on
 * @property ?Carbon $paid_out_on
 * @property ?list<array{label: string, amount: float}> $deductions
 */
#[Fillable(['tenant_id', 'settled_on', 'deposit', 'interest', 'deductions', 'retained', 'paid_out_on', 'notes'])]
class RealEstateDepositSettlement extends Model
{
    protected function casts(): array
    {
        return ['settled_on' => 'date', 'deposit' => 'float', 'interest' => 'float', 'deductions' => 'array', 'retained' => 'float', 'paid_out_on' => 'date'];
    }

    /**
     * @return BelongsTo<RealEstateTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(RealEstateTenant::class, 'tenant_id');
    }

    public function deducted(): float
    {
        return round((float) collect($this->deductions ?? [])->sum('amount'), 2);
    }

    /**
     * What the tenant gets back; negative if the deductions are higher than the deposit.
     */
    public function payout(): float
    {
        return round($this->deposit + $this->interest - $this->deducted() - $this->retained, 2);
    }
}
