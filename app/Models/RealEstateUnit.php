<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A flat or another rentable part of a property.
 */
#[Fillable(['real_estate_id', 'name', 'kind', 'floor', 'area', 'rooms', 'target_rent', 'notes', 'position'])]
class RealEstateUnit extends Model
{
    public const FLAT = 'flat';

    public const COMMERCIAL = 'commercial';

    public const PARKING = 'parking';

    public const OWN = 'own';

    public const KINDS = [self::FLAT, self::COMMERCIAL, self::PARKING, self::OWN];

    protected $attributes = ['kind' => self::FLAT];

    protected function casts(): array
    {
        return ['area' => 'float', 'rooms' => 'float', 'target_rent' => 'float', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        // The name is kept at the tenants too (lists, letters and older app versions use it).
        static::updated(function (RealEstateUnit $unit): void {
            if ($unit->wasChanged('name')) {
                RealEstateTenant::where('unit_id', $unit->id)->update(['unit' => $unit->name]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [self::FLAT => __('Flat'), self::COMMERCIAL => __('Business premises'), self::PARKING => __('Garage or parking space'), self::OWN => __('Used by myself')];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    /**
     * @return HasMany<RealEstateTenant, $this>
     */
    public function tenants(): HasMany
    {
        return $this->hasMany(RealEstateTenant::class, 'unit_id')->orderByDesc('move_in_on');
    }

    /**
     * @return HasMany<RealEstateUnitUse, $this>
     */
    public function uses(): HasMany
    {
        return $this->hasMany(RealEstateUnitUse::class, 'unit_id')->orderBy('year');
    }

    /**
     * What is entered about the use in a tax year; null: simply let.
     */
    public function useIn(int $year): ?RealEstateUnitUse
    {
        return $this->uses->firstWhere('year', $year);
    }
}
