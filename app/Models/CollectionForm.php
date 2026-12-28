<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A form for people without an account that adds entries to a collection: behind a secret link, always
 * with an end date and a limited number of entries (App\Support\Collections\PublicForms).
 *
 * @property int $collection_id
 * @property int $created_by
 * @property ?string $token
 * @property string $title
 * @property ?string $intro
 * @property array<int, int> $fields
 * @property int $max_entries
 * @property int $received
 * @property Carbon $expires_at
 */
#[Fillable(['collection_id', 'created_by', 'title', 'intro', 'fields', 'max_entries', 'expires_at'])]
#[Hidden(['token', 'token_encrypted'])]
class CollectionForm extends Model
{
    use HasShareTokens;

    protected function casts(): array
    {
        return ['fields' => 'array', 'max_entries' => 'integer', 'received' => 'integer', 'expires_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Collection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return $this->expires_at->isFuture() && $this->received < $this->max_entries;
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['token'];
    }
}
