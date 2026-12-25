<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RecipeCategory;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

/**
 * The recipe categories of the household: on their own page and in the settings.
 */
new class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    public string $name = '';

    public string $icon = '';

    private function findCategory(int $id): RecipeCategory
    {
        return RecipeCategory::where('household_id', $this->householdId)->findOrFail($id);
    }

    public function create(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('recipe_categories', 'name')->where('household_id', $this->householdId)],
            'icon' => ['nullable', 'string', 'max:16'],
        ]);

        RecipeCategory::create([
            'household_id' => $this->householdId,
            'name' => trim($this->name),
            'icon' => trim($this->icon) ?: null,
            'position' => (int) RecipeCategory::where('household_id', $this->householdId)->max('position') + 1,
        ]);

        $this->reset('name', 'icon');
    }

    public function rename(int $id, string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);
        $category = $this->findCategory($id);

        if ($name !== '' && ! RecipeCategory::where('household_id', $this->householdId)->where('name', $name)->whereKeyNot($id)->exists()) {
            $category->update(['name' => $name]);
        }
    }

    public function changeIcon(int $id, string $icon): void
    {
        $this->findCategory($id)->update(['icon' => mb_substr(trim($icon), 0, 16) ?: null]);
    }

    public function changeColor(int $id, string $color): void
    {
        $this->findCategory($id)->update(['color' => in_array($color, RecipeCategory::COLORS, true) ? $color : null]);
    }

    public function move(int $id, int $direction): void
    {
        $categories = RecipeCategory::where('household_id', $this->householdId)->orderBy('position')->orderBy('name')->get()->values();
        $index = $categories->search(fn (RecipeCategory $category) => $category->id === $id);
        $target = $index + $direction;

        if ($index === false || ! isset($categories[$target])) {
            return;
        }

        $reordered = $categories->all();
        [$reordered[$index], $reordered[$target]] = [$reordered[$target], $reordered[$index]];

        foreach ($reordered as $position => $category) {
            $category->update(['position' => $position]);
        }
    }

    /**
     * Recipes stay; they only lose this category.
     */
    public function delete(int $id): void
    {
        $this->deleteWithUndo($this->findCategory($id));
    }

    public function with(): array
    {
        return [
            'categories' => RecipeCategory::where('household_id', $this->householdId)->withCount(['recipes' => fn ($query) => $query->cookbook()])->orderBy('position')->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="space-y-4">
    <div>
        <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ __('Recipe categories') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('For the whole household. The colour also marks the chapter in the cookbook.') }}</p>
    </div>

    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
        @forelse ($categories as $category)
            <li wire:key="category-{{ $category->id }}" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2 sm:flex-nowrap" x-data="{ colors: false }">
                <input type="text" value="{{ $category->icon }}" maxlength="16" aria-label="{{ __('Icon') }}" wire:change="changeIcon({{ $category->id }}, $event.target.value)" class="min-h-10 w-12 shrink-0 rounded-lg border-transparent bg-transparent px-1 text-center hover:border-gray-300 focus:border-indigo-500 dark:text-gray-200 dark:hover:border-gray-600" placeholder="＋">
                <input type="text" value="{{ $category->name }}" aria-label="{{ __('Name') }}" wire:change="rename({{ $category->id }}, $event.target.value)" class="min-h-10 min-w-0 flex-1 rounded-lg border-transparent bg-transparent px-2 font-medium text-gray-900 hover:border-gray-300 focus:border-indigo-500 dark:text-gray-100 dark:hover:border-gray-600">
                <span class="shrink-0 text-sm tabular-nums text-gray-600 dark:text-gray-400">{{ trans_choice(':count recipe|:count recipes', $category->recipes_count) }}</span>
                <span class="flex shrink-0 items-center max-sm:basis-full max-sm:justify-end">
                    <span class="relative" x-on:click.outside="colors = false" x-on:keydown.escape="colors = false">
                        <button type="button" x-on:click="colors = ! colors" x-bind:aria-expanded="colors" class="flex size-10 items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Colour of :category', ['category' => $category->name]) }}"><span @class(['size-5 rounded-full', 'border-2 border-dashed border-gray-400' => ! $category->displayColor()]) @if ($category->displayColor()) style="background: {{ $category->displayColor() }}" @endif></span></button>
                        <span x-show="colors" x-cloak class="absolute end-0 top-full z-20 grid w-48 grid-cols-4 gap-1 rounded-2xl bg-white p-2 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700">
                            @foreach (\App\Models\RecipeCategory::COLORS as $color)
                                <button type="button" wire:click="changeColor({{ $category->id }}, '{{ $color }}')" x-on:click="colors = false" class="flex size-10 items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Colour :number', ['number' => $loop->iteration]) }}" aria-pressed="{{ $category->displayColor() === $color ? 'true' : 'false' }}"><span @class(['size-6 rounded-full', 'ring-2 ring-gray-900 ring-offset-2 dark:ring-white dark:ring-offset-gray-800' => $category->displayColor() === $color]) style="background: {{ $color }}"></span></button>
                            @endforeach
                            <button type="button" wire:click="changeColor({{ $category->id }}, '')" x-on:click="colors = false" class="flex size-10 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('No colour') }}" title="{{ __('No colour') }}"><x-icon name="x-mark" class="size-5" /></button>
                        </span>
                    </span>
                    <button type="button" wire:click="move({{ $category->id }}, -1)" class="size-10 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30 dark:hover:bg-gray-700" @disabled($loop->first) aria-label="{{ __('Move up') }}">↑</button>
                    <button type="button" wire:click="move({{ $category->id }}, 1)" class="size-10 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30 dark:hover:bg-gray-700" @disabled($loop->last) aria-label="{{ __('Move down') }}">↓</button>
                    <button type="button" wire:click="delete({{ $category->id }})" class="flex size-10 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-red-600 dark:hover:bg-gray-700" aria-label="{{ __('Delete') }}"><x-icon name="trash" class="size-5" /></button>
                </span>
            </li>
        @empty
            <li class="py-4 text-sm text-gray-600 dark:text-gray-400">{{ __('No categories yet.') }}</li>
        @endforelse
    </ul>

    <form wire:submit="create" class="flex flex-wrap items-center gap-2">
        <x-text-input wire:model="icon" class="block w-14 text-center" maxlength="16" placeholder="🥗" aria-label="{{ __('Icon') }}" />
        <x-text-input wire:model="name" class="block min-w-0 flex-1" required placeholder="{{ __('New category, e.g. Desserts') }}" aria-label="{{ __('New category') }}" />
        <x-primary-button>{{ __('Add') }}</x-primary-button>
        <x-input-error :messages="$errors->get('name')" class="w-full" />
    </form>
</div>
