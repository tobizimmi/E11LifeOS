<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Recipe;
use App\Models\RecipeNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Own notes on a recipe. Nobody else sees them, not even in a shared household.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $recipeId;

    public string $body = '';

    public ?int $editingId = null;

    public string $editBody = '';

    /** Text of the note deleted last, for "Undo". */
    #[Locked]
    public ?string $removed = null;

    public function mount(int $recipeId): void
    {
        $this->resolveHousehold();
        $this->recipeId = $recipeId;
        $this->recipe();
    }

    private function recipe(): Recipe
    {
        return Recipe::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->recipeId);
    }

    /**
     * @return Builder<RecipeNote>
     */
    private function mine(): Builder
    {
        return RecipeNote::query()->where('recipe_id', $this->recipe()->id)->where('user_id', Auth::id());
    }

    public function add(): void
    {
        $data = $this->validate(['body' => ['required', 'string', 'max:5000']]);
        $this->recipe()->notes()->create(['user_id' => Auth::id(), 'body' => trim($data['body'])]);
        $this->reset('body');
    }

    public function edit(int $id): void
    {
        $this->resetValidation();
        $this->editBody = $this->mine()->findOrFail($id)->body;
        $this->editingId = $id;
    }

    public function save(): void
    {
        $data = $this->validate(['editBody' => ['required', 'string', 'max:5000']]);
        $this->mine()->findOrFail($this->editingId)->update(['body' => trim($data['editBody'])]);
        $this->reset('editingId', 'editBody');
    }

    public function delete(int $id): void
    {
        $note = $this->mine()->findOrFail($id);
        $this->removed = $note->body;
        $note->delete();
        $this->reset('editingId', 'editBody');
        $this->dispatch('toast', message: __('Deleted.'), action: ['label' => __('Undo'), 'event' => 'recipe-note-undo']);
    }

    #[On('recipe-note-undo')]
    public function undo(): void
    {
        if ($this->removed !== null) {
            $this->recipe()->notes()->create(['user_id' => Auth::id(), 'body' => $this->removed]);
            $this->removed = null;
        }
    }

    public function with(): array
    {
        return ['notes' => $this->mine()->latest('id')->get()];
    }
}; ?>

@php($field = 'block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300')
<section id="my-notes" class="space-y-3 rounded-lg bg-white p-5 shadow-xs dark:bg-gray-800">
    <div>
        <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('My notes') }}</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">🔒 {{ __('Only you see these.') }}</p>
    </div>
    <form wire:submit="add" class="space-y-2">
        <textarea wire:model="body" rows="2" class="{{ $field }}" placeholder="{{ __('e.g. Next time less salt, 5 minutes longer in the oven') }}" aria-label="{{ __('New note') }}"></textarea>
        <x-input-error :messages="$errors->get('body')" />
        <x-secondary-button type="submit">{{ __('Add note') }}</x-secondary-button>
    </form>
    @if ($notes->isNotEmpty())
        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($notes as $note)
                <li wire:key="note-{{ $note->id }}" class="py-3 text-sm">
                    @if ($editingId === $note->id)
                        <form wire:submit="save" class="space-y-2">
                            <textarea wire:model="editBody" rows="3" class="{{ $field }}" aria-label="{{ __('Edit note') }}"></textarea>
                            <x-input-error :messages="$errors->get('editBody')" />
                            <div class="flex items-center gap-3">
                                <x-secondary-button type="submit">{{ __('Save') }}</x-secondary-button>
                                <button type="button" wire:click="$set('editingId', null)" class="min-h-9 text-gray-500 underline dark:text-gray-400">{{ __('Cancel') }}</button>
                            </div>
                        </form>
                    @else
                        <p class="whitespace-pre-line break-words text-gray-800 dark:text-gray-200">{{ $note->body }}</p>
                        <p class="mt-1 flex items-center gap-4 text-xs text-gray-500 dark:text-gray-400">
                            <span>{{ $note->created_at->format('d.m.Y') }}</span>
                            <button type="button" wire:click="edit({{ $note->id }})" class="min-h-9 underline">{{ __('Edit') }}</button>
                            <button type="button" wire:click="delete({{ $note->id }})" class="min-h-9 underline">{{ __('Delete') }}</button>
                        </p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
