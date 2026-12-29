<?php

namespace App\Models;

use App\Support\RecordHistory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Earlier values of a record, see {@see RecordHistory}.
 *
 * @property int $id
 * @property int $user_id who changed them
 * @property ?int $household_id
 * @property bool $shared
 * @property string $kind class name of the record
 * @property int $record_id
 * @property ?string $area
 * @property string $title
 * @property array<string, mixed> $fields as they stood in the database; "properties:12" is column 12 of an entry
 * @property ?Carbon $created_at
 */
#[Fillable(['user_id', 'household_id', 'shared', 'kind', 'record_id', 'area', 'title', 'fields', 'created_at'])]
class RecordVersion extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'title' => 'encrypted', 'fields' => 'encrypted:array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<RecordVersion>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, ?int $householdId): void
    {
        $query->where('created_at', '>', now()->subDays(RecordHistory::DAYS))
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)->when($householdId !== null, fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('household_id', $householdId)->where('shared', true))));
    }
}
