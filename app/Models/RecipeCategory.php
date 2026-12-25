<?php

namespace App\Models;

use Database\Factories\RecipeCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $name
 * @property ?string $icon
 * @property ?string $color
 */
#[Fillable(['household_id', 'name', 'icon', 'color', 'position', 'legacy_id'])]
class RecipeCategory extends Model
{
    /** @use HasFactory<RecipeCategoryFactory> */
    use HasFactory;

    /** Dark enough to be read as text on white (chapters of the cookbook). */
    public const COLORS = ['#dc2626', '#c2410c', '#a16207', '#15803d', '#0f766e', '#1d4ed8', '#7e22ce', '#be185d', '#57534e'];

    /**
     * The colour for styles; older records may hold something else.
     */
    public function displayColor(): ?string
    {
        return preg_match('/^#[0-9a-f]{6}$/i', (string) $this->color) ? $this->color : null;
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function recipes(): BelongsToMany
    {
        return $this->belongsToMany(Recipe::class, 'recipe_category_recipe');
    }
}
