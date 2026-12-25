<?php

namespace App\Models;

use App\Support\CookbookPlan;
use Database\Factories\CookbookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's plan for a cookbook PDF: which recipes, in which chapters ({@see CookbookPlan}).
 *
 * @property int $id
 * @property int $household_id
 * @property int $user_id
 * @property string $title
 * @property ?array<string, mixed> $settings
 */
#[Fillable(['household_id', 'user_id', 'title', 'settings'])]
class Cookbook extends Model
{
    /** @use HasFactory<CookbookFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
