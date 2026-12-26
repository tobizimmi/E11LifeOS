<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saved assumptions for the next ten years of a property.
 */
#[Fillable(['real_estate_id', 'name', 'follow_up_rate', 'vacancy_rate', 'rent_increase', 'cost_increase', 'value_increase', 'upkeep_per_sqm'])]
class RealEstateScenario extends Model
{
    protected function casts(): array
    {
        return ['follow_up_rate' => 'float', 'vacancy_rate' => 'float', 'rent_increase' => 'float', 'cost_increase' => 'float', 'value_increase' => 'float', 'upkeep_per_sqm' => 'float'];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }
}
