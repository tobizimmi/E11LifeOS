<?php

namespace App\Support;

use App\Models\Recipe;
use App\Models\RecipeRevision;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * The last three states of every recipe, whoever changes it and wherever (browser, app, import):
 * the recipe itself notes the old state before it is saved. Small corrections in a row count as one,
 * but whenever ingredients or steps are lost, the state before is always kept.
 */
class RecipeHistory
{
    public const KEEP = 3;

    public const QUIET_MINUTES = 10;

    /** What makes a new state. */
    private const NOTED = ['title', 'description', 'ingredients', 'instructions', 'servings', 'prep_time', 'cook_time', 'difficulty'];

    /** What is kept of it and brought back; pictures, ratings, notes and sharing are not touched. */
    private const KEPT = [...self::NOTED, 'nutrition', 'meal_types', 'source_url'];

    /**
     * Called before a recipe is saved.
     */
    public static function note(Recipe $recipe): void
    {
        $old = self::state($recipe, original: true);
        $new = self::state($recipe);

        if (self::same(Arr::only($old, self::NOTED), Arr::only($new, self::NOTED)) || self::weight($old) === 0) {
            return;
        }

        $last = RecipeRevision::where('recipe_id', $recipe->id)->latest('id')->first();
        $quiet = $last !== null && $last->user_id === Auth::id() && $last->created_at?->gt(now()->subMinutes(self::QUIET_MINUTES));

        if ($last !== null && self::same($last->data, $old) || $quiet && ! self::loses($old, $new)) {
            return;
        }

        self::keep($recipe, $old, $new);
    }

    /**
     * Adds the state of a backup to the earlier ones; false when nothing differs.
     */
    public static function noteFromBackup(Recipe $old, Recipe $recipe): bool
    {
        [$state, $now] = [self::state($old), self::state($recipe)];

        if (self::same($state, $now) || self::weight($state) === 0) {
            return false;
        }

        self::keep($recipe, $state, $now);

        return true;
    }

    /**
     * Brings an earlier state back; the current one is kept first, so this can be taken back too.
     */
    public static function restore(Recipe $recipe, RecipeRevision $revision): void
    {
        abort_unless($revision->recipe_id === $recipe->id, 404);
        $current = self::state($recipe);
        $wanted = array_intersect_key($revision->data, array_flip(self::KEPT));

        if (self::same($current, $wanted)) {
            return;
        }

        if (self::weight($current) > 0) {
            self::keep($recipe, $current, $wanted);
        }

        $recipe->update($wanted);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $next  what the recipe becomes
     */
    private static function keep(Recipe $recipe, array $state, array $next): void
    {
        RecipeRevision::create(['recipe_id' => $recipe->id, 'user_id' => Auth::id(), 'data' => $state]);

        $all = RecipeRevision::where('recipe_id', $recipe->id)->latest('id')->get();
        $kept = $all->take(self::KEEP);

        // Changes to an emptied recipe must not push out the last state that still had its contents.
        if (self::content($next) === 0 && $kept->every(fn (RecipeRevision $revision): bool => self::content($revision->data) === 0)) {
            $full = $all->first(fn (RecipeRevision $revision): bool => self::content($revision->data) > 0);
            $kept = $full !== null ? $kept->take(self::KEEP - 1)->push($full) : $kept;
        }

        RecipeRevision::where('recipe_id', $recipe->id)->whereNotIn('id', $kept->pluck('id'))->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(Recipe $recipe, bool $original = false): array
    {
        return array_combine(self::KEPT, array_map(fn (string $field): mixed => $original ? $recipe->getOriginal($field) : $recipe->getAttribute($field), self::KEPT));
    }

    /**
     * Ingredients or steps are gone altogether, or more than half of them.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private static function loses(array $old, array $new): bool
    {
        foreach (['ingredients', 'instructions'] as $field) {
            if (count((array) $new[$field]) * 2 < count((array) $old[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function content(array $state): int
    {
        return count((array) ($state['ingredients'] ?? [])) + count((array) ($state['instructions'] ?? []));
    }

    /**
     * Zero for a recipe that is only a title so far: nothing to bring back.
     *
     * @param  array<string, mixed>  $state
     */
    private static function weight(array $state): int
    {
        return self::content($state) + (blank($state['description'] ?? null) ? 0 : 1);
    }

    /**
     * Compares the contents; the database may return the keys of a row in another order.
     *
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $other
     */
    private static function same(array $one, array $other): bool
    {
        return json_encode(self::sorted($one)) === json_encode(self::sorted($other));
    }

    /**
     * Keys in a fixed order; the order of ingredients and steps is content and stays.
     *
     * @param  array<int|string, mixed>  $values
     * @return array<int|string, mixed>
     */
    private static function sorted(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $values);
    }
}
