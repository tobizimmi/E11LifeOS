<?php

namespace App\Models;

use Database\Factories\RealEstateTimeEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Working time of a helper on a property, clocked in and out or entered later. It costs something
 * once it is approved and not donated, see App\Support\RealEstate\HelperTime.
 *
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $decided_at
 */
#[Fillable([
    'real_estate_id', 'helper_id', 'budget_item_id', 'invoice_id', 'started_at', 'ended_at', 'break_minutes', 'minutes', 'hourly_rate', 'donated',
    'status', 'source', 'note', 'decided_by', 'decided_at',
])]
class RealEstateTimeEntry extends Model
{
    /** @use HasFactory<RealEstateTimeEntryFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED];

    /**
     * Longer than this is probably a forgotten clock-out.
     */
    public const LONG_MINUTES = 12 * 60;

    protected $attributes = [
        'break_minutes' => 0,
        'minutes' => 0,
        'hourly_rate' => 0,
        'donated' => false,
        'status' => self::PENDING,
        'source' => 'clock',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'break_minutes' => 'integer',
            'minutes' => 'integer',
            'hourly_rate' => 'float',
            'donated' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::PENDING => __('To be checked'),
            self::APPROVED => __('Hours approved'),
            self::REJECTED => __('Rejected'),
        ];
    }

    public function isRunning(): bool
    {
        return $this->ended_at === null;
    }

    public function isLong(): bool
    {
        return $this->isRunning()
            ? $this->started_at->diffInMinutes(now()) > self::LONG_MINUTES
            : $this->minutes > self::LONG_MINUTES;
    }

    /**
     * Its month is paid, so the hours behind it must stay as they are.
     */
    public function isLocked(): bool
    {
        return $this->invoice_id !== null && $this->invoice?->isPaid() === true;
    }

    /**
     * What the hours are worth, donated or not.
     */
    public function worth(): float
    {
        return round($this->minutes / 60 * $this->hourly_rate, 2);
    }

    public function cost(): float
    {
        return $this->status === self::APPROVED && ! $this->donated ? $this->worth() : 0.0;
    }

    /**
     * @return BelongsTo<RealEstateHelper, $this>
     */
    public function helper(): BelongsTo
    {
        return $this->belongsTo(RealEstateHelper::class, 'helper_id');
    }

    /**
     * @return BelongsTo<RealEstateBudgetItem, $this>
     */
    public function budgetItem(): BelongsTo
    {
        return $this->belongsTo(RealEstateBudgetItem::class);
    }

    /**
     * @return BelongsTo<RealEstateInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(RealEstateInvoice::class);
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }
}
