<?php

namespace App\Models;

use App\Support\IngredientLines;
use Database\Factories\RecipeRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An earlier state of a recipe. Written and used by App\Support\RecipeHistory.
 *
 * @property int $id
 * @property int $recipe_id
 * @property ?int $user_id who changed the recipe after it
 * @property array<string, mixed> $data
 * @property ?Carbon $created_at
 */
#[Fillable(['recipe_id', 'user_id', 'data', 'created_at'])]
class RecipeRevision extends Model
{
    /** @use HasFactory<RecipeRevisionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function title(): string
    {
        return (string) ($this->data['title'] ?? '');
    }

    /**
     * The ingredients as lines to read; headings end with a colon.
     *
     * @return list<string>
     */
    public function ingredientLines(): array
    {
        return array_map(
            fn (array $row): string => trim(implode(' ', array_filter([(string) ($row['amount'] ?? ''), (string) ($row['unit'] ?? ''), $row['name']], fn (string $part): bool => $part !== ''))).(empty($row['isSection']) ? '' : ':'),
            IngredientLines::rows((array) ($this->data['ingredients'] ?? [])),
        );
    }

    /**
     * @return list<string>
     */
    public function steps(): array
    {
        return (new Recipe(['instructions' => (array) ($this->data['instructions'] ?? [])]))->steps();
    }
}
