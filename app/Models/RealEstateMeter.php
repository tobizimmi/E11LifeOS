<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A meter of a let property: of one flat, or of the whole house. A new meter after an exchange is a
 * record of its own; the consumption of both adds up.
 */
#[Fillable(['real_estate_id', 'unit_id', 'kind', 'name', 'number'])]
class RealEstateMeter extends Model
{
    public const KINDS = ['water', 'hot_water', 'heat', 'gas', 'electricity', 'other'];

    /**
     * @return array<string, array{label: string, unit: string}>
     */
    public static function kindLabels(): array
    {
        return [
            'water' => ['label' => __('Cold water'), 'unit' => 'm³'],
            'hot_water' => ['label' => __('Hot water'), 'unit' => 'm³'],
            'heat' => ['label' => __('Heating'), 'unit' => 'kWh'],
            'gas' => ['label' => __('Gas'), 'unit' => 'm³'],
            'electricity' => ['label' => __('Electricity'), 'unit' => 'kWh'],
            'other' => ['label' => __('Other meter'), 'unit' => ''],
        ];
    }

    public function measure(): string
    {
        return self::kindLabels()[$this->kind]['unit'] ?? '';
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return BelongsTo<RealEstateUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class, 'unit_id');
    }

    /**
     * @return HasMany<RealEstateMeterReading, $this>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(RealEstateMeterReading::class, 'meter_id')->orderBy('read_on');
    }
}
