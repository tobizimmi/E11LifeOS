<?php

namespace App\Http\Controllers;

use App\Models\Recipe;
use App\Models\RecipeDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photo or PDF a recipe was read from, for the household it belongs to: neither public links nor
 * groups the recipe is shared with get to see it.
 */
class RecipeOriginalController extends Controller
{
    public function recipe(Request $request, int $recipe, int $index): StreamedResponse
    {
        $householdId = (int) $request->user()->currentHousehold()?->id;
        $model = Recipe::query()->visibleTo($request->user(), $householdId)->where('recipes.household_id', $householdId)->find($recipe) ?? abort(404);

        return $this->file($model->original_images, $index);
    }

    public function draft(Request $request, int $draft, int $index): StreamedResponse
    {
        $model = RecipeDraft::where('user_id', $request->user()->id)->find($draft) ?? abort(404);

        return $this->file($model->original_images, $index);
    }

    /**
     * @param  list<string>|null  $paths
     */
    private function file(?array $paths, int $index): StreamedResponse
    {
        $path = $paths[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk(Recipe::IMAGE_DISK)->exists($path), 404);

        return Storage::disk(Recipe::IMAGE_DISK)->response($path, null, [
            'Content-Type' => str_ends_with($path, '.pdf') ? 'application/pdf' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=2592000',
        ]);
    }
}
