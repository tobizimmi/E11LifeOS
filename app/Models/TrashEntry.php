<?php

namespace App\Models;

use App\Support\Trash;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something deleted that can be brought back for 30 days, see {@see Trash}.
 *
 * @property int $id
 * @property int $user_id who deleted it
 * @property ?int $household_id
 * @property bool $shared the whole household saw it and may bring it back
 * @property string $kind class name of the record
 * @property ?string $area protected area it belongs to
 * @property string $title
 * @property int $parts how many entries went with it
 * @property int $files
 * @property string $folder
 * @property ?Carbon $created_at
 */
#[Fillable(['user_id', 'household_id', 'shared', 'kind', 'area', 'title', 'parts', 'files', 'folder', 'created_at'])]
class TrashEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'title' => 'encrypted'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What the member deleted, and what everybody in the household had.
     *
     * @param  Builder<TrashEntry>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, ?int $householdId): void
    {
        $query->where('created_at', '>', now()->subDays(Trash::DAYS))
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)->when($householdId !== null, fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('household_id', $householdId)->where('shared', true))));
    }

    public function daysLeft(): int
    {
        return max(0, (int) ceil(now()->diffInDays(($this->created_at ?? now())->copy()->addDays(Trash::DAYS))));
    }
}
