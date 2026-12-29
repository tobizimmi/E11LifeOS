<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\RecipeNote;
use App\Models\RecipeRevision;
use App\Support\IngredientLines;
use App\Support\InstagramPostReader;
use App\Support\RecipeAi;
use App\Support\RecipeAiException;
use App\Support\RecipeHistory;
use App\Support\RecipeImporter;
use App\Support\RecipeMeals;
use App\Support\RecipeOriginals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Mobile API for recipes: browse the household's recipes, open one with its ingredients and
 * steps, and create/edit/delete recipes. Gated by the "recipes" addon.
 */
class RecipeController extends ApiController
{
    public function index(): JsonResponse
    {
        $recipes = Recipe::query()
            ->visibleTo($this->user(), $this->household()->id)
            ->whereNull('archived_at')
            ->with(['categories:id,name', 'favoritedBy' => fn ($query) => $query->whereKey($this->user()->id)->select('users.id')])
            ->withAvg('ratings', 'rating')
            ->orderBy('title')
            ->get()
            ->map(fn (Recipe $recipe): array => $this->listData($recipe) + ['favorite' => $recipe->favoritedBy->isNotEmpty(), 'average' => $recipe->getAttribute('ratings_avg_rating') !== null ? round((float) $recipe->getAttribute('ratings_avg_rating'), 1) : null])
            ->all();

        return $this->ok($recipes);
    }

    public function show(Recipe $recipe): JsonResponse
    {
        abort_unless(
            Recipe::query()->visibleTo($this->user(), $this->household()->id)->whereKey($recipe->id)->exists(),
            404,
        );

        $recipe->load('categories:id,name');

        return $this->ok($this->detailData($recipe));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatedRecipe($request, creating: true);
        $categoryIds = $this->categoryIds($data);
        unset($data['category_ids']);

        $recipe = new Recipe($this->withRows($data));
        $recipe->household_id = $this->household()->id;
        $recipe->created_by = $this->user()->id;
        $recipe->save();
        if ($categoryIds !== null) {
            $recipe->categories()->sync($categoryIds);
        }

        $recipe->load('categories:id,name');

        return $this->ok($this->detailData($recipe), 201);
    }

    public function update(Request $request, Recipe $recipe): JsonResponse
    {
        $this->authorizeOwn($recipe);

        $data = $this->validatedRecipe($request, creating: false);
        $categoryIds = $this->categoryIds($data);
        unset($data['category_ids']);

        // Lists the app only sent back as it had got them are not its change.
        $known = (array) $request->input('_known', []);
        $data = array_filter($data, fn (mixed $value, string $field): bool => ! in_array($field, ['ingredients', 'instructions'], true) || ! array_key_exists($field, $known) || $known[$field] !== $value, ARRAY_FILTER_USE_BOTH);

        $recipe->fill($this->withRows($data, $recipe));
        $recipe->save();
        if ($categoryIds !== null) {
            $recipe->categories()->sync($categoryIds);
        }

        $recipe->load('categories:id,name');

        return $this->ok($this->detailData($recipe));
    }

    /**
     * Nutrition values per serving: what the original page states, or an estimate by the AI.
     */
    public function nutrition(Request $request, Recipe $recipe, RecipeImporter $importer, RecipeAi $ai): JsonResponse
    {
        $this->authorizeOwn($recipe);
        $from = $request->validate(['from' => ['required', 'in:page,ai']])['from'];
        abort_if($from === 'page' && blank($recipe->source_url), 404);

        try {
            $nutrition = $from === 'page' ? $importer->nutritionFromUrl((string) $recipe->source_url) : $ai->estimateNutrition($recipe) + ['estimated' => true];
        } catch (RecipeAiException $exception) {
            throw ValidationException::withMessages(['from' => $exception->getMessage()]);
        } catch (Throwable) {
            throw ValidationException::withMessages(['from' => __('The page could not be loaded.')]);
        }

        if ($nutrition === []) {
            throw ValidationException::withMessages(['from' => __('The original page states no nutrition values per serving.')]);
        }

        $recipe->update(['nutrition' => $nutrition]);

        return $this->ok($this->detailData($recipe->load('categories:id,name')));
    }

    /**
     * The states before the last changes, newest first.
     */
    public function revisions(Recipe $recipe): JsonResponse
    {
        $this->authorizeOwn($recipe);

        return $this->ok($recipe->revisions()->with('user:id,name')->get()->map(fn (RecipeRevision $revision): array => [
            'id' => $revision->id,
            'title' => $revision->title(),
            'description' => $revision->data['description'] ?? null,
            'ingredients' => $revision->ingredientLines(),
            'steps' => $revision->steps(),
            'name' => $revision->user?->name,
            'created_at' => $this->moment($revision->created_at),
        ])->all());
    }

    public function restore(Recipe $recipe, int $revision): JsonResponse
    {
        $this->authorizeOwn($recipe);
        RecipeHistory::restore($recipe, $recipe->revisions()->findOrFail($revision));

        return $this->ok($this->detailData($recipe->refresh()->load('categories:id,name')));
    }

    public function addNote(Request $request, Recipe $recipe): JsonResponse
    {
        $this->authorizeRecipe($recipe);
        $body = $request->validate(['body' => ['required', 'string', 'max:5000']])['body'];

        return $this->ok($this->noteData($recipe->notes()->create(['user_id' => $this->user()->id, 'body' => trim($body)])), 201);
    }

    public function updateNote(Request $request, Recipe $recipe, RecipeNote $note): JsonResponse
    {
        $this->authorizeNote($recipe, $note);
        $note->update(['body' => trim($request->validate(['body' => ['required', 'string', 'max:5000']])['body'])]);

        return $this->ok($this->noteData($note));
    }

