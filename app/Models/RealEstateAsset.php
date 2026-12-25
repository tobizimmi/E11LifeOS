<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something of a let property that is depreciated on its own: a fitted kitchen or furniture ("item"),
 * or the certified work on a listed building ("monument").
 *
 * @property int $id
 * @property string $kind
 * @property string $label
 * @property Carbon $acquired_on
 * @property float $cost
 * @property int $useful_years
 * @property ?Carbon $ends_on
 * @property ?int $invoice_id
 * @property bool $in_purchase_price
 */
#[Fillable(['real_estate_id', 'created_by', 'invoice_id', 'kind', 'label', 'acquired_on', 'cost', 'useful_years', 'ends_on', 'in_purchase_price'])]
class RealEstateAsset extends Model
{
    public const ITEM = 'item';

    public const MONUMENT = 'monument';

    public const KINDS = [self::ITEM, self::MONUMENT];

    /** Up to this net price an item counts in full in the year it is bought (§ 6 Abs. 2 EStG). */
    public const LOW_VALUE = 800;

    protected $attributes = ['kind' => self::ITEM, 'useful_years' => 10];

    protected function casts(): array
    {
        return ['acquired_on' => 'date', 'ends_on' => 'date', 'cost' => 'float', 'useful_years' => 'integer', 'in_purchase_price' => 'boolean'];
    }

    /**
     * @return BelongsTo<RealEstate, $this>
     */
    public function realEstate(): BelongsTo
    {
        return $this->belongsTo(RealEstate::class);
    }

    public function isLowValue(): bool
    {
        return $this->kind === self::ITEM && $this->cost / 1.19 <= self::LOW_VALUE;
    }

    /**
     * What counts in a year: in equal parts by the month, the rest in the year it is thrown away.
     * Monuments: 9 % for eight years, then 7 % for four (§ 7i EStG).
     */
    public function depreciationIn(int $year): float
    {
        $since = $year - $this->acquired_on->year;

        if ($since < 0 || ($this->ends_on && $this->ends_on->year < $year)) {
            return 0.0;
        }

        if ($this->kind === self::MONUMENT) {
            return round($this->cost * match (true) {
                $since < 8 => 0.09,
                $since < 12 => 0.07,
                default => 0.0,
            }, 2);
        }

        if ($this->isLowValue()) {
            return $since === 0 ? round($this->cost, 2) : 0.0;
        }

        $done = $this->monthsUntil($year - 1);
        $months = $this->ends_on?->year === $year ? $this->useful_years * 12 - $done : $this->monthsUntil($year) - $done;

        return round($this->cost * $months / ($this->useful_years * 12), 2);
    }

    private function monthsUntil(int $year): int
    {
        return max(0, min($this->useful_years * 12, ($year - $this->acquired_on->year) * 12 + 13 - $this->acquired_on->month));
    }
}
