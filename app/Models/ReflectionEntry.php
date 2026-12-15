<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personal reflection: an "Aufreger & reframing" note (kind = aufreger) or an ABC list
 * (kind = abc). Private to the member who created it.
 *
 * @property int $id
 * @property int $user_id
 * @property int $household_id
 * @property string $kind
 * @property ?string $title
 * @property ?array<string, mixed> $data
 */
#[Fillable(['user_id', 'household_id', 'kind', 'title', 'data'])]
class ReflectionEntry extends Model
{
    public const KIND_AUFREGER = 'aufreger';

    public const KIND_ABC = 'abc';

    public const KIND_RETRO = 'retro';

    public const KIND_GRATITUDE = 'gratitude';

    public const KIND_MANDALA = 'mandala';

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Only the member's own reflections.
     *
     * @param  Builder<ReflectionEntry>  $query
     */
    public function scopeForUser(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }
}
