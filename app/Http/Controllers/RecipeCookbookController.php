<?php

namespace App\Http\Controllers;

use App\Models\Cookbook;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Support\CookbookPlan;
use App\Support\PdfTheme;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * A cookbook as PDF with cover, chapters and table of contents, in the design of the PDF editor:
 * a book planned in the builder (?book=), or simply the recipes of a filter or selection.
 */
class RecipeCookbookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $household = $user->currentHousehold();
        abort_if($household === null, 404);

        $book = $request->query('book') !== null ? Cookbook::where('user_id', $user->id)->where('household_id', $household->id)->findOrFail($request->integer('book')) : null;
        [$title, $settings] = $book ? [$book->title, $book->settings] : $this->fromFilter($request, $household->id);
        $plan = CookbookPlan::for($user, $household->id, $settings);
        $parts = $plan->parts();
        $part = max(1, $request->integer('part', 1));
        abort_unless(isset($parts[$part - 1]), 404);

        $theme = PdfTheme::for($household->id, 'general');
        $layout = PdfTheme::for($household->id, 'recipe');
        // Small square photos keep a book of many recipes light.
        $layout['photo'] = $layout['photo'] === 'none' || ! $plan->settings['photos'] ? 'none' : 'small';
        $chapters = collect($parts[$part - 1]);
        $recipes = $chapters->flatMap(fn (array $chapter) => $chapter['recipes']);

        $html = view('recipes.cookbook', [
            'title' => $title,
            'intro' => $plan->settings['intro'],
            'part' => count($parts) > 1 ? __('Part :part of :parts', ['part' => $part, 'parts' => count($parts)]) : null,
            'household' => $household,
            'theme' => $theme,
            'layout' => $layout,
            'dividers' => $plan->settings['dividers'],
            'index' => $plan->settings['index'] ? $recipes->sortBy(CookbookPlan::alphabetical(...))->values() : null,
            'cover' => $plan->settings['photos'] ? RecipePdfController::embeddedImage($recipes->firstWhere('image_path', '!=', null)?->image_path, 'large') : null,
            'count' => $recipes->count(),
            'chapters' => $chapters,
            'page' => fn (Recipe $recipe): array => [
                'recipe' => $recipe,
                'servings' => $recipe->servings,
                'ingredients' => $recipe->scaledIngredients($recipe->servings),
                'steps' => $recipe->steps(),
                'nutrition' => $recipe->nutritionValues(),
                'image' => $layout['photo'] === 'none' ? null : RecipePdfController::embeddedImage($recipe->image_path, 'small', 400),
            ],
        ])->render();

        $pdf = PdfTheme::render($html, $household->id, $layout['paper'], pageNumbers: true);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug(__('Cookbook').' '.$title, '-', 'de') ?: 'kochbuch').(count($parts) > 1 ? '-'.$part : '').'.pdf"',
        ]);
    }

    /**
     * The recipes of a category, tag, the favorites or "ids=1,2,3", without chapters.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function fromFilter(Request $request, int $householdId): array
    {
        $ids = array_values(array_filter(array_map(intval(...), explode(',', (string) $request->query('ids', '')))));
        $category = ctype_digit((string) $request->query('category')) ? RecipeCategory::where('household_id', $householdId)->find((int) $request->query('category')) : null;
        $tag = trim((string) $request->query('tag', ''));

        [$title, $scope] = match (true) {
            $ids !== [] => [__('Selected recipes'), 'ids'],
            $category !== null => [$category->name, 'category:'.$category->id],
            $tag !== '' => ['#'.$tag, 'tag:'.$tag],
            $request->boolean('favorites') => [__('Favorites'), 'favorites'],
            default => [__('Our recipes'), 'all'],
        };

        return [mb_substr(trim((string) $request->query('title', '')) ?: $title, 0, 80), ['scope' => $scope, 'ids' => $ids, 'group' => 'none']];
    }
}
