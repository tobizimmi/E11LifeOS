<?php

namespace App\Models;

use App\Observers\ShoppingListEntryObserver;
use App\Support\ShoppingAisles;
use Database\Factories\ShoppingListEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['household_id', 'shopping_list_id', 'label', 'quantity', 'aisle', 'checked', 'position', 'note', 'price', 'created_by'])]
#[ObservedBy(ShoppingListEntryObserver::class)]
class ShoppingListEntry extends Model
{
    /** @use HasFactory<ShoppingListEntryFactory> */
    use HasFactory;

    /**
     * New entries are sorted into a supermarket section automatically.
     */
    protected static function booted(): void
    {
        static::creating(function (ShoppingListEntry $entry) {
            $entry->aisle ??= ShoppingAisles::guess((string) $entry->label, $entry->household_id);
            // Callers that do not know about several lists (inbox, recipes …) fill the first list.
            $entry->shopping_list_id ??= ShoppingList::defaultFor($entry->household_id)->id;
        });
    }

    protected function casts(): array
    {
        return [
            'checked' => 'boolean',
            'position' => 'integer',
            'price' => 'float',
            'pantry_added' => 'float',
            'pantry_new' => 'boolean',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<ShoppingList, $this>
     */
    public function list(): BelongsTo
    {
        return $this->belongsTo(ShoppingList::class, 'shopping_list_id');
    }

    /**
     * Who put it on the list and when: "Anna, today 14:05". The name is missing once the account is gone.
     */
    public function addedText(): string
    {
        $at = $this->created_at;
        $day = match (true) {
            $at === null => '',
            $at->isToday() => __('today').' '.$at->format('H:i'),
            $at->isYesterday() => __('yesterday').' '.$at->format('H:i'),
            default => $at->format($at->isCurrentYear() ? 'd.m.' : 'd.m.Y'),
        };

        return implode(', ', array_filter([$this->creator?->name, $day], filled(...)));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
