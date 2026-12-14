<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing to pack for a trip: on the shared list (no owner) or on a member's personal list,
 * which only that member sees.
 *
 * @property int $id
 * @property int $trip_id
 * @property ?int $owner_id
 * @property string $label
 * @property string $category
 * @property int $quantity how many are needed (scaled to the trip length)
 * @property int $packed_count how many are already packed
 * @property ?string $person
 * @property bool $packed
 * @property int $position
 */
#[Fillable(['trip_id', 'owner_id', 'label', 'category', 'quantity', 'packed_count', 'person', 'packed', 'position'])]
class TripPackingItem extends Model
{
    protected function casts(): array
    {
        return ['packed' => 'boolean', 'position' => 'integer', 'quantity' => 'integer', 'packed_count' => 'integer'];
    }

    /**
     * Keeps packed_count and the packed flag in sync and saves: a count that reaches the quantity
     * marks the item as fully packed, anything less marks it open.
     */
    public function setPackedCount(int $count): void
    {
        $quantity = max(1, $this->quantity);
        $count = max(0, min($count, $quantity));
        $this->update(['packed_count' => $count, 'packed' => $count >= $quantity]);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /**
     * The shared list plus the user's own items.
     *
     * @param  Builder<TripPackingItem>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('owner_id')->orWhere('owner_id', $user->id));
    }
}
