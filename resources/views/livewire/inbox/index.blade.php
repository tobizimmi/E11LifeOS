<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Item;
use App\Support\InboxActions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /**
     * The entry deleted last, for "Undo".
     *
     * @var array{row: array<string, mixed>, tags: list<string>}|null
     */
    #[Locked]
    public ?array $removed = null;

    /**
     * The entry turned into a task last, for "Undo".
     *
     * @var array{id: int, content: array<string, mixed>|null}|null
     */
    #[Locked]
    public ?array $converted = null;

    /**
     * @var array<string, string>
     */
    protected $listeners = ['item-captured' => '$refresh', 'inbox-updated' => '$refresh'];

    public function convertToTodo(int $id): void
    {
        $entry = $this->findVisibleItem(Item::TYPE_INBOX, $id);
        $this->converted = ['id' => $id, 'content' => $entry->content];
        InboxActions::toTask($entry);
        $this->dispatch('toast', message: __('Now a task.'), action: ['label' => __('Undo'), 'event' => 'inbox-undo-task']);
    }

    #[On('inbox-undo-task')]
    public function undoTask(): void
    {
        if ($this->converted) {
            $this->findVisibleItem(Item::TYPE_TODO, $this->converted['id'])->update(['type' => Item::TYPE_INBOX, 'content' => $this->converted['content'], 'done' => false]);
            $this->converted = null;
        }
    }

    /**
     * Turns the entry into a page and opens it, keeping its visibility.
     */
    public function convertToNote(int $id): void
    {
        $item = $this->findVisibleItem(Item::TYPE_INBOX, $id);
        InboxActions::toPage($item);

        $this->redirectRoute('pages.index', ['item' => $item->id], navigate: true);
    }

    /**
     * Moves the entry onto the (always shared) shopping list.
     */
    public function moveToShoppingList(int $id): void
    {
        InboxActions::toShoppingList($this->findVisibleItem(Item::TYPE_INBOX, $id), (int) Auth::id());
    }

    public function delete(int $id): void
    {
        $entry = $this->findVisibleItem(Item::TYPE_INBOX, $id);
        // Attached files are gone for good, so such an entry cannot come back.
        $this->removed = $entry->attachments()->exists() ? null : ['row' => $entry->only(['title', 'content', 'visibility', 'created_by']), 'tags' => $entry->tags()->pluck('name')->all()];
        $entry->delete();
        $this->dispatch('toast', message: __('Deleted.'), action: $this->removed ? ['label' => __('Undo'), 'event' => 'inbox-undo'] : null);
    }

    #[On('inbox-undo')]
    public function undoDelete(): void
    {
        if ($this->removed) {
            $entry = Item::create($this->removed['row'] + ['household_id' => $this->householdId, 'type' => Item::TYPE_INBOX]);
            $entry->syncTagNames($this->removed['tags']);
            $this->removed = null;
        }
    }

    public function with(): array
    {
        return [
            'entries' => $this->visibleItems(Item::TYPE_INBOX)
                ->with('creator', 'tags')->withCount('attachments')
                ->latest()
                ->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Inbox')" />
    </x-slot>

    <div class="py-8 sm:py-12">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __('Capture first, sort later: turn each entry into a task, a note or a shopping list item.') }}
                    </p>
                    <a href="{{ route('scan.index') }}" wire:navigate class="shrink-0 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700">📷 {{ __('Scan') }}</a>
                </div>
                <livewire:quick-capture />
            </div>

            @if (auth()->user()->hasPaperless())
                {{-- Paperless is collapsed by default so the real inbox entries stay in focus. --}}
                <div
                    class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl"
                    x-data="{ open: false }"
                    x-init="try { open = localStorage.getItem('inbox-paperless-open') === '1' } catch (e) {}"
                >
                    <button type="button"
                        x-on:click="open = !open; try { localStorage.setItem('inbox-paperless-open', open ? '1' : '0') } catch (e) {}"
                        class="flex w-full items-center justify-between gap-2 px-6 py-4 text-left"
                        :aria-expanded="open.toString()"
                    >
                        <span class="font-semibold text-gray-900 dark:text-gray-100">🗂 {{ __('paperless inbox') }}</span>
                        <span class="text-gray-500 dark:text-gray-400 transition-transform" :class="open && 'rotate-180'" aria-hidden="true">▾</span>
                    </button>
                    <div x-show="open" x-cloak class="border-t border-gray-100 dark:border-gray-700">
                        <livewire:paperless-inbox lazy />
                    </div>
                </div>
            @endif

            <div class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-6">
                <ul class="space-y-3">
                    @forelse ($entries as $entry)
                        <li wire:key="inbox-{{ $entry->id }}" class="relative overflow-hidden rounded-xl ring-1 ring-gray-200 dark:ring-gray-700" x-data="e11Swipe({ onRight: () => $wire.convertToTodo({{ $entry->id }}), leaveOnRight: true, onLeft: {{ $entry->attachments_count > 0 ? 'null' : '() => $wire.delete('.$entry->id.')' }}, leaveOnLeft: true })">
                            <div class="absolute inset-0 flex items-center justify-between px-4 text-sm text-white" aria-hidden="true" :class="dx > 0 ? 'bg-green-600' : (dx < 0 ? 'bg-red-600' : '')"><span x-show="dx > 0">✓ {{ __('As task') }}</span><span x-show="dx < 0" class="ml-auto">{{ __('Delete') }}</span></div>
                            <div x-ref="content" style="touch-action: pan-y" x-on:pointerdown="start($event)" x-on:pointermove="move($event)" x-on:pointerup="end()" x-on:pointercancel="end()" :class="{ 'opacity-40': leaving }" class="relative bg-white p-3 dark:bg-gray-800">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-gray-900 dark:text-gray-100 break-words">{{ $entry->title }}</p>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 flex items-center gap-2">
                                        {{ $entry->created_at->diffForHumans() }}
                                        @if ($entry->creator)
                                            · {{ $entry->creator->name }}
                                        @endif
                                        @if ($entry->isPrivate())
                                            <x-private-badge />
                                        @endif
                                    </p>
                                    @if ($entry->tags->isNotEmpty())
                                        <p class="mt-1 flex flex-wrap gap-1">
                                            @foreach ($entry->tags->sortBy('name') as $entryTag)
                                                <span class="rounded-full bg-gray-100 dark:bg-gray-700 px-2 py-0.5 text-xs text-gray-600 dark:text-gray-300">#{{ $entryTag->name }}</span>
                                            @endforeach
                                        </p>
                                    @endif
                                </div>
                                <button type="button" wire:click="delete({{ $entry->id }})" @if ($entry->attachments_count > 0) wire:confirm="{{ __('Delete this entry?') }}" @endif class="text-sm text-red-600 dark:text-red-400 underline shrink-0">
                                    {{ __('Delete') }}
                                </button>
                            </div>
                            <div class="mt-3 flex flex-wrap gap-2 text-sm">
                                <x-secondary-button type="button" wire:click="convertToTodo({{ $entry->id }})">{{ __('As task') }}</x-secondary-button>
                                <x-secondary-button type="button" wire:click="convertToNote({{ $entry->id }})">{{ __('As page') }}</x-secondary-button>
                                @unless ($entry->isPrivate())
                                    <x-secondary-button type="button" wire:click="moveToShoppingList({{ $entry->id }})">{{ __('To shopping list') }}</x-secondary-button>
                                @endunless
                            </div>
                            </div>
                        </li>
                    @empty
                        <li class="text-gray-500 dark:text-gray-400 text-sm">{{ __('Your inbox is empty.') }}</li>
                    @endforelse
                </ul>
            </div>

        </div>
    </div>
</div>
