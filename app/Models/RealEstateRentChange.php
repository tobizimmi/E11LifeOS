<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change of the rent: requested, agreed or declared, with the day it applies from.
 *
 * @property ?Carbon $declared_on
 * @property Carbon $effective_on
 * @property ?Carbon $consent_until
 * @property ?Carbon $lawsuit_until
 * @property ?array<string, mixed> $details
 */
#[Fillable([
    'real_estate_id', 'tenant_id', 'created_by', 'kind', 'status', 'declared_on', 'effective_on', 'consent_until', 'lawsuit_until',
    'old_cold_rent', 'new_cold_rent', 'old_advance', 'new_advance', 'details',
])]
class RealEstateRentChange extends Model
{
    /** Up to the local comparative rent, § 558 BGB. */
    public const COMPARISON = 'comparison';

    /** After a modernisation, § 559 BGB. */
    public const MODERNISATION = 'modernisation';

    /** Index rent, § 557b BGB. */
    public const INDEX = 'index';

    /** Step of a graduated rent, § 557a BGB. */
    public const GRADUATED = 'graduated';

    /** Agreed with the tenant, § 557 BGB. */
    public const AGREEMENT = 'agreement';

    /** Only the advance payment for utilities, § 560 BGB. */
    public const ADVANCE = 'advance';

    public const KINDS = [self::COMPARISON, self::MODERNISATION, self::INDEX, self::GRADUATED, self::AGREEMENT, self::ADVANCE];

    public const REQUESTED = 'requested';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'declared_on' => 'date',
            'effective_on' => 'date',
            'consent_until' => 'date',
            'lawsuit_until' => 'date',
            'old_cold_rent' => 'float',
            'new_cold_rent' => 'float',
            'old_advance' => 'float',
            'new_advance' => 'float',
            'details' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [
            self::COMPARISON => __('Increase to the local comparative rent'),
            self::MODERNISATION => __('Increase after a modernisation'),
            self::INDEX => __('Index rent'),
            self::GRADUATED => __('Graduated rent'),
            self::AGREEMENT => __('Agreed with the tenant'),
            self::ADVANCE => __('New advance payment'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [self::REQUESTED => __('Waiting for consent'), self::ACCEPTED => __('Applies'), self::REJECTED => __('Not agreed')];
    }

    /**
     * @return BelongsTo<RealEstateTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(RealEstateTenant::class, 'tenant_id');
    }

    public function changesColdRent(): bool
    {
        return abs($this->new_cold_rent - $this->old_cold_rent) >= 0.005;
    }

    public function changesAdvance(): bool
    {
        return abs($this->new_advance - $this->old_advance) >= 0.005;
    }

    public function increase(): float
    {
        return round($this->new_cold_rent - $this->old_cold_rent, 2);
    }
}
