<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
use App\Models\Concerns\SharedWithGroups;
use Database\Factories\ShoppingListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the household's shopping lists (weekly shop, drugstore, party …), optionally tied to
 * a store whose section order it uses, shareable by link.
 */
#[Fillable(['share_expires_at', 'household_id', 'name', 'icon', 'store_id', 'share_token', 'position', 'created_by', 'to_pantry'])]
#[Hidden(['share_token', 'share_token_encrypted'])]
class ShoppingList extends Model
{
    /** @use HasFactory<ShoppingListFactory> */
    use HasFactory, HasShareTokens, SharedWithGroups;

    public const ICONS = ['🛒', '🥦', '🧴', '💊', '🎉', '🏠', '🐾', '👶', '🍷', '🔧'];

    /**
     * The household's first list; created when there is none yet.
     */
    public static function defaultFor(int $householdId): self
    {
        return self::where('household_id', $householdId)->orderBy('position')->orderBy('id')->first()
            ?? self::create(['household_id' => $householdId, 'name' => __('Shopping List'), 'icon' => '🛒']);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(ShoppingStore::class, 'store_id');
    }

    /**
     * @return HasMany<ShoppingListEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(ShoppingListEntry::class);
    }

    /**
     * Free-text reminders pinned above the list (open ones first, newest first within each).
     *
     * @return HasMany<ShoppingListReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(ShoppingListReminder::class)->orderBy('done_at')->orderByDesc('id');
    }

    protected function casts(): array
    {
        return ['to_pantry' => 'boolean', 'share_expires_at' => 'datetime'];
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['share_token'];
    }
}
