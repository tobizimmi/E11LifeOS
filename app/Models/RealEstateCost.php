<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A running cost of a property (property tax, insurance, management …) with its period.
 *
 * @property ?Carbon $starts_on
 * @property ?Carbon $ends_on
 * @property ?Carbon $recoverable_from
 * @property ?Carbon $checked_on
 */
#[Fillable(['real_estate_id', 'created_by', 'type', 'label', 'amount', 'frequency', 'starts_on', 'ends_on', 'recoverable', 'recoverable_from', 'checked_on', 'notes'])]
class RealEstateCost extends Model
{
    /** Months between two payments. */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    /** Costs a tenant never pays (§ 1 Abs. 2 BetrKV). */
    public const OWN_TYPES = ['management', 'reserve', 'bank', 'legal', 'own'];

    protected $attributes = ['frequency' => 'yearly', 'recoverable' => false];

    protected static function booted(): void
    {
        static::deleted(fn (RealEstateCost $cost) => ExternalLink::where('linkable_type', 'real_estate_cost')->where('linkable_id', $cost->id)->get()->each->delete());
    }

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'recoverable' => 'boolean',
            'recoverable_from' => 'date',
            'checked_on' => 'date',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return array_map(fn (array $type) => $type['label'], RealEstateUtilityStatement::costTypes()) + [
            'management' => __('Property management'),
            'reserve' => __('Maintenance reserve'),
            'bank' => __('Account and bank fees'),
            'legal' => __('Legal and landlord insurance'),
            'own' => __('Other costs of your own'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function frequencyLabels(): array
    {
        return ['monthly' => __('monthly'), 'quarterly' => __('quarterly'), 'half_yearly' => __('every six months'), 'yearly' => __('yearly')];
    }

    public function monthly(): float
    {
        return $this->amount / self::FREQUENCIES[$this->frequency];
    }

    public function isActiveOn(Carbon $date): bool
    {
        return ($this->starts_on === null || $this->starts_on->lte($date)) && ($this->ends_on === null || $this->ends_on->gte($date));
    }

    /**
     * Whether the tenants pay it through the utility statement on this day.
     */
    public function isRecoverableOn(Carbon $date): bool
    {
        return $this->recoverable && ($this->recoverable_from === null || $this->recoverable_from->lte($date));
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }
}
