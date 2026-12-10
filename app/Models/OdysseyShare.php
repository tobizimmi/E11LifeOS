<?php

namespace App\Models;

use Database\Factories\OdysseyShareFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A read-only grant: the owner lets another household member view their Odyssey plans.
 *
 * @property int $id
 * @property int $owner_user_id
 * @property int $viewer_user_id
 * @property ?int $household_id
 */
#[Fillable(['owner_user_id', 'viewer_user_id', 'household_id'])]
class OdysseyShare extends Model
{
    /** @use HasFactory<OdysseyShareFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'viewer_user_id');
    }
}
