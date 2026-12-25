<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a flat was used in a year when it was not simply let: lived in, given away for free, empty
 * without the intention to let it, or a holiday flat with its days.
 */
#[Fillable(['unit_id', 'year', 'kind', 'months', 'let_days', 'own_days', 'income'])]
class RealEstateUnitUse extends Model
{
    public const OWN = 'own';

    public const FREE = 'free';

    public const EMPTY = 'empty';

    public const HOLIDAY = 'holiday';

    public const KINDS = [self::OWN, self::FREE, self::EMPTY, self::HOLIDAY];

    protected function casts(): array
    {
        return ['year' => 'integer', 'months' => 'integer', 'let_days' => 'integer', 'own_days' => 'integer', 'income' => 'float'];
    }

    /**
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [self::OWN => __('Used by myself'), self::FREE => __('Given to others for free'), self::EMPTY => __('Empty, not to be let'), self::HOLIDAY => __('Holiday flat')];
    }

    /**
     * @return BelongsTo<RealEstateUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(RealEstateUnit::class, 'unit_id');
    }

    /**
     * Share of the year (0–1) whose costs can be deducted.
     */
    public function letShare(): float
    {
        if ($this->kind === self::HOLIDAY) {
            $days = (int) $this->let_days + (int) $this->own_days;

            // Without own use all costs count; otherwise the days decide, empty days in the same proportion.
            return ! $this->own_days || $days === 0 ? 1.0 : (int) $this->let_days / $days;
        }

        return 1 - min(12, $this->months ?? 12) / 12;
    }
}
