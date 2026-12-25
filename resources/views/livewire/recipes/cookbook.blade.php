<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Cookbook;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Support\CookbookPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Plans a cookbook PDF: which recipes, grouped how, in which chapters. Every change is saved at once.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Locked]
    public int $bookId = 0;

    public string $title = '';

    public string $intro = '';

    public string $scope = 'all';

    public string $group = 'category';

    public string $sort = 'title';

    public bool $dividers = true;

    public bool $index = true;

    public bool $photos = true;

    public string $newChapter = '';

    /** The chapter whose recipes are on screen. */
    public string $open = '';

    public function mount(): void
    {
        $this->mountInteractsWithHousehold();
        $wanted = $this->books()->find((int) request()->query('book'));
        $this->show($wanted ?? $this->fromFilter() ?? $this->books()->latest('updated_at')->first() ?? $this->make(__('Our recipes'), ['scope' => 'all']));
    }

    private function books(): mixed
    {
        return Cookbook::query()->where('user_id', $this->currentUser()->id)->where('household_id', $this->householdId);
    }

    /**
     * Coming from the recipe list: the same category, tag, favorites or selection. A book of that
     * name with that scope is opened again.
     */
    private function fromFilter(): ?Cookbook
    {
        $ids = array_values(array_filter(array_map(intval(...), explode(',', (string) request()->query('ids', '')))));
        $category = RecipeCategory::where('household_id', $this->householdId)->find((int) request()->query('category'));
        $tag = mb_substr(trim((string) request()->query('tag', '')), 0, 100);

        [$title, $scope] = match (true) {
            $ids !== [] => [__('Selected recipes'), 'ids'],
            $category !== null => [$category->name, 'category:'.$category->id],
            $tag !== '' => ['#'.$tag, 'tag:'.$tag],
            request()->boolean('favorites') => [__('Favorites'), 'favorites'],
            default => [null, 'all'],
        };

        if ($title === null) {
            return null;
        }

        $book = $this->books()->latest('id')->get()->first(fn (Cookbook $book): bool => ($book->settings['scope'] ?? null) === $scope) ?? $this->make($title, ['scope' => $scope]);

        if ($scope === 'ids') {
            $book->update(['settings' => CookbookPlan::clean(['ids' => $ids, 'hidden' => []] + ($book->settings ?? []))]);
        }

        return $book;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function make(string $title, array $settings): Cookbook
    {
        return Cookbook::create(['household_id' => $this->householdId, 'user_id' => $this->currentUser()->id, 'title' => mb_substr($title, 0, 80), 'settings' => CookbookPlan::clean($settings)]);
    }

    private function show(Cookbook $book): void
    {
        $settings = CookbookPlan::clean($book->settings ?? []);
        $this->bookId = $book->id;
        $this->title = $book->title;
        $this->open = '';

        foreach (['intro', 'scope', 'group', 'sort', 'dividers', 'index', 'photos'] as $key) {
            $this->{$key} = $settings[$key];
        }
    }

    private function book(): Cookbook
    {
        return $this->books()->findOrFail($this->bookId);
    }

    private function plan(): CookbookPlan
    {
        return CookbookPlan::for($this->currentUser(), (int) $this->householdId, $this->book()->settings);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function change(array $changes): void
    {
        $book = $this->book();
        $book->update(['settings' => CookbookPlan::clean($changes + CookbookPlan::clean($book->settings ?? []))]);
    }

    public function choose(int $id): void
    {
        $this->show($this->books()->findOrFail($id));
    }

    public function create(): void
    {
        $this->show($this->make(__('New cookbook'), []));
    }

    public function delete(): void
    {
        $this->deleteWithUndo($this->book());
        $this->show($this->books()->latest('updated_at')->first() ?? $this->make(__('Our recipes'), []));
    }

    public function updated(string $property): void
    {
        if ($property === 'title') {
            $this->title = mb_substr(trim($this->title), 0, 80) ?: __('Our recipes');
            $this->book()->update(['title' => $this->title]);
        } elseif (in_array($property, ['intro', 'scope', 'group', 'sort', 'dividers', 'index', 'photos'], true)) {
            $this->change([$property => $this->{$property}]);
            $this->{$property} = CookbookPlan::clean($this->book()->settings ?? [])[$property];
        }
    }

    // ── Chapters ─────────────────────────────────────────────────────
    public function addChapter(): void
    {
        $name = mb_substr(trim($this->newChapter), 0, 80);

        if ($name === '') {
            return;
        }

        $settings = $this->plan()->settings;
        $key = 'own:'.Str::lower(Str::random(8));
        $this->change(['own' => [...$settings['own'], $key], 'names' => [$key => $name] + $settings['names']]);
        $this->newChapter = '';
        $this->open = $key;
    }

    /**
     * Only own chapters go; their recipes return to where they belong.
     */
    public function removeChapter(string $key): void
    {
        $settings = $this->plan()->settings;
        $this->change([
            'own' => array_diff($settings['own'], [$key]),
            'names' => array_diff_key($settings['names'], [$key => true]),
            'moved' => array_filter($settings['moved'], fn (string $target): bool => $target !== $key),
        ]);
    }

    public function renameChapter(string $key, string $name): void
    {
        $plan = $this->plan();
        $name = trim($name);

        if (isset($plan->names()[$key])) {
            $names = array_diff_key($plan->settings['names'], [$key => true]);
            $default = in_array($key, $plan->settings['own'], true) ? null : $plan->names()[$key];
            $this->change(['names' => $name === '' || $name === $default ? $names : [$key => $name] + $names]);
        }
    }

    public function toggleChapter(string $key): void
    {
        $off = $this->plan()->settings['off'];
        $this->change(['off' => in_array($key, $off, true) ? array_diff($off, [$key]) : [...$off, $key]]);
    }

    /**
     * To a place among the chapters on screen (dragging and the arrows).
     */
    public function moveChapter(string $key, int $position): void
    {
        $plan = $this->plan();
        $keys = array_column($plan->chapters(), 'key');

        if (! in_array($key, $keys, true)) {
            return;
        }

        $keys = array_values(array_diff($keys, [$key]));
        array_splice($keys, max(0, min(count($keys), $position)), 0, [$key]);
        $this->change(['order' => [$plan->settings['group'] => $keys] + $plan->settings['order']]);
    }

    public function moveRecipe(int $id, string $key): void
    {
        $settings = $this->plan()->settings;
        $moved = array_diff_key($settings['moved'], [$id => true]);
        $this->change(['moved' => isset($this->plan()->names()[$key]) ? $moved + [$id => $key] : $moved]);
    }

    public function toggleRecipe(int $id): void
    {
        $hidden = $this->plan()->settings['hidden'];
        $this->change(['hidden' => in_array($id, $hidden, true) ? array_diff($hidden, [$id]) : [...$hidden, $id]]);
    }

    public function with(): array
    {
        $plan = $this->plan();
        $recipes = $plan->recipes();
        $chapters = $plan->chapters($recipes);
        $printed = collect($chapters)->where('on', true);
        $count = (int) $printed->sum(fn (array $chapter): int => $chapter['recipes']->count());
        $categories = RecipeCategory::where('household_id', $this->householdId)->orderBy('position')->orderBy('name')->get();
        $scopes = ['all' => __('All recipes'), 'favorites' => __('Favorites')] + $categories->mapWithKeys(fn (RecipeCategory $category): array => ['category:'.$category->id => trim($category->icon.' '.$category->name)])->all();

        if (! isset($scopes[$this->scope])) {
            $scopes[$this->scope] = $this->scope === 'ids' ? __('Selected recipes') : '#'.Str::after($this->scope, ':');
        }

        return [
            'books' => $this->books()->orderBy('id')->get(['id', 'title']),
            'chapters' => $chapters,
            'chapterNames' => array_map(fn (string $key, string $name): array => ['key' => $key, 'name' => $plan->settings['names'][$key] ?? $name], array_keys($plan->names()), $plan->names()),
            'hidden' => $recipes->whereIn('id', $plan->settings['hidden']),
            'count' => $count,
            'chapterCount' => $printed->filter(fn (array $chapter): bool => $chapter['recipes']->isNotEmpty())->count(),
            'parts' => (int) ceil($count / CookbookPlan::PER_PART),
            'scopes' => $scopes,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Make a cookbook')" :back="[route('recipes.index'), __('All recipes')]" />
    </x-slot>

    @php($card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-5 dark:bg-gray-800')
    @php($field = 'mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200')
    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6 lg:px-8">
            <div class="-mx-4 flex items-center gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
                @foreach ($books as $book)
                    <button type="button" wire:key="book-{{ $book->id }}" wire:click="choose({{ $book->id }})" @if ($book->id === $bookId) aria-current="true" @endif @class(['min-h-10 shrink-0 rounded-full px-4 text-sm font-medium', 'bg-indigo-600 text-white' => $book->id === $bookId, 'bg-white text-gray-700 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700' => $book->id !== $bookId])>{{ $book->title }}</button>
                @endforeach
                <button type="button" wire:click="create" class="min-h-10 shrink-0 rounded-full border border-dashed border-gray-300 px-4 text-sm text-gray-600 dark:border-gray-600 dark:text-gray-300">+ {{ __('New cookbook') }}</button>
            </div>

            <div class="grid items-start gap-4 lg:grid-cols-[20rem_minmax(0,1fr)]">
                <section class="{{ $card }} space-y-4" aria-label="{{ __('The book') }}">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Title') }}
                        <input type="text" wire:model.blur="title" maxlength="80" class="{{ $field }}">
                    </label>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Which recipes') }}
                        <select wire:model.live="scope" class="{{ $field }}">
                            @foreach ($scopes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Chapters by') }}
                        <select wire:model.live="group" class="{{ $field }}">
                            @foreach (\App\Support\CookbookPlan::groupLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Order within a chapter') }}
                        <select wire:model.live="sort" class="{{ $field }}">
                            @foreach (\App\Support\CookbookPlan::sortLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                    </label>
                    <div class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                        @foreach (['dividers' => __('A title page for each chapter'), 'photos' => __('Photos'), 'index' => __('Recipes from A to Z at the end')] as $key => $label)
                            <label class="flex min-h-10 items-center gap-3"><input type="checkbox" wire:model.live="{{ $key }}" class="size-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ $label }}</label>
                        @endforeach
                    </div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Words on the cover') }}
                        <textarea wire:model.blur="intro" rows="2" maxlength="1000" placeholder="{{ __('e.g. For Lena, with love from grandma’s kitchen') }}" class="{{ $field }}"></textarea>
                    </label>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <a href="{{ route('pdf.editor') }}" wire:navigate class="py-2 text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Colour, font and paper') }}</a>
                        @if ($books->count() > 1)<button type="button" wire:click="delete" class="py-2 text-red-600 hover:underline dark:text-red-400">{{ __('Delete this cookbook') }}</button>@endif
                    </div>
                </section>

                <div class="space-y-4">
                    <section class="{{ $card }} flex flex-wrap items-center gap-3" aria-label="{{ __('Cookbook as PDF') }}">
                        <p class="min-w-0 flex-1 basis-48 text-sm text-gray-700 dark:text-gray-300" role="status">
                            <span class="block text-lg font-semibold text-gray-900 dark:text-gray-100">{{ trans_choice(':count recipe|:count recipes', $count) }}</span>
                            {{ trans_choice('in :count chapter|in :count chapters', $chapterCount) }}@if ($parts > 1) · {{ __('in parts of :count recipes each', ['count' => \App\Support\CookbookPlan::PER_PART]) }}@endif
                        </p>
                        @for ($part = 1; $part <= $parts; $part++)
                            <a href="{{ route('recipes.cookbook', array_filter(['book' => $bookId, 'part' => $parts > 1 ? $part : null])) }}" download target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500"><x-icon name="book-open" class="size-5" />{{ $parts > 1 ? __('PDF part :part', ['part' => $part]) : __('Make the PDF') }}</a>
                        @endfor
                    </section>

                    <section class="{{ $card }}" aria-labelledby="chapters-heading">
                        <h3 id="chapters-heading" class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('Chapters') }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Drag them into order, rename or leave them out. Tap the number to move single recipes. Every recipe is printed once.') }}</p>

                        <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-700" x-sort="$wire.moveChapter($item, $position)">
                            @foreach ($chapters as $chapter)
                                <li wire:key="chapter-{{ $bookId }}-{{ $chapter['key'] }}" x-sort:item="@js($chapter['key'])" class="bg-white py-2 dark:bg-gray-800">
                                    <div class="flex items-center gap-1 sm:gap-2">
                                        <span x-sort:handle class="cursor-grab touch-none px-1 py-2 text-gray-400 dark:text-gray-500" aria-hidden="true">⠿</span>
                                        @if ($chapter['color'])<span class="size-3 shrink-0 rounded-full" style="background: {{ $chapter['color'] }}" aria-hidden="true"></span>@endif
                                        <input type="text" value="{{ $chapter['title'] }}" maxlength="80" wire:key="name-{{ $chapter['key'] }}-{{ md5($chapter['title']) }}" wire:change="renameChapter('{{ $chapter['key'] }}', $event.target.value)" aria-label="{{ __('Name of the chapter') }}" @class(['min-h-10 min-w-0 flex-1 rounded-lg border-transparent bg-transparent px-2 font-medium hover:border-gray-300 focus:border-indigo-500 dark:hover:border-gray-600', 'text-gray-900 dark:text-gray-100' => $chapter['on'], 'text-gray-500 line-through dark:text-gray-400' => ! $chapter['on']])>
                                        <button type="button" wire:click="$set('open', '{{ $open === $chapter['key'] ? '' : $chapter['key'] }}')" aria-expanded="{{ $open === $chapter['key'] ? 'true' : 'false' }}" aria-label="{{ __('Recipes of :chapter', ['chapter' => $chapter['title']]) }}" class="inline-flex min-h-10 shrink-0 items-center gap-1 rounded-lg px-2 text-sm tabular-nums text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ $chapter['recipes']->count() }}<x-icon name="chevron-down" @class(['size-4 transition-transform', 'rotate-180' => $open === $chapter['key']]) /></button>
                                        <span class="hidden shrink-0 sm:flex">
                                            <button type="button" wire:click="moveChapter('{{ $chapter['key'] }}', {{ $loop->index - 1 }})" @disabled($loop->first) class="size-10 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30 dark:hover:bg-gray-700" aria-label="{{ __('Move up') }}">↑</button>
                                            <button type="button" wire:click="moveChapter('{{ $chapter['key'] }}', {{ $loop->index + 1 }})" @disabled($loop->last) class="size-10 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30 dark:hover:bg-gray-700" aria-label="{{ __('Move down') }}">↓</button>
                                        </span>
                                        @if ($chapter['own'])
                                            <button type="button" wire:click="removeChapter('{{ $chapter['key'] }}')" class="flex size-10 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-red-600 dark:hover:bg-gray-700" aria-label="{{ __('Remove the chapter') }}" title="{{ __('Remove the chapter') }}"><x-icon name="trash" class="size-5" /></button>
                                        @else
                                            <input type="checkbox" wire:click="toggleChapter('{{ $chapter['key'] }}')" @checked($chapter['on']) wire:key="on-{{ $chapter['key'] }}-{{ $chapter['on'] ? 1 : 0 }}" class="mx-2.5 size-5 shrink-0 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900" aria-label="{{ __('Print :chapter', ['chapter' => $chapter['title']]) }}" title="{{ __('In the book') }}">
                                        @endif
                                    </div>
                                    @if ($open === $chapter['key'])
                                        <ul class="mb-2 mt-1 space-y-1 ps-7 text-sm">
                                            @forelse ($chapter['recipes'] as $recipe)
                                                <li wire:key="recipe-{{ $recipe->id }}" class="flex flex-wrap items-center gap-x-2 max-sm:pb-2 sm:flex-nowrap">
                                                    <span class="min-w-0 flex-1 break-words text-gray-800 dark:text-gray-200">{{ $recipe->title }}</span>
                                                    <select x-on:change="$wire.moveRecipe({{ $recipe->id }}, $event.target.value)" aria-label="{{ __('Chapter of :recipe', ['recipe' => $recipe->title]) }}" class="min-h-10 w-full rounded-lg border-gray-300 py-1 text-sm max-sm:order-last sm:w-48 sm:shrink-0 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                                                        @foreach ($chapterNames as $option)<option value="{{ $option['key'] }}" @selected($option['key'] === $chapter['key'])>{{ $option['name'] }}</option>@endforeach
                                                    </select>
                                                    <button type="button" wire:click="toggleRecipe({{ $recipe->id }})" class="flex size-10 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Leave out :recipe', ['recipe' => $recipe->title]) }}" title="{{ __('Leave out') }}"><x-icon name="x-mark" class="size-5" /></button>
                                                </li>
                                            @empty
                                                <li class="py-2 text-gray-600 dark:text-gray-400">{{ __('Still empty. Open another chapter and choose this one next to a recipe.') }}</li>
                                            @endforelse
                                        </ul>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($chapters === [])
                            <p class="py-6 text-center text-sm text-gray-600 dark:text-gray-400">{{ __('No recipes here. Choose others under “Which recipes”.') }}</p>
                        @endif

                        <form wire:submit="addChapter" class="mt-3 flex gap-2">
                            <input type="text" wire:model="newChapter" maxlength="80" placeholder="{{ __('Own chapter, e.g. Grandma’s classics') }}" aria-label="{{ __('Own chapter') }}" class="min-h-10 min-w-0 flex-1 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                            <x-secondary-button type="submit">{{ __('Add') }}</x-secondary-button>
                        </form>
                    </section>

                    @if ($hidden->isNotEmpty())
                        <section class="{{ $card }}" aria-labelledby="hidden-heading">
                            <h3 id="hidden-heading" class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Left out') }}</h3>
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($hidden as $recipe)
                                    <button type="button" wire:key="hidden-{{ $recipe->id }}" wire:click="toggleRecipe({{ $recipe->id }})" class="min-h-9 rounded-full bg-gray-100 px-3 text-sm text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200" title="{{ __('Back into the book') }}">+ {{ $recipe->title }}</button>
                                @endforeach
                            </div>
                        </section>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
