<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Recipe;
use App\Support\Pantry;
use App\Models\RecipeCategory;
use App\Models\RecipeDraft;
use App\Models\Tag;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo;
    use InteractsWithHousehold;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /**
     * Category id as string ("" = all), so a malformed URL can't break the page.
     */
    #[Url(except: '')]
    public string $category = '';

    #[Url(except: '')]
    public string $tag = '';

    #[Url(except: false)]
    public bool $favorites = false;

    #[Url(except: false)]
    public bool $archived = false;

    /**
     * "newest", "title", "time", "cooked", "forgotten" (longest not cooked) or "rating".
     */
    #[Url(except: 'newest')]
    public string $sort = 'newest';

    /**
     * Comma-separated ingredients at home ("What can I cook?").
     */
    #[Url(except: '')]
    public string $pantry = '';

    public bool $pantryMode = false;

    /**
     * "cards", "list" or "table"; remembered for the session.
     */
    #[Session]
    public string $view = 'cards';

    /** Recipes on the page; more come while scrolling. */
    private const STEP = 24;

    #[Locked]
    public int $shown = self::STEP;

    public function more(): void
    {
        $this->shown += self::STEP;
    }

    /**
     * Another search, filter or order starts at the top again.
     */
    public function updated(): void
    {
        $this->shown = self::STEP;
    }

    public function mount(): void
    {
        $this->pantryMode = $this->pantry !== '';

        if (! in_array($this->view, ['cards', 'list', 'table'], true)) {
            $this->view = 'cards';
        }
    }

    public function togglePantryMode(): void
    {
        $this->pantryMode = ! $this->pantryMode;

        if (! $this->pantryMode) {
            $this->pantry = '';
        }
    }

    /**
     * @return array<int, string>
     */
    private function pantryTerms(): array
    {
        return collect(explode(',', $this->pantry))
            ->map(fn (string $term) => mb_strtolower(trim($term)))
            ->filter(fn (string $term) => mb_strlen($term) >= 2)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * "What can I cook?" with everything in the pantry.
     */
    public function fillFromPantry(): void
    {
        $this->pantry = Pantry::stock(Auth::user(), $this->householdId)
            ->filter(fn (array $entry) => $entry['quantity'] === null || $entry['quantity'] > 0)
            ->pluck('name')->take(40)->implode(', ');
        $this->pantryMode = true;
    }

    /**
     * "What can I cook?" with what expires soon.
     */
    public function useExpiring(): void
    {
        $this->pantry = Pantry::expiring(Auth::user(), $this->householdId)->pluck('name')->implode(', ');
        $this->pantryMode = true;
    }

    public function toggleFavorite(int $recipeId): void
    {
        $recipe = Recipe::query()->visibleTo(Auth::user(), $this->householdId)->findOrFail($recipeId);

        $recipe->favoritedBy()->toggle([Auth::id() => ['created_at' => now()]]);
    }

    public function discardDraft(int $id): void
    {
        $this->deleteWithUndo(RecipeDraft::where('user_id', Auth::id())->where('household_id', $this->householdId)->find($id), __('Draft discarded.'));
    }

    public function with(): array
    {
        $user = Auth::user();

        $recipes = Recipe::query()
            ->visibleTo($user, $this->householdId)
            ->cookbook()
            ->with(['categories', 'shareGroups', 'creator', 'favoritedBy' => fn ($query) => $query->whereKey($user->id)])
            ->withAvg('ratings', 'rating')
            ->when($this->archived, fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->when($this->search !== '', fn ($query) => $query->matching($this->search))
            ->when(ctype_digit($this->category), fn ($query) => $query->whereHas('categories', fn ($categories) => $categories->whereKey((int) $this->category)))
            ->when($this->tag !== '', fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->where('name', $this->tag)))
            ->when($this->favorites, fn ($query) => $query->whereHas('favoritedBy', fn ($users) => $users->whereKey($user->id)))
            ->when($this->sort === 'title', fn ($query) => $query->orderBy('title'))
            ->when($this->sort === 'time', fn ($query) => $query->orderByRaw('COALESCE(prep_time, 0) + COALESCE(cook_time, 0) = 0')->orderByRaw('COALESCE(prep_time, 0) + COALESCE(cook_time, 0)'))
            ->when($this->sort === 'cooked', fn ($query) => $query->orderByDesc('cooked_count'))
            ->when($this->sort === 'forgotten', fn ($query) => $query->orderByRaw('cooked_count = 0')->orderByRaw('last_cooked_at IS NOT NULL')->orderBy('last_cooked_at'))
            ->when($this->sort === 'rating', fn ($query) => $query->orderByDesc('ratings_avg_rating'))
            ->latest('id');

        // Pantry search: recipes using at least one of the ingredients, best coverage first.
        $pantryTerms = $this->pantryTerms();
        $pantryMatches = [];
        $total = $pantryTerms === [] ? (clone $recipes)->count() : 0;
        $recipes = $recipes->when($pantryTerms === [], fn ($query) => $query->limit($this->shown))->get();

        if ($pantryTerms !== []) {
            $recipes = $recipes
                ->each(function (Recipe $recipe) use ($pantryTerms, &$pantryMatches) {
                    $pantryMatches[$recipe->id] = $recipe->pantryMatch($pantryTerms);
                })
                ->filter(fn (Recipe $recipe) => $pantryMatches[$recipe->id]['matched'] !== [])
                ->sortBy(fn (Recipe $recipe) => [-count($pantryMatches[$recipe->id]['matched']), -$pantryMatches[$recipe->id]['percent']])
                ->values();
            $total = $recipes->count();
            $recipes = $recipes->take($this->shown);
        }

        return [
            'drafts' => RecipeDraft::where('user_id', $user->id)->where('household_id', $this->householdId)->latest('updated_at')->get(),
            'recipes' => $recipes,
            'total' => $total,
            'pantryMatches' => $pantryMatches,
            'expiring' => Pantry::expiring($user, $this->householdId)->take(6),
            'forgotten' => ! $this->archived && $this->search === '' && $this->category === '' && $this->tag === '' && ! $this->favorites && $pantryTerms === [] && $this->sort === 'newest'
                ? Recipe::query()->visibleTo($user, $this->householdId)->cookbook()->forgotten()->orderByRaw('last_cooked_at IS NOT NULL')->orderBy('last_cooked_at')->limit(6)->get()
                : collect(),
            'hasPantry' => Pantry::collectionFor($this->householdId) !== null,
            'categories' => RecipeCategory::where('household_id', $this->householdId)->orderBy('position')->orderBy('name')->get(),
            'tags' => Tag::where('household_id', $this->householdId)
                ->whereHas('recipes', fn ($query) => $query->visibleTo($user, $this->householdId)->cookbook())
                ->orderBy('name')
                ->pluck('name'),
            'filtered' => $this->search !== '' || $this->category !== '' || $this->tag !== '' || $this->favorites || $pantryTerms !== [],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Recipes')" :action="__('New recipe')" :action-href="route('recipes.create')">
            @php($more = [
                [route('recipes.plan'), 'calendar-days', __('Meal plan'), null],
                [route('recipes.planner'), 'sparkles', __('AI planner'), 'normal'],
                [\App\Support\ModuleSettings::url('recipes'), 'cog-6-tooth', __('Settings'), null],
            ])
            <x-header-more :links="$more" only="wide" />
            {{-- On phones: import, new recipe, then the menu. --}}
            <a href="{{ route('recipes.import') }}" wire:navigate class="flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-gray-700 shadow-xs ring-1 ring-gray-200 sm:hidden dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700" aria-label="{{ __('Import') }}" title="{{ __('Import') }}"><x-icon name="link" class="size-5" /></a>
            <x-header-link class="max-sm:hidden" :href="route('recipes.import')" icon="link" :label="__('Import')" />
            <x-slot:after><x-header-more :links="$more" only="phone" /></x-slot:after>
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div
            class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4"
            x-data="{
                selected: [],
                toggle(id) { this.selected.includes(id) ? this.selected.splice(this.selected.indexOf(id), 1) : this.selected.push(id) },
                has(id) { return this.selected.includes(id) },
                open(base) { if (this.selected.length) window.open(base + (base.includes('?') ? '&' : '?') + 'ids=' + this.selected.join(','), '_blank') },
            }"
        >
            <div class="flex items-center gap-2">
                <x-text-input wire:model.live.debounce.300ms="search" type="search" class="block min-w-0 flex-1" placeholder="{{ __('Search recipes or ingredients...') }}" aria-label="{{ __('Search recipes') }}" />
                <select wire:model.live="sort" aria-label="{{ __('Sort') }}" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 w-32 shrink-0 shadow-xs text-sm sm:w-auto">
                    <option value="newest">{{ __('Newest first') }}</option>
                    <option value="title">{{ __('A–Z') }}</option>
                    <option value="time">{{ __('Quickest first') }}</option>
                    <option value="cooked">{{ __('Cooked most often') }}</option>
                    <option value="forgotten">{{ __('Not cooked for a long time') }}</option>
                    <option value="rating">{{ __('Best rated') }}</option>
                </select>
            </div>

            <x-filter-panel :count="(int) $pantryMode + (int) $favorites + (int) ($category !== '') + (int) $archived">
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" wire:click="togglePantryMode" @class(['rounded-full px-3 py-1 text-sm', 'bg-emerald-600 text-white' => $pantryMode, 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 ring-1 ring-gray-200 dark:ring-gray-700' => ! $pantryMode]) aria-pressed="{{ $pantryMode ? 'true' : 'false' }}">🧺 {{ __('What can I cook?') }}</button>
                <button type="button" wire:click="$toggle('favorites')" @class(['rounded-full px-3 py-1 text-sm', 'bg-rose-600 text-white' => $favorites, 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 ring-1 ring-gray-200 dark:ring-gray-700' => ! $favorites]) aria-pressed="{{ $favorites ? 'true' : 'false' }}">♥ {{ __('Favorites') }}</button>
                @foreach ($categories as $recipeCategory)
                    <button
                        type="button"
                        wire:key="category-filter-{{ $recipeCategory->id }}"
                        wire:click="$set('category', '{{ $category === (string) $recipeCategory->id ? '' : $recipeCategory->id }}')"
                        @class(['rounded-full px-3 py-1 text-sm', 'bg-indigo-600 text-white' => $category === (string) $recipeCategory->id, 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 ring-1 ring-gray-200 dark:ring-gray-700' => $category !== (string) $recipeCategory->id])
                    >@if ($recipeCategory->displayColor())<span class="me-1.5 inline-block size-2.5 rounded-full ring-1 ring-white" style="background: {{ $recipeCategory->displayColor() }}"></span>@endif{{ $recipeCategory->icon }} {{ $recipeCategory->name }}</button>
                @endforeach
                <a href="{{ route('recipes.categories') }}" wire:navigate class="text-sm text-gray-500 dark:text-gray-400 underline">{{ __('Manage categories') }}</a>
                <span class="flex-1"></span>
                <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
                    <input type="checkbox" wire:model.live="archived" class="rounded-sm border-gray-300 dark:border-gray-600 text-indigo-600" />
                    {{ __('Archive') }}
                </label>
            </div>
            </x-filter-panel>

            @if ($drafts->isNotEmpty())
                <section aria-labelledby="drafts-heading" class="rounded-2xl bg-white p-4 shadow-xs ring-1 ring-gray-200/60 dark:bg-gray-800 dark:ring-gray-700">
                    <h3 id="drafts-heading" class="text-sm font-medium text-gray-700 dark:text-gray-300">📝 {{ __('Drafts') }}</h3>
                    <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($drafts as $draft)
                            <li wire:key="recipe-draft-{{ $draft->id }}" class="flex items-center gap-3">
                                <a href="{{ route('recipes.create', ['draft' => $draft->id]) }}" wire:navigate class="min-w-0 flex-1 py-2 hover:text-indigo-600">
                                    <span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100">{{ $draft->title ?: __('Untitled') }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Not saved yet') }} · {{ $draft->updated_at?->locale(app()->getLocale())->diffForHumans() }}</span>
                                </a>
                                <button type="button" wire:click="discardDraft({{ $draft->id }})" class="inline-flex items-center justify-center text-gray-500 hover:text-red-600 dark:text-gray-400 pointer-coarse:min-h-11 pointer-coarse:min-w-11" aria-label="{{ __('Discard draft') }}" title="{{ __('Discard draft') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($expiring->isNotEmpty())
                <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-100 dark:bg-amber-900/20 dark:text-amber-200 dark:ring-amber-900/40">
                    <span class="min-w-0 flex-1">⏳ {{ __('Expires soon') }}: {{ $expiring->map(fn ($entry) => $entry['name'].' ('.($entry['best_before']->isPast() && ! $entry['best_before']->isToday() ? __('expired') : $entry['best_before']->locale(app()->getLocale())->diffForHumans(today(), ['syntax' => \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW, 'parts' => 1])).')')->implode(', ') }}</span>
                    <button type="button" wire:click="useExpiring" class="rounded-full bg-amber-600 px-3 py-1 text-xs font-medium text-white hover:bg-amber-500">🍳 {{ __('Matching recipes') }}</button>
                </div>
            @endif

            @if ($forgotten->isNotEmpty())
                <section data-level="normal" aria-labelledby="forgotten-heading">
                    <h3 id="forgotten-heading" class="mb-2 flex items-baseline justify-between gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <span>💭 {{ __('Long time no see') }}</span>
                        <button type="button" wire:click="$set('sort', 'forgotten')" class="text-xs font-normal text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Show all') }}</button>
                    </h3>
                    <div class="-mx-4 flex snap-x gap-3 overflow-x-auto px-4 pb-1 sm:mx-0 sm:px-0">
                        @foreach ($forgotten as $oldFavorite)
                            <a href="{{ route('recipes.show', $oldFavorite) }}" wire:navigate wire:key="forgotten-{{ $oldFavorite->id }}" class="w-40 shrink-0 snap-start overflow-hidden rounded-xl bg-white shadow-xs ring-1 ring-gray-200/60 hover:ring-indigo-300 dark:bg-gray-800 dark:ring-gray-700">
                                <span class="block h-20 bg-gray-100 dark:bg-gray-700">
                                    @if ($oldFavorite->imageUrl())
                                        <img src="{{ $oldFavorite->imageUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                                    @else
                                        <span class="flex h-full items-center justify-center text-2xl" aria-hidden="true">🍽️</span>
                                    @endif
                                </span>
                                <span class="block p-2">
                                    <span class="block truncate text-sm font-medium text-gray-900 dark:text-gray-100">{{ $oldFavorite->title }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $oldFavorite->last_cooked_at ? __('Last cooked :when', ['when' => $oldFavorite->last_cooked_at->locale(app()->getLocale())->diffForHumans()]) : __('Last cooked a while ago') }}</span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($pantryMode)
                <div class="rounded-lg bg-emerald-50 dark:bg-emerald-900/30 p-3">
                    @if ($hasPantry)
                        <button type="button" wire:click="fillFromPantry" class="float-end rounded-full bg-white px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-50 dark:bg-gray-800 dark:text-emerald-300 dark:ring-emerald-800">🥫 {{ __('Use my pantry') }}</button>
                    @endif
                    <x-input-label for="pantry" :value="__('Which ingredients do you have at home?')" />
                    <x-text-input wire:model.live.debounce.400ms="pantry" id="pantry" class="mt-1 block w-full" placeholder="{{ __('e.g. potatoes, eggs, spinach') }}" autofocus />
                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('Separate with commas. Recipes using the most of them come first.') }}</p>
                </div>
            @endif

            @if ($tags->isNotEmpty())
                <div class="flex flex-wrap gap-1">
                    @foreach ($tags as $tagName)
                        <button type="button" wire:key="tag-filter-{{ $tagName }}" wire:click="$set('tag', @js($tag === $tagName ? '' : $tagName))" @class(['text-xs rounded-full px-2 py-0.5', 'bg-indigo-600 text-white' => $tag === $tagName, 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300' => $tag !== $tagName])>#{{ $tagName }}</button>
                    @endforeach
                </div>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="flex flex-wrap items-center gap-x-3 text-sm text-gray-500 dark:text-gray-400">
                    {{ trans_choice(':count recipe|:count recipes', $total) }}
                    @if ($recipes->isNotEmpty() && ! $archived)
                        <a href="{{ route('recipes.cookbook.plan', array_filter(['category' => $category, 'tag' => $tag, 'favorites' => $favorites ? 1 : null])) }}" wire:navigate class="text-indigo-600 hover:underline dark:text-indigo-400" title="{{ __('Choose chapters and order, then make one PDF') }}">📕 {{ __('Cookbook as PDF') }}</a>
                        <a href="{{ route('recipes.archive', array_filter(['category' => $category, 'tag' => $tag, 'favorites' => $favorites ? 1 : null])) }}" download target="_blank" rel="noopener" class="text-indigo-600 hover:underline dark:text-indigo-400" title="{{ __('All recipes of this filter as a ZIP of recipe files, for backup or moving to another app (max. :count)', ['count' => \App\Http\Controllers\RecipeArchiveController::MAX_RECIPES]) }}">🗂️ {{ __('Export as ZIP') }}</a>
                    @endif
                </p>
                <div class="inline-flex rounded-lg bg-gray-100 p-0.5 text-sm dark:bg-gray-800" role="group" aria-label="{{ __('View') }}">
                    @foreach (['cards' => '▦ '.__('Cards'), 'list' => '☰ '.__('List'), 'table' => '▤ '.__('Table')] as $key => $label)
                        <button type="button" wire:click="$set('view', '{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}" @class(['rounded-md px-2.5 py-1', 'bg-white font-medium text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $view === $key, 'text-gray-600 dark:text-gray-400' => $view !== $key])>{{ $label }}</button>
                    @endforeach
                </div>
            </div>

            @if ($view === 'list')
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-lg bg-white shadow-xs ring-1 ring-gray-200/60 dark:divide-gray-700 dark:bg-gray-800 dark:ring-gray-700" wire:loading.class="opacity-50">
                    @forelse ($recipes as $recipe)
                        <li wire:key="recipe-list-{{ $recipe->id }}" class="flex items-center gap-3 px-3 py-2" :class="has({{ $recipe->id }}) && 'bg-indigo-50 dark:bg-indigo-900/20'">
                            <button type="button" x-on:click="toggle({{ $recipe->id }})" :aria-pressed="has({{ $recipe->id }})" aria-label="{{ __('Select') }}" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs transition active:scale-90" :class="has({{ $recipe->id }}) ? 'bg-indigo-600 text-white' : 'text-gray-500 dark:text-gray-400 ring-1 ring-gray-300 dark:ring-gray-600'"><span x-show="has({{ $recipe->id }})">✓</span></button>
                            <a href="{{ route('recipes.show', $recipe) }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-3">
                                <span class="h-12 w-16 shrink-0 overflow-hidden rounded-sm bg-gray-100 dark:bg-gray-700">
                                    @if ($recipe->imageUrl())
                                        <img src="{{ $recipe->imageUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                                    @else
                                        <span class="flex h-full items-center justify-center text-2xl" aria-hidden="true">{{ $recipe->categories->first()?->icon ?: '🍽️' }}</span>
                                    @endif
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $recipe->title }}</span>
                                    <span class="flex flex-wrap gap-x-3 text-xs text-gray-500 dark:text-gray-400">
                                        @if ($recipe->totalTime())<span>⏱ {{ $recipe->totalTime() }} {{ __('min') }}</span>@endif
                                        @if ($recipe->servings)<span>🍽 {{ trans_choice(':count serving|:count servings', $recipe->servings) }}</span>@endif
                                        @if ($recipe->ratings_avg_rating)<span class="text-amber-600 dark:text-amber-400">★ {{ number_format((float) $recipe->ratings_avg_rating, 1, ',', '') }}</span>@endif
                                        @if (isset($pantryMatches[$recipe->id]))<span class="text-emerald-700 dark:text-emerald-300">{{ $pantryMatches[$recipe->id]['percent'] }} % {{ __('at home') }}</span>@endif
                                        @if ($recipe->categories->isNotEmpty())<span class="truncate">{{ $recipe->categories->map(fn ($c) => trim($c->icon.' '.$c->name))->implode(' · ') }}</span>@endif
                                    </span>
                                </span>
                                <x-audience-badge :model="$recipe" quiet />
                            </a>
                            <button type="button" wire:click="toggleFavorite({{ $recipe->id }})" class="shrink-0 px-1 text-lg leading-none" aria-pressed="{{ $recipe->favoritedBy->isNotEmpty() ? 'true' : 'false' }}" aria-label="{{ __('Favorite') }}">{{ $recipe->favoritedBy->isNotEmpty() ? '♥' : '♡' }}</button>
                        </li>
                    @empty
                        <li class="p-8 text-center text-gray-500 dark:text-gray-400">{{ $filtered ? __('No recipes match your filter.') : ($archived ? __('The archive is empty.') : __('No recipes yet – add your first one!')) }}</li>
                    @endforelse
                </ul>
            @elseif ($view === 'table')
                <div class="overflow-x-auto rounded-lg bg-white shadow-xs ring-1 ring-gray-200/60 dark:bg-gray-800 dark:ring-gray-700" wire:loading.class="opacity-50">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-start text-xs uppercase tracking-wide text-gray-500 dark:bg-gray-900/40 dark:text-gray-400">
                            <tr>
                                <th class="px-3 py-2"><span class="sr-only">{{ __('Select') }}</span></th>
                                <th class="px-3 py-2 text-start font-medium">{{ __('Title') }}</th>
                                <th class="px-3 py-2 text-start font-medium">{{ __('Categories') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ __('Total time') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ __('Servings') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ __('Rating') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ __('Cooked') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ __('Added') }}</th>
                                <th class="px-3 py-2"><span class="sr-only">{{ __('Favorite') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($recipes as $recipe)
                                <tr wire:key="recipe-row-{{ $recipe->id }}" class="hover:bg-gray-50 dark:hover:bg-gray-700/40" :class="has({{ $recipe->id }}) && 'bg-indigo-50 dark:bg-indigo-900/20'">
                                    <td class="px-3 py-2"><button type="button" x-on:click="toggle({{ $recipe->id }})" :aria-pressed="has({{ $recipe->id }})" aria-label="{{ __('Select') }}" class="flex h-6 w-6 items-center justify-center rounded-full text-xs transition active:scale-90" :class="has({{ $recipe->id }}) ? 'bg-indigo-600 text-white' : 'text-gray-500 dark:text-gray-400 ring-1 ring-gray-300 dark:ring-gray-600'"><span x-show="has({{ $recipe->id }})">✓</span></button></td>
                                    <td class="max-w-xs px-3 py-2"><a href="{{ route('recipes.show', $recipe) }}" wire:navigate class="block truncate font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $recipe->title }}</a></td>
                                    <td class="max-w-[14rem] truncate px-3 py-2 text-gray-600 dark:text-gray-400">{{ $recipe->categories->map(fn ($c) => trim($c->icon.' '.$c->name))->implode(' · ') }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end tabular-nums text-gray-600 dark:text-gray-400">{{ $recipe->totalTime() ? $recipe->totalTime().' '.__('min') : '–' }}</td>
                                    <td class="px-3 py-2 text-end tabular-nums text-gray-600 dark:text-gray-400">{{ $recipe->servings ?: '–' }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end tabular-nums text-amber-600 dark:text-amber-400">{{ $recipe->ratings_avg_rating ? '★ '.number_format((float) $recipe->ratings_avg_rating, 1, ',', '') : '–' }}</td>
                                    <td class="px-3 py-2 text-end tabular-nums text-gray-600 dark:text-gray-400">{{ $recipe->cooked_count ?: '–' }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-end tabular-nums text-gray-600 dark:text-gray-400">{{ $recipe->created_at?->format('d.m.Y') }}</td>
                                    <td class="px-3 py-2 text-end"><button type="button" wire:click="toggleFavorite({{ $recipe->id }})" class="text-lg leading-none" aria-pressed="{{ $recipe->favoritedBy->isNotEmpty() ? 'true' : 'false' }}" aria-label="{{ __('Favorite') }}">{{ $recipe->favoritedBy->isNotEmpty() ? '♥' : '♡' }}</button></td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="p-8 text-center text-gray-500 dark:text-gray-400">{{ $filtered ? __('No recipes match your filter.') : ($archived ? __('The archive is empty.') : __('No recipes yet – add your first one!')) }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @else
            <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" wire:loading.class="opacity-50">
                @forelse ($recipes as $recipe)
                    <li wire:key="recipe-{{ $recipe->id }}" class="group relative overflow-hidden rounded-lg bg-white dark:bg-gray-800 shadow-xs ring-1 ring-gray-200/60 dark:ring-gray-700 hover:ring-indigo-300" :class="has({{ $recipe->id }}) && 'ring-2 ring-indigo-500 dark:ring-indigo-400'">
                        <button type="button" x-on:click="toggle({{ $recipe->id }})" :aria-pressed="has({{ $recipe->id }})" aria-label="{{ __('Select') }}" class="absolute start-2 top-2 z-10 flex h-7 w-7 items-center justify-center rounded-full text-sm shadow-sm transition active:scale-90" :class="has({{ $recipe->id }}) ? 'bg-indigo-600 text-white' : 'bg-white/90 text-gray-500 dark:text-gray-400 dark:bg-gray-900/80'"><span x-show="has({{ $recipe->id }})">✓</span><span x-show="!has({{ $recipe->id }})" aria-hidden="true">○</span></button>
                        <a href="{{ route('recipes.show', $recipe) }}" wire:navigate class="block">
                            <div class="aspect-[4/3] bg-gray-100 dark:bg-gray-700">
                                @if ($recipe->imageUrl())
                                    <img src="{{ $recipe->imageUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                                @else
                                    <div class="flex h-full items-center justify-center text-5xl" aria-hidden="true">{{ $recipe->categories->first()?->icon ?: '🍽️' }}</div>
                                @endif
                            </div>
                            <div class="p-3">
                                <h3 class="font-semibold text-gray-900 dark:text-gray-100 line-clamp-2">{{ $recipe->title }}</h3>
                                <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                    @if ($recipe->totalTime())
                                        <span>⏱ {{ $recipe->totalTime() }} {{ __('min') }}</span>
                                    @endif
                                    @if ($recipe->servings)
                                        <span>🍽 {{ trans_choice(':count serving|:count servings', $recipe->servings) }}</span>
                                    @endif
                                    <x-audience-badge :model="$recipe" quiet />
                                </p>
                                @if ($recipe->ratings_avg_rating)
                                    <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">★ {{ number_format((float) $recipe->ratings_avg_rating, 1, ',', '') }}</p>
                                @endif
                                @if (isset($pantryMatches[$recipe->id]))
                                    @php($pantryMatch = $pantryMatches[$recipe->id])
                                    <p class="mt-2 text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ __(':matched of :total ingredients at home', ['matched' => count($pantryMatch['matched']), 'total' => count($pantryMatch['matched']) + count($pantryMatch['missing'])]) }} ({{ $pantryMatch['percent'] }} %)</p>
                                    @if ($pantryMatch['missing'] !== [])
                                        <p class="mt-0.5 line-clamp-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Missing') }}: {{ implode(', ', $pantryMatch['missing']) }}</p>
                                    @endif
                                @endif
                                @if ($recipe->categories->isNotEmpty())
                                    <p class="mt-2 truncate text-xs text-gray-500 dark:text-gray-400">{{ $recipe->categories->map(fn ($c) => trim($c->icon.' '.$c->name))->implode(' · ') }}</p>
                                @endif
                            </div>
                        </a>
                        <button
                            type="button"
                            wire:click="toggleFavorite({{ $recipe->id }})"
                            class="absolute end-2 top-2 rounded-full bg-white/90 dark:bg-gray-900/80 px-2 py-1 text-lg leading-none shadow-sm"
                            aria-pressed="{{ $recipe->favoritedBy->isNotEmpty() ? 'true' : 'false' }}"
                            aria-label="{{ __('Favorite') }}"
                        >{{ $recipe->favoritedBy->isNotEmpty() ? '♥' : '♡' }}</button>
                    </li>
                @empty
                    <li class="col-span-full">
                        @if ($filtered || $archived)
                            <x-empty-state icon="magnifying-glass" :title="$filtered ? __('No recipes match your filter.') : __('The archive is empty.')" />
                        @else
                            <x-empty-state icon="book-open" :title="__('No recipes yet – add your first one!')" :text="__('Write one down yourself or take it over from a website or photo – ingredients then go to the shopping list with one tap.')">
                                <a href="{{ route('recipes.create') }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500">{{ __('New recipe') }}</a>
                                <a href="{{ route('recipes.import') }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg bg-white px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-600">{{ __('Import') }}</a>
                            </x-empty-state>
                        @endif
                    </li>
                @endforelse
            </ul>
            @endif

            @if ($total > $recipes->count())
                <div class="flex justify-center" wire:key="more-{{ $shown }}" x-intersect.margin.600px="$wire.more()">
                    <x-secondary-button wire:click="more" wire:loading.attr="disabled" wire:target="more">{{ __('Show more') }}</x-secondary-button>
                </div>
            @endif

            {{-- Selection action bar: appears when recipes are picked (cookbook/ZIP of exactly those). --}}
            <div
                x-show="selected.length"
                x-cloak
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 translate-y-4"
                x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100 translate-y-0"
                x-transition:leave-end="opacity-0 translate-y-4"
                class="fixed inset-x-0 bottom-4 z-40 mx-auto flex w-fit max-w-[calc(100vw-2rem)] flex-wrap items-center gap-2 rounded-2xl border border-gray-200/60 bg-white/85 px-3 py-2 shadow-lg backdrop-blur-xl dark:border-gray-700/60 dark:bg-gray-800/85"
                role="region"
                aria-label="{{ __('Selection') }}"
            >
                <span class="px-1 text-sm font-medium text-gray-700 dark:text-gray-200"><span x-text="selected.length"></span> {{ __('selected') }}</span>
                <button type="button" x-on:click="location.href = @js(route('recipes.cookbook.plan')) + '?ids=' + selected.join(',')" class="rounded-full bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-indigo-500 active:scale-95">📕 {{ __('Cookbook') }}</button>
                <button type="button" x-on:click="open(@js(route('recipes.archive')))" class="rounded-full bg-white px-3 py-1.5 text-sm font-medium text-gray-700 ring-1 ring-gray-300 transition hover:bg-gray-50 active:scale-95 dark:bg-gray-700 dark:text-gray-200 dark:ring-gray-600">🗂️ {{ __('Export as ZIP') }}</button>
                <button type="button" x-on:click="selected = []" class="rounded-full px-2.5 py-1.5 text-sm text-gray-500 transition hover:text-gray-800 active:scale-95 dark:text-gray-400 dark:hover:text-gray-100" aria-label="{{ __('Clear selection') }}">✕</button>
            </div>
        </div>
    </div>
</div>
