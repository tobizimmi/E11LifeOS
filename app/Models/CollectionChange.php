<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One entry (or a deleted column) before and after a change of a member; everything changed in one go
 * shares the "step". Written and used by App\Support\Collections\CollectionHistory.
 *
 * @property int $id
 * @property int $user_id
 * @property int $collection_id
 * @property int|null $item_id
 * @property string $step
 * @property string $kind
 * @property array<string, mixed> $data
 * @property bool $undone
 * @property Carbon|null $created_at
 */
#[Fillable(['user_id', 'collection_id', 'item_id', 'step', 'kind', 'data', 'undone', 'created_at'])]
class CollectionChange extends Model
{
    public const ENTRY = 'entry';

    public const COLUMN = 'column';

    public const UPDATED_AT = null;

    /**
     * Encrypted: the values may come from a protected collection.
     */
    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'undone' => 'boolean'];
    }
}
