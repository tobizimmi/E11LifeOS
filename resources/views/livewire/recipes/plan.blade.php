<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Support\ShoppingLists;
use App\Support\MealSuggestions;
use App\Support\RecipeMeals;
use App\Support\ShoppingIngredients;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /**
     * Any date of the shown week (Y-m-d); empty = this week.
     */
    #[Url(except: '')]
    public string $week = '';

    /**
     * Day the add dialog is open for (Y-m-d), null = closed.
     */
    public ?string $addingDate = null;

    /**
     * ID of the entry being edited in the dialog, null = it is in "add" mode.
     */
    public ?int $editingId = null;

    /**
     * Whether the entry being edited is linked to a recipe (the link itself cannot be changed here).
     */
    public bool $editingHasRecipe = false;

    /** Meal of the entry; empty while the dialog still asks for it. */
    public string $addingMealType = '';

    /** Recipe dropped on a day that waits for its meal and servings. */
    public ?int $pendingRecipeId = null;

    /**
     * The entry removed last, for "Undo".
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $removedEntry = null;

    /**
     * The entry moved last, for "Undo".
     *
     * @var array{id: int, date: string}|null
     */
    #[Locked]
    public ?array $movedEntry = null;

    /** Which course the week-suggestion fills (breakfast, lunch, dinner, snack). */
    public string $suggestMealType = 'dinner';

    public string $recipeSearch = '';

    public string $customTitle = '';

    public ?int $addingServings = null;

    public bool $addingPrivate = false;

    public bool $choosingShopping = false;

    public ?int $shoppingListId = null;

    /**
     * Indexes of the combined week ingredients that go onto the shopping list.
     *
     * @var array<int, int>
     */
    public array $selectedShopping = [];

    /**
     * Suggested dinners for the free days of the week, by date.
     *
     * @var array<string, array{id: int, reasons: list<string>}>
     */
    public array $suggestions = [];

    private function weekStart(): Carbon
    {
        try {
            $date = $this->week !== '' ? Carbon::createFromFormat('!Y-m-d', $this->week) : null;
        } catch (Throwable) {
            $date = null;
        }

        return ($date ?: today())->startOfWeek(Carbon::MONDAY);
    }

    public function changeWeek(int $offset): void
    {
        $start = $this->weekStart()->addWeeks($offset);
        $this->week = $start->isSameDay(today()->startOfWeek(Carbon::MONDAY)) ? '' : $start->toDateString();
        $this->choosingShopping = false;
    }

    /**
     * Opens the dialog; without a meal it asks for meal and servings first.
     */
    public function startAdding(string $date, string $mealType = ''): void
    {
        $this->resetValidation();
        $this->reset('recipeSearch', 'customTitle', 'addingPrivate', 'editingId', 'editingHasRecipe', 'pendingRecipeId');
        $this->addingDate = Carbon::parse($date)->toDateString();
        $this->addingMealType = in_array($mealType, MealPlan::MEAL_TYPES, true) ? $mealType : '';
        // The servings chosen last are usually right again; before the first time the recipe decides.
        $this->addingServings = MealPlan::where('household_id', $this->householdId)->where('created_by', Auth::id())
            ->whereNotNull('recipe_id')->latest('id')->value('servings');
    }

    /**
     * Answers "which meal?": a dropped recipe is planned at once, otherwise the recipes follow.
     */
    public function chooseMeal(string $mealType): void
    {
        $this->addingMealType = $mealType;
        $this->validateSlot();

        if ($this->pendingRecipeId) {
            $this->addRecipe($this->pendingRecipeId);
        }
    }

    public function changeServings(int $step): void
    {
        $this->addingServings = max(1, min(99, ($this->addingServings ?: 1) + $step));
    }

    /**
     * Opens the dialog in "edit" mode, pre-filled with the entry's current values.
     */
    public function startEditing(int $id): void
    {
        $entry = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($id);

        $this->resetValidation();
        $this->reset('recipeSearch', 'pendingRecipeId');
        $this->editingId = $entry->id;
        $this->editingHasRecipe = $entry->recipe_id !== null;
        $this->addingDate = $entry->date->toDateString();
        $this->addingMealType = $entry->meal_type;
        $this->addingServings = $entry->servings;
        $this->addingPrivate = $entry->isPrivate();
        $this->customTitle = $entry->recipe_id ? '' : $entry->title;
    }

    public function cancelAdding(): void
    {
        $this->addingDate = null;
        $this->editingId = null;
        $this->editingHasRecipe = false;
        $this->pendingRecipeId = null;
    }

    private function validateSlot(): void
    {
        $this->validate([
            'addingDate' => ['required', 'date'],
            'addingMealType' => ['required', Rule::in(MealPlan::MEAL_TYPES)],
            'addingServings' => ['nullable', 'integer', 'min:1', 'max:99'],
        ]);
    }

    public function addRecipe(int $recipeId): void
    {
        $this->validateSlot();

        $recipe = Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($recipeId);

        MealPlan::create([
            'household_id' => $this->householdId,
            'created_by' => Auth::id(),
            'visibility' => $recipe->isPrivate() || $this->addingPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'date' => $this->addingDate,
            'meal_type' => $this->addingMealType,
            'recipe_id' => $recipe->id,
            'title' => $recipe->title,
            'servings' => $this->addingServings ?: $recipe->servings,
        ]);

        $this->cancelAdding();
    }

    /**
     * Free-text entry, e.g. "Leftovers" or "Eating out".
     */
    public function addCustom(): void
    {
        $this->validateSlot();
        $this->validate(['customTitle' => ['required', 'string', 'max:500']]);

        MealPlan::create([
            'household_id' => $this->householdId,
            'created_by' => Auth::id(),
            'visibility' => $this->addingPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
            'date' => $this->addingDate,
            'meal_type' => $this->addingMealType,
            'title' => trim($this->customTitle),
            'servings' => $this->addingServings,
        ]);

        $this->addingDate = null;
    }

    public function removeEntry(int $id): void
    {
        $entry = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($id);
        $this->removedEntry = ['date' => $entry->date->toDateString()] + $entry->only(['created_by', 'visibility', 'meal_type', 'recipe_id', 'title', 'servings', 'note']);
        $entry->delete();
        $this->cancelAdding();

        $this->dispatch('toast', message: __('Removed: :title', ['title' => Str::limit($entry->title, 40)]), action: ['label' => __('Undo'), 'event' => 'meal-undo']);
    }

    #[On('meal-undo')]
    public function undoRemove(): void
    {
        if ($this->removedEntry) {
            MealPlan::create(['household_id' => $this->householdId] + $this->removedEntry);
            $this->removedEntry = null;
        }
    }

    /**
     * Saves changes to an existing entry: date, meal type, servings and – for free-text entries –
     * the title and its privacy. A linked recipe itself cannot be swapped here; remove and re-add
     * the entry for that.
     */
    public function saveEdit(): void
    {
        $this->validateSlot();

        $entry = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->editingId);

        $attributes = [
            'date' => $this->addingDate,
            'meal_type' => $this->addingMealType,
            'servings' => $this->addingServings,
        ];

        if (! $entry->recipe_id) {
            $this->validate(['customTitle' => ['required', 'string', 'max:500']]);
            $attributes['title'] = trim($this->customTitle);
            $attributes['visibility'] = $this->addingPrivate ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED;
        }

        $entry->update($attributes);

        $this->addingDate = null;
        $this->editingId = null;
        $this->editingHasRecipe = false;
    }

    /**
     * Drag & drop between days: keeps the meal type, only the day changes.
     */
    public function moveEntry(int $id, string $date): void
    {
        $entry = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($id);

        try {
            $day = Carbon::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            // Ignore malformed dates from the client.
            return;
        }

        if ($entry->date->isSameDay($day)) {
            return;
        }

        $this->movedEntry = ['id' => $entry->id, 'date' => $entry->date->toDateString()];
        $entry->update(['date' => $day]);
        $this->dispatch('toast', message: __('Moved to :day.', ['day' => $day->translatedFormat('l')]), action: ['label' => __('Undo'), 'event' => 'meal-move-undo']);
    }

    #[On('meal-move-undo')]
    public function undoMove(): void
    {
        if ($this->movedEntry) {
            MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->movedEntry['id'])->update(['date' => $this->movedEntry['date']]);
            $this->movedEntry = null;
        }
    }

    /**
     * A recipe dragged from the strip onto a day: the dialog asks for the meal, its usual servings are set.
     */
    public function dropRecipe(int $recipeId, string $date): void
    {
        $recipe = Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($recipeId);

        try {
            $day = Carbon::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            return;
        }

        $this->startAdding($day->toDateString());
        $this->pendingRecipeId = $recipe->id;
        $this->addingServings = $recipe->servings;
    }

    /**
     * Leftovers of a meal for lunch the next day (no recipe, so nothing lands on the shopping list twice).
     */
    public function planLeftovers(int $id): void
    {
        $entry = MealPlan::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($id);

        MealPlan::create([
            'household_id' => $this->householdId,
            'created_by' => Auth::id(),
            'visibility' => $entry->visibility,
            'date' => $entry->date->copy()->addDay(),
            'meal_type' => 'lunch',
            'title' => __('Leftovers: :title', ['title' => $entry->recipe?->title ?? $entry->title]),
            'note' => 'leftovers',
        ]);
        $this->cancelAdding();

        $this->dispatch('toast', message: __('Leftovers planned for tomorrow.'));
    }

    /**
     * Ingredients of all planned recipes of the week, scaled and combined.
     *
     * @return array<int, array{name: string, quantity: string, recipes: array<int, string>}>
     */
    private function weekIngredients(): array
    {
        $lines = [];

        foreach ($this->entriesOfWeek->whereNotNull('recipe') as $entry) {
            foreach ($entry->recipe->scaledIngredients($entry->servings) as $ingredient) {
                if (! $ingredient['isSection']) {
                    $lines[] = $ingredient + ['recipe' => $entry->recipe->title];
                }
            }
        }

        return ShoppingIngredients::combine($lines);
    }

    /**
     * Pre-selects what is not in the pantry yet.
     */
    public function chooseShopping(): void
    {
        $stock = MealSuggestions::pantry(Auth::user(), (int) $this->householdId)['stock'];
        $this->selectedShopping = array_keys(array_filter($this->weekIngredients(), fn (array $ingredient) => ! MealSuggestions::inStock($ingredient['name'], $stock)));
        $this->shoppingListId ??= \App\Support\Shopping\MyLists::standard(Auth::user(), (int) $this->householdId)->id;
        $this->choosingShopping = true;
    }

    // ── Suggestions ──────────────────────────────────────────────────────

    /**
     * Suggests a recipe for the chosen course on every day of the shown week (from today) that has
     * none of that course yet.
     */
    public function suggestWeek(): void
    {
        if (! in_array($this->suggestMealType, MealPlan::MEAL_TYPES, true)) {
            $this->suggestMealType = 'dinner';
        }

        $planned = $this->entriesOfWeek->where('meal_type', $this->suggestMealType)->map(fn (MealPlan $entry) => $entry->date->toDateString())->all();
        $dates = collect(range(0, 6))->map(fn (int $offset) => $this->weekStart()->addDays($offset)->toDateString())
            ->filter(fn (string $date) => $date >= today()->toDateString() && ! in_array($date, $planned, true))
            ->values()->all();

        $this->suggestions = $this->toSuggestionState(MealSuggestions::forDates(Auth::user(), (int) $this->householdId, $dates, mealType: $this->suggestMealType, busy: $this->busy($dates)));

        if ($this->suggestions === []) {
            $this->dispatch('toast', message: $dates === []
                ? __('Every day of this week already has a :meal.', ['meal' => MealPlan::mealTypeLabel($this->suggestMealType)])
                : __('No recipe suits this meal yet. You choose the meal when editing a recipe.'));
        }
    }

    /**
     * Full evenings only matter for dinner.
     *
     * @param  list<string>  $dates
     * @return list<string>
     */
    private function busy(array $dates): array
    {
        return $this->suggestMealType === 'dinner' ? MealSuggestions::busyEvenings(Auth::user(), (int) $this->householdId, $dates) : [];
    }

    public function rerollSuggestion(string $date): void
    {
        abort_unless(array_key_exists($date, $this->suggestions), 404);

        $other = MealSuggestions::forDates(Auth::user(), (int) $this->householdId, [$date], array_column($this->suggestions, 'id'), $this->suggestMealType, $this->busy([$date]));

        if ($other !== []) {
            $this->suggestions[$date] = $this->toSuggestionState($other)[$date];
        }
    }

    public function dropSuggestion(string $date): void
    {
        unset($this->suggestions[$date]);
    }

    /**
     * Plans the suggested recipes for the chosen course and offers their ingredients for the shopping list.
     */
    public function applySuggestions(): void
    {
        $mealType = in_array($this->suggestMealType, MealPlan::MEAL_TYPES, true) ? $this->suggestMealType : 'dinner';

        $recipes = Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereIn('id', array_column($this->suggestions, 'id'))->get()->keyBy('id');

        foreach ($this->suggestions as $date => $suggestion) {
            $recipe = $recipes->get($suggestion['id']);

            if (! $recipe || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
                continue;
            }

            MealPlan::create([
                'household_id' => $this->householdId,
                'created_by' => Auth::id(),
                'visibility' => $recipe->isPrivate() ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED,
                'date' => $date,
                'meal_type' => $mealType,
                'recipe_id' => $recipe->id,
                'title' => $recipe->title,
                'servings' => $recipe->servings,
            ]);
        }

        $this->suggestions = [];
        $this->chooseShopping();
    }

    /**
     * @param  array<string, array{recipe: Recipe, reasons: list<string>}>  $suggestions
     * @return array<string, array{id: int, reasons: list<string>}>
     */
    private function toSuggestionState(array $suggestions): array
    {
        return array_map(fn (array $row) => ['id' => $row['recipe']->id, 'reasons' => $row['reasons']], $suggestions);
    }

    public function addWeekToShoppingList(): void
    {
        $list = \App\Support\Shopping\MyLists::accepted(Auth::user(), (int) $this->householdId, $this->shoppingListId) ?? \App\Support\Shopping\MyLists::standard(Auth::user(), (int) $this->householdId);
        $ingredients = $this->weekIngredients();
        $added = 0;

        foreach ($this->selectedShopping as $index) {
            $ingredient = $ingredients[(int) $index] ?? null;

            if (! $ingredient) {
                continue;
            }

            ShoppingLists::add($list, $ingredient['name'], $ingredient['quantity'] !== '' ? mb_substr($ingredient['quantity'], 0, 255) : null, Auth::id());
            $added++;
        }

        $this->choosingShopping = false;
        $this->dispatch('toast', message: trans_choice(':count item added to the shopping list.|:count items added to the shopping list.', $added));
    }

    /**
     * Visible entries of the shown week; recipes the user can't see are hidden from the entry.
     * Cached per request (several call sites need it in the same render/action).
     *
     * @return \Illuminate\Support\Collection<int, MealPlan>
     */
    #[Computed]
    private function entriesOfWeek(): \Illuminate\Support\Collection
    {
        $start = $this->weekStart();
        $entries = MealPlan::query()
            ->visibleTo(Auth::user(), (int) $this->householdId)
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $start->copy()->addDays(6)->toDateString())
            ->with('recipe')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        return MealPlan::withVisibleRecipes($entries, Auth::user(), (int) $this->householdId);
    }

    public function with(): array
    {
        $start = $this->weekStart();
        $entries = $this->entriesOfWeek;
        $mealOrder = array_flip(MealPlan::MEAL_TYPES);

        $days = collect(range(0, 6))->map(fn (int $offset) => $start->copy()->addDays($offset))
            ->map(fn (Carbon $day) => [
                'date' => $day,
                'entries' => $entries
                    ->filter(fn (MealPlan $entry) => $entry->date->isSameDay($day))
                    ->sortBy(fn (MealPlan $entry) => [$mealOrder[$entry->meal_type] ?? 9, $entry->id])
                    ->values(),
            ])
            ->map(fn (array $day) => [...$day, 'nutrition' => MealPlan::nutritionPerPerson($day['entries'])]);

        $recipeResults = $this->addingDate !== null && $this->editingId === null && $this->addingMealType !== ''
            ? Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)
                ->cookbook()
                ->whereNull('archived_at')
                ->when(trim($this->recipeSearch) !== '', fn ($query) => $query->matching($this->recipeSearch))
                ->orderByDesc('cooked_count')
                ->orderBy('title')
                ->limit(80)
                ->with('categories')
                ->get()
                // What suits the meal first, then sides that go with it.
                ->sortByDesc(fn (Recipe $recipe): int => RecipeMeals::suits($recipe, $this->addingMealType) ? 2 : (RecipeMeals::suits($recipe, RecipeMeals::SIDE) ? 1 : 0))
                ->take(8)
            : collect();

        return [
            'start' => $start,
            'days' => $days,
            'isCurrentWeek' => $start->isSameDay(today()->startOfWeek(Carbon::MONDAY)),
            'hasRecipes' => $entries->contains(fn (MealPlan $entry) => $entry->recipe !== null),
            'recipeResults' => $recipeResults,
            'editingEntry' => $this->editingId ? $entries->firstWhere('id', $this->editingId) : null,
            'pendingRecipe' => $this->pendingRecipeId ? Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->find($this->pendingRecipeId) : null,
            'dragRecipes' => Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->cookbook()->whereNull('archived_at')
                ->withExists(['favoritedBy as is_favorite' => fn ($query) => $query->whereKey(Auth::id())])
                ->orderByDesc('is_favorite')->orderByDesc('cooked_count')->orderBy('title')->limit(12)->get(['id', 'title', 'image_path', 'servings']),
            'weekIngredients' => $this->choosingShopping ? $this->weekIngredients() : [],
            'pantryStock' => $this->choosingShopping ? MealSuggestions::pantry(Auth::user(), (int) $this->householdId)['stock'] : [],
            'suggestedRecipes' => $this->suggestions !== []
                ? Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereIn('id', array_column($this->suggestions, 'id'))->get()->keyBy('id')
                : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Meal plan')" />
    </x-slot>

    <div class="py-6 sm:py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <a href="{{ route('recipes.index') }}" wire:navigate class="block w-fit text-sm text-gray-500 dark:text-gray-400 hover:underline">&larr; {{ __('All recipes') }}</a>

            <div class="flex flex-wrap items-center gap-2">
                {{-- On the phone the arrows sit at both edges with the week in the middle --}}
                <div class="flex w-full items-center gap-2 sm:w-auto">
                    <button type="button" wire:click="changeWeek(-1)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700" aria-label="{{ __('Previous week') }}">&larr;</button>
                    <div class="min-w-0 flex-1 text-center sm:min-w-[14rem]">
                        <h1 class="text-lg font-semibold leading-tight text-gray-900 dark:text-gray-100">
                            {{ $start->translatedFormat('d. M') }} – {{ $start->copy()->addDays(6)->translatedFormat('d. M Y') }}
                        </h1>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Week :number', ['number' => $start->isoWeek()]) }}@unless ($isCurrentWeek) · <button type="button" wire:click="$set('week', '')" class="py-1 text-indigo-600 underline dark:text-indigo-400">{{ __('This week') }}</button>@endunless</p>
                    </div>
                    <button type="button" wire:click="changeWeek(1)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700" aria-label="{{ __('Next week') }}">&rarr;</button>
                </div>
                <span class="hidden flex-1 sm:block"></span>
                <div class="flex w-full items-stretch overflow-hidden rounded-md ring-1 ring-indigo-200 sm:w-auto dark:ring-indigo-800">
                    <select wire:model="suggestMealType" aria-label="{{ __('Course to suggest') }}" class="border-0 bg-white py-2 pl-3 pr-8 text-sm text-indigo-700 focus:ring-0 dark:bg-gray-800 dark:text-indigo-300">
                        @foreach (\App\Models\MealPlan::MEAL_TYPES as $mealType)
                            <option value="{{ $mealType }}">{{ \App\Models\MealPlan::mealTypeLabel($mealType) }}</option>
                        @endforeach
                    </select>
                    <button type="button" wire:click="suggestWeek" wire:loading.attr="disabled" wire:target="suggestWeek" class="flex-1 border-l border-indigo-200 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-800 dark:text-indigo-300 dark:hover:bg-gray-700">✨ {{ __('Suggest the week') }}</button>
                </div>
                @if ($hasRecipes)
                    <button type="button" wire:click="chooseShopping" class="flex-1 rounded-md bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700 sm:flex-none">🛒 <span class="sm:hidden">{{ __('Ingredients to the shopping list') }}</span><span class="max-sm:hidden">{{ __('Ingredients of the week to shopping list') }}</span></button>
                @endif
                <a href="{{ route('recipes.plan.pdf', ['week' => $start->toDateString()]) }}" download target="_blank" rel="noopener" aria-label="{{ __('Week as PDF') }}" class="rounded-md border border-gray-300 bg-white px-3 py-2 text-center text-sm {{ $hasRecipes ? '' : 'max-sm:grow' }} text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">📄 <span class="sm:hidden">PDF</span><span class="max-sm:hidden">{{ __('Week as PDF') }}</span></a>
            </div>

            <livewire:recipes.rules />

            @if ($suggestions !== [])
                <section class="rounded-lg bg-white p-5 shadow-xs dark:bg-gray-800" aria-labelledby="suggestions-heading">
                    <h3 id="suggestions-heading" class="font-medium text-gray-900 dark:text-gray-100">✨ {{ __('Suggestions for :meal', ['meal' => \App\Models\MealPlan::mealTypeLabel($suggestMealType)]) }}</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('From your favorites, well-rated recipes and what is in the pantry – recently planned recipes come last.') }}</p>
                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($suggestions as $date => $suggestion)
                            @php
                                $suggested = $suggestedRecipes->get($suggestion['id']);
                            @endphp
                            @continue(! $suggested)
                            <li wire:key="suggestion-{{ $date }}" class="flex flex-wrap items-center gap-3 py-2">
                                <span class="w-24 shrink-0 text-sm text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('D, j. M') }}</span>
                                <span class="min-w-0 flex-1">
                                    <a href="{{ route('recipes.show', $suggested) }}" wire:navigate class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $suggested->title }}</a>
                                    @if ($suggestion['reasons'] !== [])
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', $suggestion['reasons']) }}</span>
                                    @endif
                                </span>
                                <button type="button" wire:click="rerollSuggestion('{{ $date }}')" class="rounded-md px-2 py-1 text-sm ring-1 ring-gray-300 hover:bg-gray-50 dark:ring-gray-600 dark:hover:bg-gray-700" title="{{ __('Another recipe') }}" aria-label="{{ __('Another recipe') }}">🔄</button>
                                <button type="button" wire:click="dropSuggestion('{{ $date }}')" class="rounded-md px-2 py-1 text-sm text-gray-500 hover:text-red-600" title="{{ __('No suggestion for this day') }}" aria-label="{{ __('No suggestion for this day') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                            </li>
                        @endforeach
                    </ul>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <x-primary-button type="button" wire:click="applySuggestions">{{ __('Plan these and pick ingredients') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="$set('suggestions', [])">{{ __('Cancel') }}</x-secondary-button>
                    </div>
                </section>
            @endif

            @if ($choosingShopping)
                <form wire:submit="addWeekToShoppingList" class="rounded-lg bg-white dark:bg-gray-800 p-5 shadow-xs space-y-2">
                    <p class="font-medium text-gray-900 dark:text-gray-100">{{ __('Which ingredients do you need?') }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Scaled to the planned servings; equal ingredients are added up.') }}</p>
                    @php
                        $shoppingLists = \App\Support\Shopping\MyLists::shown(auth()->user(), (int) $this->householdId);
                    @endphp
                    @if ($shoppingLists->count() > 1)
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            {{ __('List') }}
                            <select wire:model="shoppingListId" class="rounded-md border-gray-300 py-1 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                @foreach ($shoppingLists as $shoppingList)
                                    <option value="{{ $shoppingList->id }}">{{ $shoppingList->icon }} {{ \App\Support\Shopping\MyLists::label($shoppingList, (int) $this->householdId) }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <div class="grid gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                        @forelse ($weekIngredients as $index => $ingredient)
                            <label class="flex items-baseline gap-2 text-sm text-gray-800 dark:text-gray-200" wire:key="week-ingredient-{{ $index }}">
                                <input type="checkbox" wire:model="selectedShopping" value="{{ $index }}" class="translate-y-0.5 rounded-sm border-gray-300 dark:border-gray-600 text-indigo-600" />
                                <span>
                                    <span class="font-medium">{{ $ingredient['quantity'] }}</span> {{ $ingredient['name'] }}
                                    @if (\App\Support\MealSuggestions::inStock($ingredient['name'], $pantryStock))
                                        <span class="ms-1 rounded-sm bg-emerald-50 px-1 text-xs text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">🧺 {{ __('in stock') }}</span>
                                    @endif
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ implode(', ', $ingredient['recipes']) }}</span>
                                </span>
                            </label>
                        @empty
                            <p class="text-sm text-gray-500">{{ __('The planned recipes have no ingredients.') }}</p>
                        @endforelse
                    </div>
                    <div class="flex items-center gap-3 pt-2">
                        <x-primary-button>{{ __('Add to shopping list') }}</x-primary-button>
                        <button type="button" wire:click="$set('choosingShopping', false)" class="text-sm text-gray-500 underline">{{ __('Cancel') }}</button>
                    </div>
                </form>
            @endif

            @if ($dragRecipes->isNotEmpty())
                <div class="hidden sm:block">
                    <p class="mb-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Drag a recipe onto a day:') }}</p>
                    <div class="flex gap-2 overflow-x-auto pb-1">
                        @foreach ($dragRecipes as $dragRecipe)
                            <span wire:key="drag-recipe-{{ $dragRecipe->id }}" draggable="true" x-data x-on:dragstart="$event.dataTransfer.effectAllowed = 'copy'; $event.dataTransfer.setData('application/x-recipe', '{{ $dragRecipe->id }}')" class="flex shrink-0 cursor-grab items-center gap-2 rounded-full bg-white py-1 pe-3 ps-1 text-sm text-gray-800 shadow-xs ring-1 ring-gray-200 active:cursor-grabbing dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700">
                                @if ($dragRecipe->imageUrl())
                                    <img src="{{ $dragRecipe->imageUrl() }}" alt="" class="h-6 w-6 rounded-full object-cover" draggable="false" />
                                @else
                                    <span class="flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs dark:bg-gray-700" aria-hidden="true">🍽️</span>
                                @endif
                                <span class="max-w-[10rem] truncate">{{ $dragRecipe->title }}</span>
                            </span>
                        @endforeach
                    </div>
                </div>
            @endif

            <p class="text-xs text-gray-500 lg:hidden dark:text-gray-400">{{ __('Tap: edit · Hold: move to another day · Swipe right: leftovers for tomorrow · Swipe left: delete') }}</p>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 2xl:grid-cols-7">
                @foreach ($days as $day)
                    <section
                        wire:key="day-{{ $day['date']->toDateString() }}"
                        @class(['flex flex-col rounded-lg bg-white dark:bg-gray-800 p-3 shadow-xs transition', 'ring-2 ring-indigo-500' => $day['date']->isToday()])
                        x-data="{ over: false }"
                        x-bind:class="over && 'ring-2 ring-emerald-500 bg-emerald-50/60 dark:bg-emerald-900/20'"
                        x-on:dragover="if ([...$event.dataTransfer.types].includes('application/x-recipe')) { $event.preventDefault(); over = true }"
                        x-on:dragleave="if (! $el.contains($event.relatedTarget)) { over = false }"
                        x-on:drop="over = false; const id = $event.dataTransfer.getData('application/x-recipe'); if (id) { $event.preventDefault(); $wire.dropRecipe(parseInt(id), @js($day['date']->toDateString())) }"
                    >
                        <h2 class="flex flex-wrap items-baseline justify-between gap-x-2">
                            <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $day['date']->translatedFormat('l') }}</span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $day['date']->format('d.m.') }}</span>
                        </h2>
                        <ul
                            class="mt-2 flex flex-1 flex-col gap-2 sm:min-h-[3rem]"
                            x-data
                            x-sort="$wire.moveEntry($item, @js($day['date']->toDateString()))"
                            x-sort:group="meal-plan"
                            x-sort:config="E11LongPressSort"
                        >
                            @foreach ($day['entries'] as $entry)
                                <li
                                    wire:key="entry-{{ $entry->id }}"
                                    x-sort:item="{{ $entry->id }}"
                                    x-data="e11Swipe({
                                        onRight: {{ $entry->note === 'leftovers' ? 'null' : '() => $wire.planLeftovers('.$entry->id.')' }},
                                        onLeft: () => $wire.removeEntry({{ $entry->id }}),
                                        leaveOnLeft: true,
                                    })"
                                    x-on:row-picked-up="pickedUp()"
                                    class="relative overflow-hidden rounded-xl [-webkit-touch-callout:none]"
                                >
                                    <div class="absolute inset-0 flex items-center justify-between px-4 text-sm font-medium text-white" aria-hidden="true" :class="dx > 0 ? 'bg-amber-600' : (dx < 0 ? 'bg-red-600' : '')">
                                        <span x-show="dx > 0" x-cloak>🥡 {{ __('Leftovers tomorrow') }}</span>
                                        <span x-show="dx < 0" x-cloak class="ms-auto">{{ __('Delete') }}</span>
                                    </div>
                                    <div
                                        x-ref="content"
                                        style="touch-action: pan-y"
                                        role="button"
                                        tabindex="0"
                                        x-on:pointerdown="start($event)"
                                        x-on:pointermove="move($event)"
                                        x-on:pointerup="end()"
                                        x-on:pointercancel="end()"
                                        x-on:click="$wire.startEditing({{ $entry->id }})"
                                        x-on:keydown.enter="$wire.startEditing({{ $entry->id }})"
                                        aria-label="{{ __('Edit :title', ['title' => $entry->recipe?->title ?? $entry->title]) }}"
                                        class="relative flex min-h-16 cursor-pointer select-none items-center gap-3 rounded-xl bg-gray-50 p-2.5 text-sm ring-1 ring-inset ring-gray-200 hover:bg-gray-100 dark:bg-gray-900 dark:ring-gray-700 dark:hover:bg-gray-950"
                                    >
                                        @if ($entry->recipe?->imageUrl())
                                            <img src="{{ $entry->recipe->imageUrl() }}" alt="" loading="lazy" draggable="false" class="h-12 w-12 shrink-0 rounded-lg object-cover" />
                                        @endif
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ \App\Models\MealPlan::mealTypeLabel($entry->meal_type) }}@if ($entry->servings) · {{ trans_choice(':count serving|:count servings', $entry->servings) }}@endif</span>
                                            <span class="mt-0.5 line-clamp-2 break-words font-medium text-gray-900 dark:text-gray-100">{{ $entry->recipe?->title ?? $entry->title }}</span>
                                            @if ($entry->isPrivate())
                                                <x-private-badge class="mt-1" />
                                            @endif
                                        </span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                        @if ($day['nutrition'] !== [])
                            <p class="mt-2 text-xs tabular-nums text-gray-500 dark:text-gray-400" title="{{ __('Sum of the planned recipes per serving') }}">
                                ≈ {{ number_format($day['nutrition']['calories'] ?? 0, 0, ',', '.') }} kcal
                                @isset($day['nutrition']['protein']) · {{ number_format($day['nutrition']['protein'], 0, ',', '.') }} g {{ __('Protein') }}@endisset
                                <span class="block">{{ __('per person') }}@if ($day['nutrition']['partial']) ({{ __('incomplete') }})@endif</span>
                            </p>
                        @endif
                        <button type="button" wire:click="startAdding('{{ $day['date']->toDateString() }}')" class="mt-2 min-h-11 rounded-xl border border-dashed border-gray-300 dark:border-gray-600 px-2 text-sm font-medium text-gray-500 dark:text-gray-400 hover:border-indigo-400 hover:text-indigo-600">+ {{ __('Add') }}</button>
                    </section>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Dialog: first meal and servings, then the recipe; or the entry being edited --}}
    @if ($addingDate)
        @php
            $askSlot = $addingMealType === '' || $pendingRecipeId !== null;
            $dialogTitle = $editingId ? ($editingEntry?->recipe?->title ?? $editingEntry?->title ?? __('Edit entry')) : \Illuminate\Support\Carbon::parse($addingDate)->translatedFormat('l, d.m.');
            $mealIcons = ['breakfast' => '🥐', 'lunch' => '🍲', 'dinner' => '🍽️', 'snack' => '🍎'];
        @endphp
        <x-sheet close="cancelAdding" :label="$dialogTitle" size="md" wire:key="meal-sheet-{{ $editingId ?? 'new' }}">
            <x-slot:header><strong class="truncate text-base text-gray-900 dark:text-gray-100">{{ $dialogTitle }}</strong></x-slot:header>
            <div class="space-y-5">
                @if ($pendingRecipe)
                    <p class="font-medium text-gray-900 dark:text-gray-100">{{ $pendingRecipe->title }}</p>
                @endif

                @if ($editingId || $askSlot)
                    <div>
                        <p id="meal-servings" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('How many servings?') }}</p>
                        <div class="mt-2 flex items-center gap-3" role="group" aria-labelledby="meal-servings">
                            <button type="button" wire:click="changeServings(-1)" class="flex h-12 w-12 items-center justify-center rounded-xl bg-gray-100 text-2xl text-gray-800 active:scale-95 dark:bg-gray-700 dark:text-gray-100" aria-label="{{ __('Fewer servings') }}">−</button>
                            <input type="number" inputmode="numeric" min="1" max="99" wire:model.blur="addingServings" aria-labelledby="meal-servings" placeholder="–" class="h-12 w-20 rounded-xl border-gray-300 text-center text-xl font-semibold dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            <button type="button" wire:click="changeServings(1)" class="flex h-12 w-12 items-center justify-center rounded-xl bg-gray-100 text-2xl text-gray-800 active:scale-95 dark:bg-gray-700 dark:text-gray-100" aria-label="{{ __('More servings') }}">+</button>
                            @if (! $addingServings && ! $editingId)<span class="text-sm text-gray-500 dark:text-gray-400">{{ __('as in the recipe') }}</span>@endif
                        </div>
                        <x-input-error :messages="$errors->get('addingServings')" class="mt-1" />
                    </div>
                    <div>
                        <p id="meal-type" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ $editingId ? __('Meal') : __('For which meal?') }}</p>
                        <div class="mt-2 grid grid-cols-2 gap-2" role="radiogroup" aria-labelledby="meal-type">
                            @foreach (\App\Models\MealPlan::MEAL_TYPES as $mealType)
                                <button type="button" wire:click="{{ $editingId ? '$set(\'addingMealType\', \''.$mealType.'\')' : 'chooseMeal(\''.$mealType.'\')' }}" role="radio" aria-checked="{{ $addingMealType === $mealType ? 'true' : 'false' }}" @class(['flex min-h-14 items-center gap-2.5 rounded-xl px-4 text-start font-medium active:scale-[0.98]', 'bg-indigo-600 text-white' => $addingMealType === $mealType, 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600' => $addingMealType !== $mealType])><span class="text-xl" aria-hidden="true">{{ $mealIcons[$mealType] }}</span>{{ \App\Models\MealPlan::mealTypeLabel($mealType) }}</button>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($editingId)
                    <div>
                        <p id="meal-day" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Day') }}</p>
                        <div class="mt-2 grid grid-cols-7 gap-1" role="radiogroup" aria-labelledby="meal-day">
                            @foreach ($days as $day)
                                @php($dayKey = $day['date']->toDateString())
                                <button type="button" wire:click="$set('addingDate', '{{ $dayKey }}')" role="radio" aria-checked="{{ $addingDate === $dayKey ? 'true' : 'false' }}" @class(['flex min-h-12 flex-col items-center justify-center rounded-lg text-sm', 'bg-indigo-600 text-white' => $addingDate === $dayKey, 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-100' => $addingDate !== $dayKey])><span class="text-xs">{{ $day['date']->translatedFormat('D') }}</span>{{ $day['date']->format('j') }}</button>
                            @endforeach
                        </div>
                    </div>
                    @unless ($editingHasRecipe)
                        <div>
                            <x-input-label for="customTitle" :value="__('Title')" />
                            <x-text-input wire:model="customTitle" id="customTitle" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('customTitle')" class="mt-1" />
                            <x-private-checkbox id="addingPrivate" wire:model="addingPrivate" class="mt-2" />
                        </div>
                    @endunless
                    <div class="grid gap-2 border-t border-gray-100 pt-4 sm:grid-cols-2 dark:border-gray-700">
                        @if ($editingEntry?->recipe)
                            <a href="{{ route('recipes.show', $editingEntry->recipe) }}" wire:navigate class="flex min-h-12 items-center gap-3 rounded-xl px-4 font-medium text-gray-800 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-100 dark:ring-gray-700 dark:hover:bg-gray-700"><x-icon name="book-open" class="h-5 w-5" /> {{ __('Open recipe') }}</a>
                        @endif
                        @if ($editingEntry && $editingEntry->note !== 'leftovers')
                            <button type="button" wire:click="planLeftovers({{ $editingId }})" class="flex min-h-12 items-center gap-3 rounded-xl px-4 font-medium text-gray-800 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-100 dark:ring-gray-700 dark:hover:bg-gray-700"><span aria-hidden="true">🥡</span> {{ __('Leftovers tomorrow') }}</button>
                        @endif
                        <button type="button" wire:click="removeEntry({{ $editingId }})" class="flex min-h-12 items-center gap-3 rounded-xl px-4 font-medium text-red-700 ring-1 ring-red-200 hover:bg-red-50 dark:text-red-300 dark:ring-red-900 dark:hover:bg-red-900/30"><x-icon name="trash" class="h-5 w-5" /> {{ __('Delete') }}</button>
                    </div>
                @elseif (! $askSlot)
                    <button type="button" wire:click="$set('addingMealType', '')" class="flex min-h-12 w-full items-center gap-3 rounded-xl bg-indigo-50 px-4 text-start text-indigo-950 dark:bg-indigo-900/40 dark:text-indigo-100">
                        <span class="text-xl" aria-hidden="true">{{ $mealIcons[$addingMealType] ?? '🍽️' }}</span>
                        <span class="flex-1 font-medium">{{ \App\Models\MealPlan::mealTypeLabel($addingMealType) }} · {{ $addingServings ? trans_choice(':count serving|:count servings', $addingServings) : __('Servings as in the recipe') }}</span>
                        <span class="text-sm underline">{{ __('Change') }}</span>
                    </button>
                    <div>
                        <x-text-input wire:model.live.debounce.250ms="recipeSearch" id="recipeSearch" type="search" class="block w-full" placeholder="{{ __('Search recipes or ingredients...') }}" aria-label="{{ __('Recipe') }}" />
                        <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($recipeResults as $result)
                                <li wire:key="result-{{ $result->id }}">
                                    <button type="button" wire:click="addRecipe({{ $result->id }})" class="flex min-h-14 w-full items-center gap-3 px-1 py-2 text-start hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                        @if ($result->imageUrl())
                                            <img src="{{ $result->imageUrl() }}" alt="" class="h-11 w-11 rounded-lg object-cover" />
                                        @else
                                            <span class="flex h-11 w-11 items-center justify-center rounded-lg bg-gray-100 dark:bg-gray-700" aria-hidden="true">🍽️</span>
                                        @endif
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $result->title }}</span>
                                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ collect([$result->totalTime() ? '⏱ '.$result->totalTime().' '.__('min') : null, $result->servings ? trans_choice(':count serving|:count servings', $result->servings) : null])->filter()->implode(' · ') }}</span>
                                        </span>
                                    </button>
                                </li>
                            @empty
                                <li class="py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No recipes match your filter.') }}</li>
                            @endforelse
                        </ul>
                    </div>
                    <form wire:submit="addCustom" class="space-y-2 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-input-label for="customTitle" :value="__('Or free text')" />
                        <div class="flex gap-2">
                            <x-text-input wire:model="customTitle" id="customTitle" class="block min-w-0 flex-1" placeholder="{{ __('e.g. Leftovers, eating out') }}" />
                            <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
                        </div>
                        <x-input-error :messages="$errors->get('customTitle')" />
                        <x-private-checkbox id="addingPrivate" wire:model="addingPrivate" />
                    </form>
                @endif
            </div>
            @if ($editingId)
                <x-slot:footer>
                    <button type="button" wire:click="saveEdit" class="min-h-12 w-full rounded-xl bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-500">{{ __('Save') }}</button>
                </x-slot:footer>
            @endif
        </x-sheet>
    @endif
</div>
