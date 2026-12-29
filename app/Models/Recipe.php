<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
use App\Models\Concerns\SharedWithGroups;
use App\Support\Editing\OverwriteGuard;
use App\Support\IngredientAmount;
use App\Support\IngredientLines;
use App\Support\Links;
use App\Support\RecipeHistory;
use App\Support\RecipeImages;
use App\Support\RecipeOriginals;
use Database\Factories\RecipeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property list<string>|null $original_images the photos or the PDF it was imported from (RecipeOriginals)
 */
#[Fillable(['public_expires_at',
    'household_id', 'created_by', 'visibility', 'public_token', 'title', 'description', 'ingredients', 'instructions',
    'prep_time', 'cook_time', 'servings', 'difficulty', 'image_path', 'additional_images', 'original_images', 'source_url', 'source_type',
    'nutrition', 'meal_types', 'cooked_count', 'last_cooked_at', 'archived_at', 'expires_at', 'legacy_id',
])]
#[Hidden(['public_token', 'public_token_encrypted'])]
class Recipe extends Model
{
    /** @use HasFactory<RecipeFactory> */
    use HasFactory, HasShareTokens, SharedWithGroups;

    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    public const MAX_ADDITIONAL_IMAGES = 12;

    /**
     * Disk for recipe photos (served through RecipeImageController, which checks access).
     */
    public const IMAGE_DISK = 'local';

    protected $attributes = [
        'visibility' => Item::VISIBILITY_SHARED,
    ];

    protected function casts(): array
    {
        return [
            'public_expires_at' => 'datetime',
            'ingredients' => 'array',
            'instructions' => 'array',
            'additional_images' => 'array',
            'original_images' => 'array',
            'nutrition' => 'array',
            'meal_types' => 'array',
            'archived_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_cooked_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Recipe $recipe): void {
            RecipeHistory::note($recipe);
        });