    public function destroyNote(Recipe $recipe, RecipeNote $note): JsonResponse
    {
        $this->authorizeNote($recipe, $note);

        return $this->deleted($note);
    }

    /**
     * Notes of others do not exist for this member.
     */
    private function authorizeNote(Recipe $recipe, RecipeNote $note): void
    {
        $this->authorizeRecipe($recipe);
        abort_unless($note->recipe_id === $recipe->id && $note->user_id === $this->user()->id, 404);
    }

    /**
     * @return array{id: int, body: string, created_at: ?string}
     */
    private function noteData(RecipeNote $note): array
    {
        return ['id' => $note->id, 'body' => $note->body, 'created_at' => $note->created_at?->toIso8601String()];
    }

    public function destroy(Recipe $recipe): JsonResponse
    {
        $this->authorizeOwn($recipe);
        // Its photo is gone with it, so there is no way back.
        $recipe->delete();

        return $this->ok();
    }

    /**
     * Serves the recipe's cover image (token-authenticated; the app sends the Bearer header).
     */
    public function image(Recipe $recipe): StreamedResponse
    {
        $this->authorizeRecipe($recipe);

        $path = $recipe->image_path;
        abort_unless(is_string($path) && $path !== '' && Storage::disk(Recipe::IMAGE_DISK)->exists($path), 404);

        return Storage::disk(Recipe::IMAGE_DISK)->response($path, null, ['Cache-Control' => 'private, max-age=2592000']);
    }

    /**
     * The app sends lines; kept are amount, unit and name, which the shopping list and pantry need.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withRows(array $data, ?Recipe $recipe = null): array
    {
        return isset($data['ingredients']) ? ['ingredients' => IngredientLines::rows($data['ingredients'], $recipe->ingredients ?? [])] + $data : $data;
    }

    /**
     * Recipes of another household shared with a group may be used, not changed or deleted.
     */
    private function authorizeOwn(Recipe $recipe): void
    {
        $this->authorizeRecipe($recipe);
        abort_unless($recipe->household_id === $this->household()->id, 403);
    }

    /**
     * Only recipes the member can see.
     */
    private function authorizeRecipe(Recipe $recipe): void
    {
        abort_unless(
            Recipe::query()->visibleTo($this->user(), $this->household()->id)->whereKey($recipe->id)->exists(),
            404,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedRecipe(Request $request, bool $creating): array
    {
        return $request->validate([
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'servings' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
            'prep_time' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'cook_time' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'difficulty' => ['sometimes', 'nullable', 'in:easy,medium,hard'],
            'ingredients' => ['sometimes', 'nullable', 'array', 'max:200'],
            'ingredients.*' => ['string', 'max:500'],
            'instructions' => ['sometimes', 'nullable', 'array', 'max:100'],
            'instructions.*' => ['string', 'max:5000'],
            'meal_types' => ['sometimes', 'nullable', 'array'],
            'meal_types.*' => [Rule::in(RecipeMeals::TYPES)],
            'category_ids' => ['sometimes', 'nullable', 'array'],
            'category_ids.*' => ['integer'],
        ]);
    }

    /**
     * Category ids from the request, limited to the household's own categories (null = not sent).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, int>|null
     */
    private function categoryIds(array $data): ?array
    {
        if (! array_key_exists('category_ids', $data)) {
            return null;
        }

        /** @var array<int, int> $ids */
        $ids = (array) ($data['category_ids'] ?? []);

        return RecipeCategory::where('household_id', $this->household()->id)->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function detailData(Recipe $recipe): array
    {
        return $this->listData($recipe) + [
            'ingredients' => IngredientLines::rows($recipe->ingredients ?? []),
            'instructions' => $recipe->instructions ?? [],
            'nutrition' => $recipe->nutrition,
            // Private: only the member's own notes.
            'notes' => $recipe->notes()->where('user_id', $this->user()->id)->latest('id')->get()->map($this->noteData(...))->all(),
            // The original page can be asked for its values; an Instagram post has none.
            'nutrition_source' => filled($recipe->source_url) && ($recipe->nutritionValues() === [] || data_get($recipe->nutrition, 'estimated')) && ! InstagramPostReader::isInstagram((string) $recipe->source_url),
            'nutrition_ai' => RecipeAi::isConfigured() && ($recipe->ingredients ?? []) !== [],
            // The photos or the PDF it was read from, only in the household that uploaded them.
            'originals' => $recipe->household_id === $this->household()->id
                ? array_map(fn (array $original): array => ['pdf' => $original['pdf'], 'path' => '/recipes/'.$recipe->id.'/originals/'.$original['index']], RecipeOriginals::of($recipe)) : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listData(Recipe $recipe): array
    {
        return [
            'id' => $recipe->id,
            'title' => $recipe->title,
            'description' => $recipe->description,
            'image_url' => $recipe->imageUrl(),
            'image_path' => $recipe->image_path ? '/recipes/'.$recipe->id.'/image' : null,
            'prep_time' => $recipe->prep_time,
            'cook_time' => $recipe->cook_time,
            'total_time' => $recipe->totalTime(),
            'servings' => $recipe->servings,
            'difficulty' => $recipe->difficulty,
            // What the member chose (null = nothing) and what the app goes by.
            'meal_types' => $recipe->meal_types,
            'suits' => array_map(fn (string $type): array => ['key' => $type, 'label' => RecipeMeals::label($type)], RecipeMeals::of($recipe)),
            'cooked_count' => (int) $recipe->cooked_count,
            'categories' => $recipe->categories->pluck('name')->all(),
            'category_ids' => $recipe->categories->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        ];
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
