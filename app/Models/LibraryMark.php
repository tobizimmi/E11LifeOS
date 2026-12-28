<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A heading or a line in the tree of pages and tables (App\Support\LibraryTree). It only divides the
 * list: nothing opens and nothing stands below it.
 *
 * @property int $id
 * @property int $household_id
 * @property int|null $created_by
 * @property int|null $parent_id
 * @property string $kind
 * @property string $title
 * @property string $visibility
 * @property int $position
 */
#[Fillable(['household_id', 'created_by', 'parent_id', 'kind', 'title', 'visibility', 'position'])]
class LibraryMark extends Model
{
    public const HEADING = 'heading';

    public const DIVIDER = 'divider';

    public const KINDS = [self::HEADING, self::DIVIDER];

    /**
     * @param  Builder<LibraryMark>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->where(fn (Builder $query) => $query->where('visibility', Item::VISIBILITY_SHARED)->orWhere('created_by', $user->id));
    }
}
