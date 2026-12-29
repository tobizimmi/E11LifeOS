<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Recipe;
use App\Models\RecipeRating;
use App\Models\ShoppingList;
use App\Support\Pantry;
use App\Support\Shopping\MyLists;
use App\Support\ShoppingLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API: what one does with a recipe – favorite, rate, cook, share, copy, archive and put
 * its ingredients on a shopping list. The recipe itself is served by {@see RecipeController}.
 */
class RecipeActionsController extends ApiController
{
    public function show(int $recipe): JsonResponse
    {
        return $this->ok($this->state($this->find($recipe)));
    }

    public function favorite(int $recipe): JsonResponse
    {
        $model = $this->find($recipe);
        $model->favoritedBy()->toggle([$this->user()->id => ['created_at' => now()]]);

        return $this->ok($this->state($model));
    }

    /**
     * The member's own rating; null takes it back.
     */
    public function rate(Request $request, int $recipe): JsonResponse
    {
        $model = $this->find($recipe);
        $data = $request->validate(['rating' => ['present', 'nullable', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:2000']]);

        if ($data['rating'] === null) {
            $model->ratings()->where('user_id', $this->user()->id)->delete();
        } else {
            $model->rateBy($this->user(), (int) $data['rating'], $data['comment'] ?? null);
        }

        return $this->ok($this->state($model));
    }

    /**
     * Counts the recipe as cooked and says what that would use up; nothing leaves the pantry
     * before the member confirms it ({@see takeFromPantry()}).
     */
    public function cooked(Request $request, int $recipe): JsonResponse
    {
        $model = $this->find($recipe);
        $servings = $this->servings($request, $model);
        $model->markCooked();

        return $this->ok($this->state($model) + ['pantry' => Pantry::usage($model, $servings, $this->user(), $this->household()->id)]);
    }

    public function takeFromPantry(Request $request, int $recipe): JsonResponse
    {
        $household = $this->household();
        $model = $this->find($recipe);
        $restock = $request->boolean('restock');
        $low = Pantry::take(Pantry::usage($model, $this->servings($request, $model), $this->user(), $household->id), $household->id);

        if ($restock) {
            foreach ($low as $name) {
                ShoppingLists::add(MyLists::ownStandard($this->user(), $household->id), $name, null, $this->user()->id, ['note' => __('Pantry')]);
            }
        }

        return $this->ok(['low' => $low, 'restocked' => $restock ? count($low) : 0]);
    }

    /**
     * Chosen ingredients (their positions in "scaled"), counted for the servings, to a list.
     */
    public function toShopping(Request $request, int $recipe): JsonResponse
    {
        $model = $this->find($recipe);
        $data = $request->validate(['servings' => ['nullable', 'integer', 'between:1,99'], 'indexes' => ['required', 'array', 'min:1', 'max:200'], 'indexes.*' => ['integer', 'min:0'], 'list_id' => ['nullable', 'integer']]);
        $household = $this->household();
        $list = isset($data['list_id']) ? (MyLists::accepted($this->user(), $household->id, (int) $data['list_id']) ?? abort(404)) : MyLists::standard($this->user(), $household->id);
        $ingredients = $model->scaledIngredients($this->servings($request, $model));
        $added = 0;

        foreach (array_unique($data['indexes']) as $index) {
            $ingredient = $ingredients[(int) $index] ?? null;

            if ($ingredient && ! $ingredient['isSection']) {
                ShoppingLists::add($list, $ingredient['name'], trim($ingredient['amount'].' '.$ingredient['unit']) ?: null, $this->user()->id, ['note' => mb_substr($model->title, 0, 200)]);
                $added++;
            }
        }

        return $this->ok(['added' => $added, 'list' => $list->name]);
    }

    /**
     * The ingredients for a number of servings, and which of them the pantry covers.
     */
    public function ingredients(Request $request, int $recipe): JsonResponse
    {
        $model = $this->find($recipe);
        $servings = $this->servings($request, $model);
        $covered = Pantry::covered($model, $servings, $this->user(), $this->household()->id);
        $items = [];
        $standard = MyLists::standard($this->user(), $this->household()->id)->id;

        foreach ($model->scaledIngredients($servings) as $index => $row) {
            $items[] = ['name' => $row['name'], 'amount' => trim($row['amount'].' '.$row['unit']), 'section' => $row['isSection'], 'have' => in_array($index, $covered, true)];
        }

        return $this->ok([
            'servings' => $servings,
            'items' => $items,
            // The standard list first: the app chooses that one.
            'lists' => MyLists::shown($this->user(), $this->household()->id)->sortByDesc(fn (ShoppingList $list): bool => $list->id === $standard)->values()
                ->map(fn (ShoppingList $list): array => ['id' => $list->id, 'name' => MyLists::label($list, $this->household()->id), 'icon' => $list->icon])->all(),
        ]);
    }

    public function share(Request $request, int $recipe): JsonResponse
    {
        $model = $this->own($recipe);
        $data = $request->validate(['days' => ['present', 'nullable', 'integer', Rule::in([7, 30, 90])]]);

        if (! $model->public_token) {
            $model->public_token = Str::random(40);
        }

        $model->forceFill(['public_expires_at' => $this->linkExpiry($data['days'])])->save();

        return $this->ok($this->state($model));
    }

    public function unshare(int $recipe): JsonResponse
    {
        $model = $this->own($recipe);
        $model->update(['public_token' => null, 'public_expires_at' => null]);

        return $this->ok($this->state($model));
    }

    public function duplicate(int $recipe): JsonResponse
    {
        return $this->ok(['id' => $this->find($recipe)->duplicateFor($this->user(), $this->household()->id)->id], 201);
    }

    public function archive(int $recipe): JsonResponse
    {
        $model = $this->own($recipe);
        $model->update(['archived_at' => $model->isArchived() ? null : now()]);

        return $this->ok($this->state($model));
    }

    public function archived(): JsonResponse
    {
        return $this->ok(Recipe::query()->visibleTo($this->user(), $this->household()->id)->whereNotNull('archived_at')->orderBy('title')->get(['recipes.id', 'title', 'archived_at'])
            ->map(fn (Recipe $recipe): array => ['id' => $recipe->id, 'title' => $recipe->title])->all());
    }

    /**
     * A recipe that was only made for a week plan stays in the cookbook.
     */
    public function keep(int $recipe): JsonResponse
    {
        $model = $this->own($recipe);
        $model->keepPermanently();

        return $this->ok($this->state($model->refresh()));
    }

    private function servings(Request $request, Recipe $recipe): int
    {
        $given = $request->validate(['servings' => ['nullable', 'integer', 'between:1,99']])['servings'] ?? null;

        return (int) ($given ?? max(1, (int) $recipe->servings));
    }

    private function find(int $id): Recipe
    {
        return Recipe::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    /**
     * Recipes of another household shared with a group may be used, not changed.
     */
    private function own(int $id): Recipe
    {
        $recipe = $this->find($id);
        abort_unless($recipe->household_id === $this->household()->id, 403);

        return $recipe;
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Recipe $recipe): array
    {
        $own = $recipe->household_id === $this->household()->id;
        $mine = RecipeRating::where('recipe_id', $recipe->id)->where('user_id', $this->user()->id)->first();
        $ratings = [];

        foreach (RecipeRating::where('recipe_id', $recipe->id)->with('user')->latest('updated_at')->get() as $rating) {
            $ratings[] = ['name' => (string) $rating->user?->name, 'rating' => (int) $rating->rating, 'comment' => $rating->comment, 'mine' => $rating->user_id === $this->user()->id];
        }

        return [
            'id' => $recipe->id,
            'own' => $own,
            'favorite' => $recipe->favoritedBy()->whereKey($this->user()->id)->exists(),
            'average' => $recipe->averageRating(),
            'my_rating' => $mine?->rating,
            'my_comment' => $mine?->comment,
            'ratings' => $ratings,
            'cooked_count' => (int) $recipe->cooked_count,
            'last_cooked_at' => $recipe->last_cooked_at ? substr((string) $this->moment($recipe->last_cooked_at), 0, 10) : null,
            'archived' => $recipe->isArchived(),
            'temporary' => $recipe->expires_at !== null,
            'share_url' => $own ? $recipe->publicUrl() : null,
            'share_expires_at' => $own ? $this->moment($recipe->getAttribute('public_expires_at')) : null,
        ];
    }
}
