<?php

namespace App\Support;

use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The structure of a cookbook PDF: which recipes, sorted into chapters by category, meal, time or
 * difficulty, or into the member's own. Chapters can be ordered, renamed and left out, single recipes
 * moved or left out. Everything else follows the recipes, so new ones land in the right chapter.
 *
 * @phpstan-type Settings array{scope: string, ids: list<int>, group: string, sort: string, intro: string, dividers: bool, index: bool, photos: bool, order: array<string, list<string>>, names: array<string, string>, off: list<string>, own: list<string>, moved: array<int, string>, hidden: list<int>}
 * @phpstan-type Chapter array{key: string, name: string, title: string, color: ?string, on: bool, own: bool, recipes: Collection<int, Recipe>}
 */
class CookbookPlan
{
    /** One PDF renders this many recipes on the server; a larger book comes in several parts. */
    public const PER_PART = 60;

    public const GROUPS = ['category', 'meal', 'time', 'difficulty', 'none'];

    public const SORTS = ['title', 'time', 'rating', 'newest'];

    public const REST = 'other';

    private const MOST_OWN = 30;

    /**
     * @param  Settings  $settings
     */
    private function __construct(public readonly array $settings, private readonly User $user, private readonly int $householdId) {}

    /**
     * @param  array<string, mixed>|null  $settings
     */
    public static function for(User $user, int $householdId, ?array $settings): self
    {
        return new self(self::clean($settings ?? []), $user, $householdId);
    }

