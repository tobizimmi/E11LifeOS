<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Yearly utility statement (Nebenkostenabrechnung): the allocatable operating costs of the
 * property (§ 2 BetrKV) with their allocation key.
 *
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property ?Carbon $sent_on
 * @property ?list<array<string, mixed>> $costs
 * @property ?array<string, mixed> $co2
 * @property ?array<string, mixed> $sent_result
 */
#[Fillable(['real_estate_id', 'year', 'period_start', 'period_end', 'costs', 'total_area', 'total_units', 'sent_on', 'notes', 'co2', 'sent_result'])]
class RealEstateUtilityStatement extends Model
{
    /**
     * Allocation keys: living area, persons (person days), units or what the meters counted.
     */
    public const KEYS = ['area', 'persons', 'units', 'consumption'];

    /** Tax relief for the tenants on labour costs: household services (§ 35a Abs. 2) or tradespeople (Abs. 3). */
    public const LABOR_KINDS = ['service', 'craftsman'];

    /** Heating by consumption: 50 to 70 % (§ 7 HeizkostenV), the rest by living area. */
    public const HEATING_SHARE = 70;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'costs' => 'array',
            'total_area' => 'float',
            'total_units' => 'integer',
            'sent_on' => 'date',
            'co2' => 'array',
            'sent_result' => 'array',
        ];
    }

    /**
     * Operating cost types of § 2 BetrKV with their usual allocation key.
     *
     * @return array<string, array{label: string, key: string}>
     */
    public static function costTypes(): array
    {
        return [
            'property_tax' => ['label' => __('Property tax'), 'key' => 'area'],
            'water' => ['label' => __('Water & sewage'), 'key' => 'persons'],
            'heating' => ['label' => __('Heating & hot water'), 'key' => 'area'],
            'elevator' => ['label' => __('Elevator'), 'key' => 'units'],
            'street_cleaning' => ['label' => __('Street cleaning & waste'), 'key' => 'persons'],
            'cleaning' => ['label' => __('Building cleaning & pest control'), 'key' => 'area'],
            'garden' => ['label' => __('Garden maintenance'), 'key' => 'area'],
            'lighting' => ['label' => __('Lighting (common areas)'), 'key' => 'area'],
            'chimney' => ['label' => __('Chimney sweep'), 'key' => 'units'],
            'insurance' => ['label' => __('Building insurance'), 'key' => 'area'],
            'caretaker' => ['label' => __('Caretaker'), 'key' => 'area'],
            'cable' => ['label' => __('Cable TV / antenna'), 'key' => 'units'],
            'other' => ['label' => __('Other operating costs'), 'key' => 'area'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function keyLabels(): array
    {
        return ['area' => __('Living area'), 'persons' => __('Persons'), 'units' => __('Units'), 'consumption' => __('Consumption')];
    }

    /**
     * @return array<string, string>
     */
    public static function laborLabels(): array
    {
        return ['service' => __('Household service'), 'craftsman' => __('Tradespeople')];
    }

    /**
     * What a cost row brings along when it is added: meters to use and the kind of labour costs.
     *
     * @return array{meter: string, consumption_share: int, labor_kind: string}
     */
    public static function rowDefaults(string $type): array
    {
        return [
            'meter' => match ($type) {
                'heating' => 'heat',
                'water' => 'water',
                default => 'other',
            },
            'consumption_share' => $type === 'heating' ? self::HEATING_SHARE : 100,
            'labor_kind' => match ($type) {
                'street_cleaning', 'cleaning', 'garden', 'caretaker' => 'service',
                'heating', 'elevator', 'chimney' => 'craftsman',
                default => '',
            },
        ];
    }

    public function totalCosts(): float
    {
        return round(collect($this->costs ?? [])->sum(fn (array $cost) => (float) ($cost['amount'] ?? 0)), 2);
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }
}
