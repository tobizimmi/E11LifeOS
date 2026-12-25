<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\RecipeCookbookController;
use App\Models\Cookbook;
use App\Models\Household;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Support\CookbookPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Mobile API: plans cookbooks – which recipes, in which chapters – and serves them as PDF.
 */
class CookbookController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok($this->books()->orderBy('id')->get(['id', 'title'])->map(fn (Cookbook $book): array => ['id' => $book->id, 'title' => $book->title])->all());
    }

    public function store(Request $request): JsonResponse
    {
        $title = trim((string) ($request->validate(['title' => ['nullable', 'string', 'max:80']])['title'] ?? ''));
        $book = Cookbook::create(['household_id' => $this->household()->id, 'user_id' => $this->user()->id, 'title' => $title ?: __('Our recipes'), 'settings' => CookbookPlan::clean([])]);

        return $this->ok($this->bookData($book), 201);
    }

    public function show(int $book): JsonResponse
    {
        return $this->ok($this->bookData($this->find($book)));
    }

    public function update(Request $request, int $book): JsonResponse
    {
        $model = $this->find($book);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:80'],
            'scope' => ['sometimes', 'string', 'max:110'],
            'group' => ['sometimes', 'in:'.implode(',', CookbookPlan::GROUPS)],
            'sort' => ['sometimes', 'in:'.implode(',', CookbookPlan::SORTS)],
            'intro' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'dividers' => ['sometimes', 'boolean'],
            'index' => ['sometimes', 'boolean'],
            'photos' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['title'])) {
            $model->title = trim($data['title']) ?: $model->title;
            unset($data['title']);
        }

        return $this->change($model, $data);
    }

    public function destroy(int $book): JsonResponse
    {
        return $this->deleted($this->find($book));
    }

    /**
     * An own chapter besides those of the grouping.
     */
    public function addChapter(Request $request, int $book): JsonResponse
    {
        $model = $this->find($book);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:80']])['name']);
        $settings = CookbookPlan::clean($model->settings ?? []);
        $key = 'own:'.Str::lower(Str::random(8));

        return $this->change($model, ['own' => [...$settings['own'], $key], 'names' => [$key => $name] + $settings['names']]);
    }

    /**
     * Rename, leave out or move a chapter.
     */
    public function updateChapter(Request $request, int $book, string $chapter): JsonResponse
    {
        $model = $this->find($book);
        $plan = $this->plan($model);
        abort_unless(isset($plan->names()[$chapter]), 404);
        $data = $request->validate(['name' => ['sometimes', 'nullable', 'string', 'max:80'], 'on' => ['sometimes', 'boolean'], 'move' => ['sometimes', 'in:up,down']]);
        $settings = $plan->settings;
        $changes = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            $names = array_diff_key($settings['names'], [$chapter => true]);
            $changes['names'] = $name === '' ? $names : [$chapter => $name] + $names;
        }

        if (isset($data['on'])) {
            $off = array_values(array_diff($settings['off'], [$chapter]));
            $changes['off'] = $data['on'] ? $off : [...$off, $chapter];
        }

        if (isset($data['move'])) {
            $keys = array_column($plan->chapters(), 'key');
            $at = array_search($chapter, $keys, true);
            $to = $at === false ? null : $at + ($data['move'] === 'up' ? -1 : 1);

            if ($to !== null && isset($keys[$to])) {
                [$keys[$at], $keys[$to]] = [$keys[$to], $keys[$at]];
                $changes['order'] = [$settings['group'] => $keys] + $settings['order'];
            }
        }

        return $this->change($model, $changes);
    }

    /**
     * Only own chapters go; their recipes return to where they belong.
     */
    public function destroyChapter(int $book, string $chapter): JsonResponse
    {
        $model = $this->find($book);
        $settings = CookbookPlan::clean($model->settings ?? []);
        abort_unless(in_array($chapter, $settings['own'], true), 404);

        return $this->change($model, [
            'own' => array_diff($settings['own'], [$chapter]),
            'names' => array_diff_key($settings['names'], [$chapter => true]),
            'moved' => array_filter($settings['moved'], fn (string $target): bool => $target !== $chapter),
        ]);
    }

    /**
     * Puts a recipe into another chapter, or leaves it out.
     */
    public function updateRecipe(Request $request, int $book, int $recipe): JsonResponse
    {
        $model = $this->find($book);
        $plan = $this->plan($model);
        $data = $request->validate(['chapter' => ['sometimes', 'required', 'string', 'max:40'], 'hidden' => ['sometimes', 'boolean']]);
        $changes = [];

        if (isset($data['chapter'])) {
            abort_unless(isset($plan->names()[$data['chapter']]), 404);
            $changes['moved'] = [$recipe => $data['chapter']] + $plan->settings['moved'];
        }

        if (isset($data['hidden'])) {
            $hidden = array_values(array_diff($plan->settings['hidden'], [$recipe]));
            $changes['hidden'] = $data['hidden'] ? [...$hidden, $recipe] : $hidden;
        }

        return $this->change($model, $changes);
    }

    public function pdf(Request $request, int $book, RecipeCookbookController $pdf): Response
    {
        $request->query->set('book', (string) $this->find($book)->id);

        return $pdf($request);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function change(Cookbook $book, array $changes): JsonResponse
    {
        $book->settings = CookbookPlan::clean($changes + CookbookPlan::clean($book->settings ?? []));
        $book->save();

        return $this->ok($this->bookData($book));
    }

    private function plan(Cookbook $book): CookbookPlan
    {
        return CookbookPlan::for($this->user(), $this->household()->id, $book->settings);
    }

    private function books(): mixed
    {
        return Cookbook::query()->where('user_id', $this->user()->id)->where('household_id', $this->household()->id);
    }

    private function find(int $id): Cookbook
    {
        return $this->books()->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function bookData(Cookbook $book): array
    {
        $plan = $this->plan($book);
        $recipes = $plan->recipes();
        $chapters = $plan->chapters($recipes);
        $title = fn (Recipe $recipe): array => ['id' => $recipe->id, 'title' => $recipe->title];
        $pairs = fn (array $labels): array => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($labels), array_values($labels));
        $scopes = ['all' => __('All recipes'), 'favorites' => __('Favorites')];

        foreach (RecipeCategory::where('household_id', $this->household()->id)->orderBy('position')->orderBy('name')->get() as $category) {
            $scopes['category:'.$category->id] = $category->name;
        }

        $scopes += [$plan->settings['scope'] => $plan->settings['scope'] === 'ids' ? __('Selected recipes') : '#'.Str::after($plan->settings['scope'], ':')];

        return [
            'id' => $book->id,
            'title' => $book->title,
            'settings' => array_intersect_key($plan->settings, array_flip(['scope', 'group', 'sort', 'intro', 'dividers', 'index', 'photos'])),
            'scopes' => $pairs($scopes),
            'groups' => $pairs(CookbookPlan::groupLabels()),
            'sorts' => $pairs(CookbookPlan::sortLabels()),
            'chapters' => array_map(fn (array $chapter): array => ['key' => $chapter['key'], 'title' => $chapter['title'], 'on' => $chapter['on'], 'own' => $chapter['own'], 'recipes' => $chapter['recipes']->map($title)->all()], $chapters),
            // Every chapter a recipe can be moved to, empty ones included.
            'targets' => $pairs(array_intersect_key($plan->settings['names'], $plan->names()) + $plan->names()),
            'hidden' => $recipes->whereIn('id', $plan->settings['hidden'])->map($title)->values()->all(),
            'count' => (int) collect($chapters)->where('on', true)->sum(fn (array $chapter): int => $chapter['recipes']->count()),
            'parts' => max(1, count($plan->parts())),
        ];
    }
}
