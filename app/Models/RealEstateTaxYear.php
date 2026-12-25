<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A tax year of a property: figures only the owner knows, and Anlage V as it was handed in.
 *
 * @property ?array<string, float|int> $entries
 * @property ?array<string, float|int> $frozen
 * @property ?Carbon $frozen_on
 */
#[Fillable(['real_estate_id', 'year', 'entries', 'frozen', 'frozen_on'])]
class RealEstateTaxYear extends Model
{
    protected function casts(): array
    {
        return ['year' => 'integer', 'entries' => 'array', 'frozen' => 'array', 'frozen_on' => 'date'];
    }

    /**
     * @return array<string, string>
     */
    public static function entryLabels(): array
    {
        return [
            'settlement' => __('Settlement of utilities (+ received, − paid back)'),
            'garage' => __('Rent for garages and advertising space'),
            'grants' => __('Public grants for maintenance'),
            'other_income' => __('Rent for earlier years, deposits kept'),
            'travel_km' => __('Trips to the property (km driven)'),
            'other_costs' => __('Other costs without an invoice'),
            'building_grants' => __('Grants for purchase or construction'),
        ];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    public function entry(string $key): float
    {
        return (float) ($this->entries[$key] ?? 0);
    }
}
