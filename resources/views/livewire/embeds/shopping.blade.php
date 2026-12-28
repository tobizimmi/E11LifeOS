<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Support\Modules\ModuleAccess;
use App\Support\ShoppingLists;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * A shopping list inside a page: ticking and adding work in place.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $listId;

    public string $text = '';

    public function boot(): void
    {
        // The page's own module is checked by EnsureModuleAllowed, the one of the list here.
        abort_unless(ModuleAccess::allows(Auth::user(), 'shopping'), 404);
    }

    private function findList(): ?ShoppingList
    {
        return ShoppingList::where('household_id', $this->householdId)->find($this->listId);
    }

    public function add(): void
    {
        $this->validate(['text' => ['required', 'string', 'max:500']]);
        ShoppingLists::addFromText($this->findList() ?? abort(404), $this->text, Auth::id());
        $this->reset('text');
    }

    public function tick(int $id): void
    {
        $entry = ShoppingListEntry::where('household_id', $this->householdId)->where('shopping_list_id', $this->listId)->findOrFail($id);
        $entry->update(['checked' => true]);
        $this->dispatch('toast', message: __(':item ticked off.', ['item' => $entry->label]), action: ['label' => __('Undo'), 'event' => 'embed-shopping-undo', 'params' => ['entryId' => $entry->id]]);
    }

    #[On('embed-shopping-undo')]
    public function undo(int $entryId): void
    {
        ShoppingListEntry::where('household_id', $this->householdId)->where('shopping_list_id', $this->listId)->find($entryId)?->update(['checked' => false]);
    }

    public function with(): array
    {
        $list = $this->findList();

        return ['list' => $list, 'entries' => $list ? ShoppingListEntry::where('shopping_list_id', $list->id)->where('checked', false)->orderBy('position')->orderBy('id')->get() : collect()];
    }
}; ?>

<section class="page-live">
    @if (! $list)
        <p class="p-3 text-sm text-gray-500 dark:text-gray-400">🛒 {{ __('This shopping list no longer exists.') }}</p>
    @else
        <div class="flex items-center justify-between gap-3 px-3 pt-3">
            <a href="{{ route('shopping-list.index', ['list' => $list->id]) }}" wire:navigate class="min-w-0 truncate text-sm font-semibold text-gray-700 hover:underline dark:text-gray-200">{{ $list->icon ?: '🛒' }} {{ $list->name }}</a>
            @if ($entries->isNotEmpty())<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entries->count() }}</span>@endif
        </div>
        <ul class="px-1 py-1">
            @forelse ($entries as $entry)
                <li wire:key="embed-shopping-{{ $entry->id }}">
                    <label class="flex min-h-[2.75rem] cursor-pointer items-center gap-3 rounded-lg px-2 hover:bg-gray-50 dark:hover:bg-gray-700/40">
                        <input type="checkbox" wire:click="tick({{ $entry->id }})" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600">
                        <span class="min-w-0 flex-1 break-words text-sm text-gray-900 dark:text-gray-100">{{ $entry->label }}</span>
                        @if ($entry->quantity)<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $entry->quantity }}</span>@endif
                    </label>
                </li>
            @empty
                <li class="px-2 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Everything bought – the list is empty.') }}</li>
            @endforelse
        </ul>
        <form wire:submit="add" class="flex items-center gap-2 border-t border-gray-100 px-3 py-2 dark:border-gray-700">
            <input type="text" wire:model="text" maxlength="500" enterkeyhint="done" placeholder="{{ __('Add, e.g. “2 l milk, bread”') }}" aria-label="{{ __('Add to shopping list') }}" class="min-w-0 flex-1 border-0 bg-transparent p-1 text-sm text-gray-900 placeholder:text-gray-400 focus:ring-0 dark:text-gray-100">
            <button type="submit" class="shrink-0 rounded-full p-2 text-indigo-600 hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-gray-700" aria-label="{{ __('Add') }}"><x-icon name="plus" class="h-5 w-5" /></button>
        </form>
    @endif
</section>
