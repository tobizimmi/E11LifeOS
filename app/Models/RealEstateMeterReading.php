<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One reading of a meter in a let property.
 *
 * @property Carbon $read_on
 */
#[Fillable(['meter_id', 'read_on', 'value'])]
class RealEstateMeterReading extends Model
{
    protected function casts(): array
    {
        return ['read_on' => 'date', 'value' => 'float'];
    }

    /**
     * @return BelongsTo<RealEstateMeter, $this>
     */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(RealEstateMeter::class, 'meter_id');
    }
}
