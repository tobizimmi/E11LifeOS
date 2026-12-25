<?php

namespace App\Models;

use Database\Factories\RealEstateHelperFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Someone who helps on the building site of a property. Helpers have no account: the property's
 * link and their PIN open the time clock.
 */
#[Fillable(['real_estate_id', 'created_by', 'budget_item_id', 'name', 'hourly_rate', 'pin', 'active', 'confirmed'])]
#[Hidden(['pin'])]
class RealEstateHelper extends Model
{
    /** @use HasFactory<RealEstateHelperFactory> */
    use HasFactory;

    protected $attributes = [
        'hourly_rate' => 0,
        'active' => true,
        'confirmed' => true,
    ];

    protected function casts(): array
    {
        return [
            'hourly_rate' => 'float',
            'pin' => 'encrypted',
            'active' => 'boolean',
            'confirmed' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return BelongsTo<RealEstateBudgetItem, $this>
     */
    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(RealEstateBudgetItem::class);
    }

    /**
     * @return HasMany<RealEstateTimeEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(RealEstateTimeEntry::class, 'helper_id');
    }
}
