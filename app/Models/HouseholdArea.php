<?php

namespace App\Models;

use Database\Factories\HouseholdAreaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something one member looks after for the household (see App\Support\Life\HouseholdAreas).
 *
 * @property list<string>|null $words
 */
#[Fillable(['household_id', 'user_id', 'name', 'icon', 'words'])]
class HouseholdArea extends Model
{
    /** @use HasFactory<HouseholdAreaFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['words' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