    /**
     * Only known settings with allowed values.
     *
     * @param  array<string, mixed>  $values
     * @return Settings
     */
    public static function clean(array $values): array
    {
        $list = fn (string $key): array => is_array($values[$key] ?? null) ? $values[$key] : [];
        $ids = fn (string $key): array => array_values(array_unique(array_filter(array_map(fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $list($key)))));
        $keys = fn (array $given): array => array_values(array_unique(array_filter($given, fn (mixed $key): bool => is_string($key) && preg_match('/^[a-z0-9:]{1,40}$/', $key) === 1)));
        $scope = is_string($values['scope'] ?? null) && preg_match('/^(?:all|favorites|ids|category:\d+|tag:.{1,100})$/u', $values['scope']) ? $values['scope'] : 'all';

        return [
            'scope' => $scope,
            'ids' => $ids('ids'),
            'group' => in_array($values['group'] ?? null, self::GROUPS, true) ? $values['group'] : 'category',
            'sort' => in_array($values['sort'] ?? null, self::SORTS, true) ? $values['sort'] : 'title',
            'intro' => mb_substr(trim(is_string($values['intro'] ?? null) ? $values['intro'] : ''), 0, 1000),
            'dividers' => (bool) ($values['dividers'] ?? true),
            'index' => (bool) ($values['index'] ?? true),
            'photos' => (bool) ($values['photos'] ?? true),
            'order' => array_map($keys, array_filter(array_intersect_key($list('order'), array_flip(self::GROUPS)), is_array(...))),
            'names' => array_filter(array_map(fn (mixed $name): string => is_string($name) ? mb_substr(trim($name), 0, 80) : '', $list('names')), fn (string $name): bool => $name !== ''),
            'off' => $keys($list('off')),
            'own' => array_slice($keys($list('own')), 0, self::MOST_OWN),
            'moved' => array_filter($list('moved'), fn (mixed $key, int|string $id): bool => is_string($key) && (int) $id > 0, ARRAY_FILTER_USE_BOTH),
            'hidden' => $ids('hidden'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function groupLabels(): array
    {
        return ['category' => __('Categories'), 'meal' => __('Meals'), 'time' => __('Cooking time'), 'difficulty' => __('Difficulty'), 'none' => __('Own chapters only')];
    }

    /**
     * @return array<string, string>
     */
    public static function sortLabels(): array
    {
        return ['title' => __('A–Z'), 'time' => __('Quickest first'), 'rating' => __('Best rated'), 'newest' => __('Newest first')];
    }

    /**
     * What the member may see of the chosen recipes, in the order of the chapters.
     *
     * @return Collection<int, Recipe>
     */
    public function recipes(): Collection
    {
        [$scope, $value] = array_pad(explode(':', $this->settings['scope'], 2), 2, '');

        $recipes = Recipe::query()->visibleTo($this->user, $this->householdId)->cookbook()->whereNull('archived_at')
            ->with('categories', 'tags')->withAvg('ratings', 'rating')
            ->when($scope === 'ids', fn ($query) => $query->whereIn('recipes.id', $this->settings['ids']))
            ->when($scope === 'category', fn ($query) => $query->whereHas('categories', fn ($categories) => $categories->whereKey((int) $value)))
            ->when($scope === 'tag', fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->where('name', $value)))
            ->when($scope === 'favorites', fn ($query) => $query->whereHas('favoritedBy', fn ($users) => $users->whereKey($this->user->id)))
            ->get()->sortBy(self::alphabetical(...));

        return match ($this->settings['sort']) {
            'time' => $recipes->sortBy(fn (Recipe $recipe): int => $recipe->totalTime() ?: PHP_INT_MAX),
            'rating' => $recipes->sortByDesc(fn (Recipe $recipe): float => (float) $recipe->getAttribute('ratings_avg_rating')),
            'newest' => $recipes->sortByDesc('id'),
            default => $recipes,
        };
    }

    public static function alphabetical(Recipe $recipe): string
    {
        return Str::ascii(mb_strtolower($recipe->title));
    }

    /**
     * All chapters with a recipe, and the member's own even while empty; left-out ones have `on` false.
     *
     * @param  Collection<int, Recipe>|null  $recipes
     * @return list<Chapter>
     */
    public function chapters(?Collection $recipes = null): array
    {
        $names = $this->names();
        $filled = ($recipes ?? $this->recipes())->reject(fn (Recipe $recipe): bool => in_array($recipe->id, $this->settings['hidden'], true))
            ->groupBy(function (Recipe $recipe) use ($names): string {
                $moved = $this->settings['moved'][$recipe->id] ?? null;

                return $moved !== null && isset($names[$moved]) ? $moved : $this->chapterOf($recipe, $names);
            });

        $order = array_values(array_intersect($this->settings['order'][$this->settings['group']] ?? [], array_keys($names)));
        $colors = $this->settings['group'] === 'category' ? RecipeCategory::where('household_id', $this->householdId)->get()->mapWithKeys(fn (RecipeCategory $category): array => ['c'.$category->id => $category->displayColor()]) : collect();
        $chapters = [];

        foreach ([...$order, ...array_diff(array_keys($names), $order)] as $key) {
            $own = in_array($key, $this->settings['own'], true);

            if ($filled->has($key) || $own) {
                $chapters[] = [
                    'key' => $key, 'name' => $names[$key], 'title' => $this->settings['names'][$key] ?? $names[$key],
                    'color' => $colors->get($key), 'on' => ! in_array($key, $this->settings['off'], true), 'own' => $own, 'recipes' => $filled->get($key, new Collection)->values(),
                ];
            }
        }

        return $chapters;
    }

    /**
     * What goes into the PDF, cut into parts the server can render.
     *
     * @return list<list<array{title: ?string, color: ?string, recipes: Collection<int, Recipe>}>>
     */
    public function parts(): array
    {
        $chapters = array_values(array_filter($this->chapters(), fn (array $chapter): bool => $chapter['on'] && $chapter['recipes']->isNotEmpty()));
        // A single chapter nobody named is no structure: the book then just lists its recipes.
        $plain = count($chapters) === 1 && ! isset($this->settings['names'][$chapters[0]['key']]) && $chapters[0]['key'] === self::REST;
        $parts = [];
        $part = [];
        $room = self::PER_PART;

        foreach ($chapters as $chapter) {
            $left = $chapter['recipes'];

            while ($left->isNotEmpty()) {
                $part[] = ['title' => $plain ? null : $chapter['title'], 'color' => $chapter['color'], 'recipes' => $left->take($room)->values()];
                $room -= $left->take($room)->count();
                $left = $left->skip($part[array_key_last($part)]['recipes']->count())->values();

                if ($room === 0) {
                    $parts[] = $part;
                    [$part, $room] = [[], self::PER_PART];
                }
            }
        }

        return $part === [] ? $parts : [...$parts, $part];
    }

    /**
     * Every chapter of the grouping in its natural order, then the member's own and the rest.
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        $names = match ($this->settings['group']) {
            'category' => RecipeCategory::where('household_id', $this->householdId)->orderBy('position')->orderBy('name')->get()->mapWithKeys(fn (RecipeCategory $category): array => ['c'.$category->id => $category->name])->all(),
            'meal' => ['breakfast' => __('Breakfast'), 'main' => __('Main dishes'), 'lunch' => __('Lunch'), 'dinner' => __('Dinner'), 'side' => __('Sides & dips'), 'snack' => __('Snacks & sweets')],
            'time' => ['quick' => __('Up to 30 minutes'), 'medium' => __('30 to 60 minutes'), 'long' => __('More than an hour')],
            'difficulty' => ['easy' => __('Easy'), 'medium' => __('Medium'), 'hard' => __('Hard')],
            default => [],
        };

        foreach ($this->settings['own'] as $key) {
            $names[$key] = $this->settings['names'][$key] ?? __('New chapter');
        }

        return $names + [self::REST => $names === [] ? __('All recipes') : __('More recipes')];
    }

    /**
     * @param  array<string, string>  $names
     */
    private function chapterOf(Recipe $recipe, array $names): string
    {
        $time = (int) $recipe->totalTime();
        $meals = $this->settings['group'] === 'meal' ? RecipeMeals::of($recipe) : [];

        $key = match ($this->settings['group']) {
            // A recipe is printed once: in the first of its categories.
            'category' => collect(array_keys($names))->first(fn (string $key): bool => $recipe->categories->contains(fn (RecipeCategory $category): bool => 'c'.$category->id === $key)),
            'meal' => match (true) {
                in_array('breakfast', $meals, true) => 'breakfast',
                in_array('lunch', $meals, true) && in_array('dinner', $meals, true) => 'main',
                default => $meals[0] ?? null,
            },
            'time' => match (true) {
                $time === 0 => null,
                $time <= 30 => 'quick',
                $time <= 60 => 'medium',
                default => 'long',
            },
            'difficulty' => $recipe->difficulty,
            default => null,
        };

        return $key !== null && isset($names[$key]) ? $key : self::REST;
    }
}