        static::deleted(function (Recipe $recipe) {
            Links::forget(Links::RECIPE, $recipe->id);
            RecipeImages::delete($recipe->image_path);
            array_map(RecipeImages::delete(...), [...($recipe->additional_images ?? []), ...($recipe->original_images ?? [])]);
        });
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsToMany<RecipeCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(RecipeCategory::class, 'recipe_category_recipe');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'recipe_favorites')->withPivot('created_at');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(RecipeRating::class);
    }

    /**
     * Private notes; always narrow them to the member who wrote them.
     *
     * @return HasMany<RecipeNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(RecipeNote::class);
    }

    /**
     * The last states before a change, see {@see RecipeHistory}.
     *
     * @return HasMany<RecipeRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(RecipeRevision::class)->latest('id');
    }

    public function mealPlans(): HasMany
    {
        return $this->hasMany(MealPlan::class);
    }

    /**
     * Shared recipes of the household plus the user's own private ones.
     *
     * @param  Builder<Recipe>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, int $householdId): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('recipes.household_id', $householdId)
                ->where(fn (Builder $query) => $query
                    ->where('recipes.visibility', Item::VISIBILITY_SHARED)
                    ->orWhere('recipes.created_by', $user->id)))
            ->orWhereIn('recipes.id', static::sharedIdsFor($user)));
    }

    /**
     * Title, description or any ingredient name contains the term (case-insensitive);
     * with several words every word has to occur.
     *
     * @param  Builder<Recipe>  $query
     */
    public function scopeMatching(Builder $query, string $term): void
    {
        $words = array_slice(preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY), 0, 6) ?: [''];

        foreach ($words as $word) {
            $like = '%'.$word.'%';

            $query->where(fn (Builder $query) => $query
                ->whereRaw('LOWER(recipes.title) LIKE ?', [$like])
                ->orWhereRaw('LOWER(recipes.description) LIKE ?', [$like])
                ->orWhereRaw('LOWER(recipes.ingredients) LIKE ?', [$like]));
        }
    }

    public function isPrivate(): bool
    {
        return $this->visibility === Item::VISIBILITY_PRIVATE;
    }

    public function publicUrl(): ?string
    {
        return $this->public_token ? route('recipes.public', $this->public_token) : null;
    }

    /**
     * Label and unit of a nutrition value ("calories" → "Kalorien", "kcal").
     *
     * @return array{0: string, 1: string}
     */
    public static function nutritionLabel(string $key): array
    {
        return match ($key) {
            'calories' => [__('Calories'), 'kcal'],
            'protein' => [__('Protein'), 'g'],
            'carbs' => [__('Carbohydrates'), 'g'],
            'fat' => [__('Fat'), 'g'],
            'fiber' => [__('Fiber'), 'g'],
            default => [$key, ''],
        };
    }

    /**
     * Nutrition values per serving for display, in a fixed order; empty if none are known.
     *
     * @return array<string, int|float>
     */
    public function nutritionValues(): array
    {
        return collect(['calories', 'protein', 'carbs', 'fat', 'fiber'])
            ->mapWithKeys(fn (string $key) => [$key => $this->nutrition[$key] ?? null])
            ->filter(fn ($value) => is_numeric($value))
            ->map(fn ($value) => round((float) $value, 1))
            ->all();
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * A temporary recipe: generated by the AI planner and only added to a week plan, not imported
     * into the cookbook. It stays viewable through the plan and is pruned once it expires.
     */
    public function isTemporary(): bool
    {
        return $this->expires_at !== null;
    }

    /**
     * Permanent cookbook recipes only (excludes the temporary AI-planner recipes). Use this for
     * every listing, search and suggestion so temporary recipes surface only through the week plan.
     *
     * @param  Builder<Recipe>  $query
     */
    public function scopeCookbook(Builder $query): void
    {
        $query->whereNull('recipes.expires_at');
    }

    /**
     * Temporary recipes whose week is over, ready to be pruned.
     *
     * @param  Builder<Recipe>  $query
     */
    public function scopeExpired(Builder $query): void
    {
        $query->whereNotNull('recipes.expires_at')->where('recipes.expires_at', '<', now());
    }

    /**
     * Keeps a temporary recipe permanently: it becomes an ordinary cookbook recipe.
     */
    public function keepPermanently(): void
    {
        if ($this->isTemporary()) {
            $this->update(['expires_at' => null]);
        }
    }

    public function visibilityCanBeChangedBy(User $user): bool
    {
        return $this->created_by !== null && $this->created_by === $user->id;
    }

    public function isFavoriteOf(User $user): bool
    {
        return $this->relationLoaded('favoritedBy')
            ? $this->favoritedBy->contains('id', $user->id)
            : $this->favoritedBy()->whereKey($user->id)->exists();
    }

    /**
     * Known difficulties are translated; imported free text is shown as is.
     */
    public function difficultyLabel(): ?string
    {
        return match ($this->difficulty) {
            null, '' => null,
            'easy' => __('Easy'),
            'medium' => __('Medium'),
            'hard' => __('Hard'),
            default => $this->difficulty,
        };
    }

    public function totalTime(): ?int
    {
        $total = (int) $this->prep_time + (int) $this->cook_time;

        return $total > 0 ? $total : null;
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? route('recipes.image', ['recipe' => $this->id, 'v' => substr(md5($this->image_path), 0, 8)]) : null;
    }

    /**
     * URLs of the additional photos, keyed by their index in additional_images.
     *
     * @return array<int, string>
     */
    public function additionalImageUrls(): array
    {
        return collect($this->additional_images ?? [])
            ->map(fn (string $path, int $index) => route('recipes.photo', ['recipe' => $this->id, 'index' => $index, 'v' => substr(md5($path), 0, 8)]))
            ->all();
    }

    /**
     * Average rating (one decimal) or null while nobody has rated the recipe.
     */
    public function averageRating(): ?float
    {
        $average = $this->relationLoaded('ratings') ? $this->ratings->avg('rating') : $this->ratings()->avg('rating');

        return $average !== null ? round((float) $average, 1) : null;
    }

    /**
     * Counts a cooking today.
     */
    public function markCooked(): void
    {
        $this->forceFill(['cooked_count' => (int) $this->cooked_count + 1, 'last_cooked_at' => today()])->save();
    }

    /**
     * Recipes the household liked (favorite, rated 4+ or cooked 3+ times) but has not cooked for a while.
     *
     * @param  Builder<Recipe>  $query
     */
    public function scopeForgotten(Builder $query, int $days = 60): void
    {
        $query->whereNull('archived_at')
            ->where(fn (Builder $query) => $query->whereNull('last_cooked_at')->orWhere('last_cooked_at', '<', today()->subDays($days)))
            ->where(fn (Builder $query) => $query->where('cooked_count', '>=', 3)
                ->orWhereHas('favoritedBy')
                ->orWhereHas('ratings', fn (Builder $ratings) => $ratings->where('rating', '>=', 4)));
    }

    /**
     * Saves (or replaces) the user's rating; one rating per person and recipe.
     */
    public function rateBy(User $user, int $rating, ?string $comment = null, bool $cookedToday = false): RecipeRating
    {
        $values = ['rating' => max(1, min(5, $rating)), 'comment' => trim((string) $comment) ?: null];

        if ($cookedToday) {
            $values['cooked_at'] = today();
        }

        return $this->ratings()->updateOrCreate(['user_id' => $user->id], $values);
    }

    /**
     * Copy with categories, tags and own photo files, owned by the given user.
     * Ratings, favorites, meal plans and the cooked counter start fresh.
     */
    public function duplicateFor(User $user, ?int $householdId = null): Recipe
    {
        $householdId ??= $this->household_id;
        // A copy of a recipe shared by another household lands in the own household, without its categories.
        $sameHousehold = $householdId === $this->household_id;

        return DB::transaction(function () use ($user, $householdId, $sameHousehold) {
            $copy = $this->replicate(['cooked_count', 'archived_at', 'legacy_id', 'public_token', 'public_token_encrypted', 'public_expires_at', 'image_path', 'additional_images', 'original_images']);
            $copy->household_id = $householdId;
            $copy->title = mb_substr(__(':title (copy)', ['title' => $this->title]), 0, 500);
            $copy->created_by = $user->id;
            $copy->image_path = RecipeImages::copy($this->image_path, $householdId);
            $copy->additional_images = array_values(array_filter(array_map(
                fn (string $path) => RecipeImages::copy($path, $householdId),
                $this->additional_images ?? [],
            ))) ?: null;
            // Only for the household that uploaded them.
            $copy->original_images = $sameHousehold ? RecipeOriginals::copy($this->original_images, $householdId) : null;
            $copy->save();

            if ($sameHousehold) {
                $copy->categories()->sync($this->categories()->pluck('recipe_categories.id'));
                $copy->tags()->sync($this->tags()->pluck('tags.id'));
            }

            return $copy;
        });
    }

    /**
     * How many of the given pantry items appear in the ingredient names.
     *
     * @param  array<int, string>  $pantry  Lower-case search terms.
     * @return array{matched: array<int, string>, missing: array<int, string>, percent: int}
     */
    public function pantryMatch(array $pantry): array
    {
        $names = collect($this->scaledIngredients())
            ->reject(fn (array $ingredient) => $ingredient['isSection'])
            ->pluck('name')
            ->values();

        [$matched, $missing] = $names->partition(fn (string $name) => collect($pantry)
            ->contains(fn (string $term) => str_contains(mb_strtolower($name), $term)));

        return [
            'matched' => $matched->values()->all(),
            'missing' => $missing->values()->all(),
            'percent' => $names->isEmpty() ? 0 : (int) round($matched->count() / $names->count() * 100),
        ];
    }

    /**
     * Ingredients scaled to the given servings (sections pass through unchanged).
     *
     * @return array<int, array{name: string, amount: string, unit: string, isSection: bool}>
     */
    public function scaledIngredients(?int $servings = null): array
    {
        $factor = $servings && $this->servings ? $servings / $this->servings : 1.0;

        return collect(IngredientLines::rows($this->ingredients ?? []))
            ->map(fn (array $ingredient) => [
                'name' => trim((string) $ingredient['name']),
                'amount' => ! empty($ingredient['isSection']) ? '' : IngredientAmount::scale((string) ($ingredient['amount'] ?? ''), $factor),
                'unit' => ! empty($ingredient['isSection']) ? '' : trim((string) ($ingredient['unit'] ?? '')),
                'isSection' => ! empty($ingredient['isSection']),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function steps(): array
    {
        return collect($this->instructions ?? [])
            ->map(fn ($step) => trim((string) (is_array($step) ? ($step['text'] ?? '') : $step)))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Replaces the recipe's tags with the given names (household tags shared with pages).
     *
     * @param  array<int, string>  $names
     * @param  array<int, string>|null  $known  the tags shown before the change, if the caller knows them
     */
    public function syncTagNames(array $names, ?array $known = null): void
    {
        $clean = fn (array $names): array => array_values(collect($names)->map(fn (string $name) => Tag::normalizeName($name))->filter()->unique()->all());

        // Tags someone else added or removed in the meantime stay as they are now.
        $tagIds = collect(OverwriteGuard::members($this, 'tags', $clean($names), $this->tags()->pluck('name')->all(), $known === null ? null : $clean($known)))
            ->map(fn (string $name) => Tag::firstOrCreate(['household_id' => $this->household_id, 'name' => $name])->id)
            ->all();

        $this->tags()->sync($tagIds);
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['public_token'];
    }
}
