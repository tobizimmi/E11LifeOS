<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\ShoppingListReminder;
use App\Models\ShoppingStore;
use App\Support\Shopping\MyLists;
use App\Support\Shopping\ShoppingNeeds;
use App\Support\Shopping\ShoppingReminder;
use App\Support\Shopping\ShoppingTrip;
use App\Support\Shopping\StoreRoute;
use App\Support\ShoppingAisles;
use App\Support\ShoppingLists;
use App\Support\TaskInput;
use App\Support\Today\Replan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold;

    #[Url(as: 'list', except: null)]
    public ?int $listId = null;

    public string $label = '';

    public string $quantity = '';

    /** New pinned reminder text (e.g. "take the deposit bottles"). */
    public string $newReminder = '';

    /**
     * Group by supermarket section (true) or show the newest first (false); kept for the session.
     */
    #[Session]
    public bool $byAisle = true;

    /**
     * Large rows for the store, screen stays on.
     */
    #[Session]
    public bool $shoppingMode = false;

    public bool $sharing = false;

    public ?int $editingId = null;

    /**
     * @var array{label: string, quantity: string, note: string, list: string}
     */
    public array $edit = ['label' => '', 'quantity' => '', 'note' => '', 'list' => ''];

    public bool $listFormOpen = false;

    public ?int $editingListId = null;

    /**
     * @var array{name: string, icon: string, store_id: string, to_pantry: bool}
     */
    public array $listForm = ['name' => '', 'icon' => '🛒', 'store_id' => '', 'to_pantry' => false];

    public bool $storesOpen = false;

    public ?int $sortingStoreId = null;

    /**
     * @var array{name: string, chain: string}
     */
    public array $storeForm = ['name' => '', 'chain' => ''];

    /**
     * The last deleted entry, for "undo".
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $lastDeleted = null;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->listId === null ? null : $this->askFor($this->listId);
        $this->listId = $this->currentList()->id;
        $this->storesOpen = request()->boolean('stores');
    }

    /** Of the household, or one another household shares with a group of the member. */
    private function currentList(): ShoppingList
    {
        return MyLists::accepted($this->currentUser(), (int) $this->householdId, $this->listId) ?? MyLists::standard($this->currentUser(), (int) $this->householdId);
    }

    /** For what only the household decides that owns the list: its name, store, links and plans. */
    private function ownList(): ShoppingList
    {
        $list = $this->currentList();
        abort_unless($list->household_id === $this->householdId, 403);

        return $list;
    }

    private function findList(int $id): ShoppingList
    {
        return ShoppingList::where('household_id', $this->householdId)->find($id) ?? abort(404);
    }

    private function findEntry(int $id): ShoppingListEntry
    {
        return MyLists::entries($this->currentUser(), (int) $this->householdId)->findOrFail($id);
    }

    private function findStore(int $id): ShoppingStore
    {
        return ShoppingStore::where('household_id', $this->householdId)->find($id) ?? abort(404);
    }

    public function selectList(int $id): void
    {
        abort_if(MyLists::find($this->currentUser(), (int) $this->householdId, $id) === null, 404);

        if ($this->askFor($id)) {
            return;
        }

        $this->listId = $id;
        $this->reset('editingId', 'sharing');
    }

    /** A shared list opened from a group or below: it is asked for first, the own list stays in view. */
    private function askFor(int $id): bool
    {
        $list = MyLists::find($this->currentUser(), (int) $this->householdId, $id);

        if ($list === null || MyLists::accepted($this->currentUser(), (int) $this->householdId, $id) !== null) {
            return false;
        }

        MyLists::askAgain($this->currentUser(), $list);

        return true;
    }

    private function sharedList(int $id): ShoppingList
    {
        $list = MyLists::find($this->currentUser(), (int) $this->householdId, $id);

        return $list && $list->household_id !== $this->householdId ? $list : abort(404);
    }

    /** A shared list the member wants beside the own ones. */
    public function acceptList(int $id): void
    {
        $list = $this->sharedList($id);
        MyLists::accept($this->currentUser(), $list);
        $this->selectList($list->id);
        $this->dispatch('toast', message: __('“:list” is now at the top with your lists.', ['list' => $list->name]));
    }

    public function declineList(int $id): void
    {
        $list = $this->sharedList($id);
        MyLists::decline($this->currentUser(), $list);

        if ($this->listId === $list->id) {
            $this->listId = MyLists::standard($this->currentUser(), (int) $this->householdId)->id;
        }

        $this->dispatch('toast', message: __('Taken from your lists. You find it below under “Lists shared with me”.'));
    }

    /** Where quick capture, voice and recipes put things, only for this member. */
    public function makeStandard(): void
    {
        $list = $this->currentList();
        MyLists::setStandard($this->currentUser(), (int) $this->householdId, $list);
        $this->dispatch('toast', message: __('Quickly added items now go to “:list”.', ['list' => $list->name]));
    }

    // ── Entries ──────────────────────────────────────────────────────────

    public function add(): void
    {
        $validated = $this->validate([
            'label' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'string', 'max:255'],
        ]);

        ShoppingLists::add($this->currentList(), $validated['label'], $validated['quantity'], Auth::id());
        $this->reset('label', 'quantity');
    }

    // ── Pinned reminders ─────────────────────────────────────────────────

    private function findReminder(int $id): ShoppingListReminder
    {
        return ShoppingListReminder::where('shopping_list_id', $this->currentList()->id)->findOrFail($id);
    }

    public function addReminder(): void
    {
        $text = trim($this->newReminder);

        if ($text === '') {
            return;
        }

        $this->currentList()->reminders()->create(['text' => mb_substr($text, 0, 255)]);
        $this->reset('newReminder');
    }

    public function toggleReminder(int $id): void
    {
        $reminder = $this->findReminder($id);
        $reminder->update(['done_at' => $reminder->done_at ? null : now()]);
    }

    public function deleteReminder(int $id): void
    {
        $this->findReminder($id)->delete();
    }

    public function addFrequent(string $label, ?string $quantity = null): void
    {
        abort_if(trim($label) === '' || mb_strlen($label) > 255, 422);
        ShoppingLists::add($this->currentList(), $label, $quantity, Auth::id());
    }

    /**
     * Puts going shopping with this list on a day: a task that ticks itself off when the list is empty.
     */
    /**
     * Puts suggestions on the list (null: all of them).
     */
    public function addNeed(?string $label = null): void
    {
        $list = $this->currentList();

        abort_unless($list->household_id === $this->householdId, 403);

        foreach (ShoppingNeeds::for($this->currentUser(), $list) as $need) {
            if ($label === null || $need['label'] === $label) {
                ShoppingLists::add($list, $need['label'], $need['quantity'], Auth::id());
            }
        }
    }

    public function dismissNeed(string $label): void
    {
        ShoppingNeeds::dismiss($this->currentUser(), (int) $this->householdId, mb_substr($label, 0, 255));
    }

    public function planTrip(string $date): void
    {
        if (! Replan::isDay($date)) {
            return;
        }

        ShoppingTrip::plan(Auth::user() ?? abort(401), $this->ownList(), $date);
        $this->dispatch('toast', message: __('Shopping is planned: :day', ['day' => TaskInput::dueLabel($date)]));
    }

    public function askFrom(string $items): void
    {
        ShoppingTrip::saveThreshold(Auth::user() ?? abort(401), (int) $items);
        $this->dispatch('toast', message: __('Saved'));
    }

    public function remindAt(string $hour): void
    {
        ShoppingReminder::saveHour(Auth::user() ?? abort(401), (int) $hour);
        $this->dispatch('toast', message: __('Saved'));
    }

    public function toggle(int $id): void
    {
        $entry = $this->findEntry($id);
        $entry->update(['checked' => ! $entry->checked]);
    }

    /**
     * Moves an entry to another section; the household's choice is reused for the same item.
     */
    public function setAisle(int $id, string $aisle): void
    {
        abort_unless(array_key_exists($aisle, ShoppingAisles::all()), 404);
        $this->findEntry($id)->update(['aisle' => $aisle]);
    }

    /**
     * Drag & drop: puts an entry into a section at a position (section changes are learned).
     */
    public function moveEntry(int $id, string $aisle, int $position): void
    {
        abort_unless(array_key_exists($aisle, ShoppingAisles::all()), 404);
        $entry = $this->findEntry($id);
        $entry->update(['aisle' => $aisle]);

        $siblings = ShoppingListEntry::where('shopping_list_id', $entry->shopping_list_id)->where('checked', false)->where('aisle', $aisle)->whereKeyNot($entry->id)
            ->get()->sortBy([['position', 'asc'], [fn ($a, $b) => strnatcasecmp($a->label, $b->label)]])->values();
        $siblings->splice(max(0, min($position, $siblings->count())), 0, [$entry]);

        foreach ($siblings as $index => $sibling) {
            if ($sibling->position !== $index + 1) {
                $sibling->updateQuietly(['position' => $index + 1]);
            }
        }
    }

    public function delete(int $id): void
    {
        $entry = $this->findEntry($id);
        $this->lastDeleted = $entry->only(['shopping_list_id', 'label', 'quantity', 'aisle', 'note', 'price', 'position', 'checked']);
        $entry->delete();
        $this->dispatch('toast', message: __(':item removed.', ['item' => $entry->label]), action: ['label' => __('Undo'), 'event' => 'shopping-undo']);
    }

    #[On('shopping-undo')]
    public function undoDelete(): void
    {
        if (! $this->lastDeleted) {
            return;
        }

        $list = MyLists::find($this->currentUser(), (int) $this->householdId, (int) $this->lastDeleted['shopping_list_id']);

        if ($list) {
            ShoppingListEntry::create($this->lastDeleted + ['household_id' => $list->household_id, 'created_by' => Auth::id()]);
        }

        $this->lastDeleted = null;
    }

    public function clearDone(): void
    {
        ShoppingListEntry::where('shopping_list_id', $this->currentList()->id)->where('checked', true)->get()->each->delete();
    }

    public function uncheckAll(): void
    {
        ShoppingTrip::refill(function (): void {
            ShoppingListEntry::where('shopping_list_id', $this->currentList()->id)->where('checked', true)->get()->each->update(['checked' => false]);
        });
    }

    public function startEdit(int $id): void
    {
        $entry = $this->findEntry($id);
        $this->resetValidation();
        $this->editingId = $entry->id;
        $this->edit = ['label' => $entry->label, 'quantity' => (string) $entry->quantity, 'note' => (string) $entry->note, 'list' => (string) $entry->shopping_list_id];
    }

    public function saveEdit(): void
    {
        $entry = $this->findEntry((int) $this->editingId);
        $data = $this->validate([
            'edit.label' => ['required', 'string', 'max:255'],
            'edit.quantity' => ['nullable', 'string', 'max:255'],
            'edit.note' => ['nullable', 'string', 'max:255'],
            'edit.list' => ['required', 'integer'],
        ], attributes: ['edit.label' => __('Item')])['edit'];

        $entry->update([
            'label' => trim($data['label']),
            'quantity' => trim((string) $data['quantity']) ?: null,
            'note' => trim((string) $data['note']) ?: null,
            // Never from one household into another.
            'shopping_list_id' => (int) $data['list'] === $entry->shopping_list_id ? $entry->shopping_list_id : (ShoppingList::where('household_id', $entry->household_id)->where('household_id', $this->householdId)->find((int) $data['list']) ?? abort(404))->id,
        ]);
        $this->editingId = null;
    }

    public function closeEdit(): void
    {
        $this->editingId = null;
    }

    public function closeListForm(): void
    {
        $this->listFormOpen = false;
    }

    public function closeStores(): void
    {
        $this->storesOpen = false;
    }

    // ── Lists ────────────────────────────────────────────────────────────

    public function newList(): void
    {
        $this->resetValidation();
        $this->editingListId = null;
        $this->listForm = ['name' => '', 'icon' => '🛒', 'store_id' => '', 'to_pantry' => false];
        $this->listFormOpen = true;
    }

    public function editList(): void
    {
        $list = $this->ownList();
        $this->resetValidation();
        $this->editingListId = $list->id;
        $this->listForm = ['name' => $list->name, 'icon' => $list->icon, 'store_id' => (string) $list->store_id, 'to_pantry' => (bool) $list->to_pantry];
        $this->listFormOpen = true;
    }

    public function saveList(): void
    {
        $data = $this->validate([
            'listForm.name' => ['required', 'string', 'max:60'],
            'listForm.icon' => ['required', Rule::in(ShoppingList::ICONS)],
            'listForm.store_id' => ['nullable', 'integer'],
            'listForm.to_pantry' => ['boolean'],
        ], attributes: ['listForm.name' => __('Name')])['listForm'];

        $data['store_id'] = $data['store_id'] ? $this->findStore((int) $data['store_id'])->id : null;

        if ($this->editingListId) {
            $this->findList($this->editingListId)->update($data);
        } else {
            $list = ShoppingList::create($data + [
                'household_id' => $this->householdId,
                'position' => (int) ShoppingList::where('household_id', $this->householdId)->max('position') + 1,
                'created_by' => Auth::id(),
            ]);
            $this->listId = $list->id;
        }

        $this->listFormOpen = false;
    }

    public function deleteList(int $id): void
    {
        $list = $this->findList($id);
        abort_if(ShoppingList::where('household_id', $this->householdId)->count() <= 1, 422);
        $this->deleteWithUndo($list);
        $this->listFormOpen = false;
        $this->listId = MyLists::standard($this->currentUser(), (int) $this->householdId)->id;
    }

    public function sortLists(int $id, int $position): void
    {
        $lists = ShoppingList::where('household_id', $this->householdId)->orderBy('position')->orderBy('id')->get();
        $moved = $lists->firstWhere('id', $id) ?? abort(404);
        $lists = $lists->reject(fn (ShoppingList $list) => $list->id === $id)->values();
        $lists->splice(max(0, min($position, $lists->count())), 0, [$moved]);

        foreach ($lists as $index => $list) {
            $list->update(['position' => $index]);
        }
    }

    /**
     * Link for people outside the household (e.g. whoever goes shopping); any member can create or turn it off.
     */
    public function createShareLink(): void
    {
        $list = $this->ownList();

        if (! $list->share_token) {
            $list->update(['share_token' => Str::random(40)]);
        }

        $this->sharing = true;
    }

    /**
     * Validity of the share link in days from now; empty = unlimited.
     */
    public function setShareLinkExpiry(string $days = ''): void
    {
        abort_unless(in_array($days, ['', '7', '30', '90'], true), 422);
        $this->ownList()->forceFill(['share_expires_at' => $days === '' ? null : now()->addDays((int) $days)])->save();
    }

    public function revokeShareLink(): void
    {
        $this->ownList()->update(['share_token' => null, 'share_expires_at' => null]);
        $this->sharing = false;
        $this->dispatch('toast', message: __('The public link no longer works.'));
    }

    // ── Stores ───────────────────────────────────────────────────────────

    public function addStore(): void
    {
        $data = $this->validate([
            'storeForm.name' => ['required', 'string', 'max:60'],
            'storeForm.chain' => ['nullable', Rule::in(array_keys(ShoppingStore::CHAINS))],
        ], attributes: ['storeForm.name' => __('Name')])['storeForm'];

        $store = ShoppingStore::create([
            'household_id' => $this->householdId,
            'name' => trim($data['name']),
            'chain' => $data['chain'] ?: null,
            'position' => (int) ShoppingStore::where('household_id', $this->householdId)->max('position') + 1,
        ]);
        $this->storeForm = ['name' => '', 'chain' => ''];
        $this->sortingStoreId = $store->id;

        // The current list without a store uses the new one right away.
        $list = $this->currentList();

        if ($list->household_id === $this->householdId && ! $list->store_id) {
            $list->update(['store_id' => $store->id]);
        }
    }

    public function deleteStore(int $id): void
    {
        $this->deleteWithUndo($this->findStore($id));
        $this->sortingStoreId = null;
    }

    /**
     * Drag & drop of a section inside a store's walking route.
     */
    public function sortAisle(int $storeId, string $aisle, int $position): void
    {
        abort_unless(array_key_exists($aisle, ShoppingAisles::all()), 404);
        $store = $this->findStore($storeId);
        $order = array_values(array_filter($store->aisleOrder(), fn (string $key) => $key !== $aisle));
        array_splice($order, max(0, min($position, count($order))), 0, [$aisle]);
        StoreRoute::forget($store);
        $store->update(['aisle_order' => $order]);
    }

    /**
     * Whether the order of the sections follows the ticking off.
     */
    public function toggleLearning(int $storeId): void
    {
        $store = $this->findStore($storeId);
        $store->update(['learns' => ! $store->learns]);
    }

    public function setListStore(string $storeId): void
    {
        $this->ownList()->update(['store_id' => $storeId !== '' ? $this->findStore((int) $storeId)->id : null]);
    }

    public function with(): array
    {
        $list = $this->currentList()->load('store');

        if ($list->store) {
            StoreRoute::settle($list->store);
        }

        $user = $this->currentUser();
        $isForeign = $list->household_id !== $this->householdId;
        $lists = MyLists::shown($user, (int) $this->householdId);

        $entries = ShoppingListEntry::where('shopping_list_id', $list->id)->with('creator:id,name')->orderBy('checked')->latest()->get();
        $aisles = ShoppingAisles::all();
        $order = array_flip($list->store?->aisleOrder() ?? array_keys($aisles));
        $open = $entries->where('checked', false);

        // Open items by section in walking order (store order if the list has a store).
        $groups = $this->byAisle
            ? $open->groupBy(fn (ShoppingListEntry $entry) => array_key_exists((string) ($entry->aisle ??= ShoppingAisles::guess($entry->label)), $aisles) ? $entry->aisle : ShoppingAisles::OTHER)
                ->sortBy(fn ($group, string $aisle) => $order[$aisle] ?? 99)
                ->map(fn ($group, string $aisle) => [
                    'key' => $aisle,
                    'label' => $aisles[$aisle]['label'],
                    'icon' => $aisles[$aisle]['icon'],
                    'entries' => $group->sortBy([['position', 'asc'], [fn ($a, $b) => strnatcasecmp($a->label, $b->label)]])->values(),
                ])
            : collect(['all' => ['key' => null, 'label' => null, 'icon' => null, 'entries' => $open->values()]]);

        $needs = $this->shoppingMode || $isForeign ? [] : ShoppingNeeds::for($user, $list);
        $standardId = MyLists::standard($user, (int) $this->householdId)->id;

        return [
            'isForeign' => $isForeign,
            // Beyond the household it is not obvious who wrote something down.
            'showsAuthors' => ! $this->shoppingMode && ($isForeign || $list->shareGroups()->exists()),
            'standardId' => $standardId,
            'invitations' => MyLists::shared($user, (int) $this->householdId, 'invited'),
            'list' => $list->load('shareGroups'),
            'reminders' => $list->reminders()->get(),
            'lists' => $lists,
            'sharedWithMe' => MyLists::shared($user, (int) $this->householdId, 'declined'),
            'entries' => $entries,
            'openCount' => $open->count(),
            'groups' => $groups->filter(fn (array $group) => $group['entries']->isNotEmpty()),
            'done' => $entries->where('checked', true)->values(),
            'total' => round((float) $open->sum('price'), 2),
            'trip' => $isForeign ? null : ShoppingTrip::for($list),
            'remindHour' => ShoppingReminder::hour(Auth::user()),
            'askFrom' => ShoppingTrip::threshold(Auth::user()),
            'aisles' => $aisles,
            'stores' => ShoppingStore::where('household_id', $this->householdId)->orderBy('position')->orderBy('id')->get(),
            'chains' => ShoppingStore::CHAINS,
            // What is suggested as missing does not need a second place.
            'frequent' => $this->shoppingMode ? [] : array_values(array_filter(ShoppingLists::frequent((int) $this->householdId, $list->id, 12), fn (array $item): bool => ! in_array($item['label'], array_column($needs, 'label'), true))),
            'needs' => $needs,
            'suggestions' => ShoppingLists::suggestions((int) $this->householdId),
            'shareUrl' => ! $isForeign && $list->share_token ? route('shopping-list.shared', $list->share_token) : null,
            'icons' => ShoppingList::ICONS,
        ];
    }
}; ?>

@php
    $input = 'block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
@endphp

<div
    wire:poll.visible.30s
    x-on:page-primary.window="$wire.$set('shoppingMode', true)"
    x-data="{ wakeLock: null }"
    x-effect="
        if ($wire.shoppingMode && 'wakeLock' in navigator && ! wakeLock) { navigator.wakeLock.request('screen').then(lock => wakeLock = lock).catch(() => {}) }
        if (! $wire.shoppingMode && wakeLock) { wakeLock.release(); wakeLock = null }
    "
>
    <x-slot name="header">
        <x-page-header :title="__('Shopping List')" :action="__('Go shopping')" icon="shopping-cart">
            <x-header-link class="max-sm:hidden" data-level="normal" :href="route('shopping-list.offers', ['list' => $list->id])" icon="tag" :label="__('Offers')" />
        </x-page-header>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-4 px-4 sm:px-6 lg:px-8">

            {{-- Shopping mode is started in the page head: big buttons, the screen stays on --}}
            @if ($shoppingMode)
                <div class="flex items-center justify-between gap-3 rounded-2xl bg-indigo-600 p-3 ps-4 text-sm text-white">
                    <span>{{ __('Shopping mode – the screen stays on.') }}</span>
                    <button type="button" wire:click="$set('shoppingMode', false)" class="shrink-0 rounded-lg bg-white px-3 py-2 font-semibold text-indigo-700">{{ __('Finish') }}</button>
                </div>
            @endif

            {{-- Lists of others wait for an answer, then they stand with the own ones --}}
            @unless ($shoppingMode)
                @foreach ($invitations as $invitation)
                    <section wire:key="invitation-{{ $invitation->id }}" class="rounded-2xl bg-violet-50 p-4 ring-1 ring-violet-200 dark:bg-violet-900/30 dark:ring-violet-800">
                        <p class="text-sm text-violet-950 dark:text-violet-100">{{ __(':name shares the shopping list “:list” with you', ['name' => $invitation->sharerName() ?? $invitation->household?->name ?? __('Someone'), 'list' => $invitation->icon.' '.$invitation->name]) }}@if ($invitation->open_count > 0) · {{ trans_choice(':count item still open|:count items still open', $invitation->open_count) }}@endif</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-primary-button type="button" wire:click="acceptList({{ $invitation->id }})">{{ __('Accept') }}</x-primary-button>
                            <x-secondary-button type="button" wire:click="declineList({{ $invitation->id }})">{{ __('Decline') }}</x-secondary-button>
                        </div>
                    </section>
                @endforeach
            @endunless

            {{-- Lists: tap to switch, drag to reorder (hidden while shopping) --}}
            @unless ($shoppingMode)
            <nav class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0" aria-label="{{ __('Shopping lists') }}">
                <ul class="flex min-w-max items-center gap-2" x-sort="$wire.sortLists($item, $position)" x-sort:config="{ filter: '.no-sort', animation: 150 }">
                    @foreach ($lists as $tab)
                        <li wire:key="list-tab-{{ $tab->id }}" @if ($tab->household_id === $this->householdId) x-sort:item="{{ $tab->id }}" @else class="no-sort" title="{{ $tab->household?->name }}" @endif>
                            <button type="button" wire:click="selectList({{ $tab->id }})" aria-current="{{ $tab->id === $list->id ? 'true' : 'false' }}"
                                @class(['flex items-center gap-1.5 rounded-full px-3.5 py-1.5 text-sm font-medium whitespace-nowrap ring-1 transition', 'bg-indigo-600 text-white ring-indigo-600 shadow-xs' => $tab->id === $list->id, 'bg-white text-gray-700 ring-gray-200 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700' => $tab->id !== $list->id])>
                                <span aria-hidden="true">{{ $tab->icon }}</span> {{ \App\Support\Shopping\MyLists::label($tab, (int) $this->householdId) }}@if ($tab->id === $standardId && $lists->count() > 1)<x-icon name="star" class="h-3.5 w-3.5" /><span class="sr-only">{{ __('Standard list') }}</span>@endif
                                @if ($tab->open_count > 0)
                                    <span @class(['rounded-full px-1.5 text-xs', 'bg-white/20' => $tab->id === $list->id, 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $tab->id !== $list->id])>{{ $tab->open_count }}</span>
                                @endif
                            </button>
                        </li>
                    @endforeach
                    <li class="no-sort">
                        <button type="button" wire:click="newList" class="rounded-full border border-dashed border-gray-300 px-3 py-1.5 text-sm text-gray-500 hover:bg-white dark:border-gray-600 dark:text-gray-400 dark:hover:bg-gray-800">＋ {{ __('New list') }}</button>
                    </li>
                </ul>
            </nav>
            @endunless

            {{-- Current list: store, actions, add --}}
            <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex min-w-0 items-center gap-2">
                        <span class="text-2xl" aria-hidden="true">{{ $list->icon }}</span>
                        <div class="min-w-0">
                            <h3 class="truncate font-semibold text-gray-900 dark:text-gray-100">{{ \App\Support\Shopping\MyLists::label($list, (int) $this->householdId) }}</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ trans_choice(':count item still open|:count items still open', $openCount) }}
                                @if ($total > 0) · {{ __('approx. :amount', ['amount' => $euro($total)]) }}@endif
                            </p>
                        </div>
                    </div>
                    @unless ($isForeign)
                    <div class="flex w-full items-center gap-1 text-sm sm:w-auto sm:gap-2">
                        <label class="sr-only" for="list-store">{{ __('Store') }}</label>
                        <select id="list-store" wire:change="setListStore($event.target.value)" class="min-w-0 flex-1 rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                            <option value="">🏪 {{ __('Any store') }}</option>
                            @foreach ($stores as $store)
                                <option value="{{ $store->id }}" @selected($list->store_id === $store->id)>🏪 {{ $store->name }}</option>
                            @endforeach
                        </select>
                        @unless ($shoppingMode)
                        <a data-level="normal" href="{{ route('shopping-list.offers', ['list' => $list->id]) }}" wire:navigate class="rounded-lg px-2 py-1.5 text-gray-500 hover:bg-gray-100 sm:hidden dark:hover:bg-gray-700" title="{{ __('Offers') }}" aria-label="{{ __('Offers') }}"><x-icon name="tag" class="h-5 w-5" /></a>
                        <button data-level="normal" type="button" wire:click="$set('storesOpen', true)" class="rounded-lg px-2 py-1.5 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" title="{{ __('Stores & walking route') }}" aria-label="{{ __('Stores & walking route') }}"><x-icon name="map-pin" class="h-5 w-5" /></button>
                        <button type="button" wire:click="editList" class="rounded-lg px-2 py-1.5 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" title="{{ __('Edit list') }}" aria-label="{{ __('Edit list') }}"><x-icon name="pencil" class="h-5 w-5" /></button>
                        <button type="button" wire:click="{{ $shareUrl ? '$toggle(\'sharing\')' : 'createShareLink' }}" class="rounded-lg px-2 py-1.5 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" title="{{ __('Share') }}" aria-label="{{ __('Share') }}"><x-icon name="share" class="h-5 w-5" /></button>
                        @endunless
                    </div>
                    @endunless
                </div>

                @if (! $shoppingMode && ($isForeign || $lists->count() > 1))
                    <div class="mt-2 flex flex-wrap items-center gap-x-4 text-sm">
                        @if ($list->id === $standardId)
                            <span class="inline-flex min-h-10 items-center gap-1.5 text-gray-600 dark:text-gray-300"><x-icon name="star" class="h-4 w-4 text-indigo-600 dark:text-indigo-400" /> {{ __('Your standard list: quickly added items go here.') }}</span>
                        @else
                            <button type="button" wire:click="makeStandard" class="inline-flex min-h-10 items-center gap-1.5 text-indigo-600 underline dark:text-indigo-400"><x-icon name="star" class="h-4 w-4" /> {{ __('Make it my standard list') }}</button>
                        @endif
                        @if ($isForeign)
                            <span class="text-gray-500 dark:text-gray-400">{{ __('From the household “:name”. Everyone in the group sees your changes.', ['name' => $list->household?->name]) }}</span>
                            <button type="button" wire:click="declineList({{ $list->id }})" class="min-h-10 text-gray-500 underline dark:text-gray-400">{{ __('Take it off my lists') }}</button>
                        @endif
                    </div>
                @endif

                @if ($sharing && $shareUrl && ! $shoppingMode)
                    <div class="mt-3 rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-900/50">
                        <p class="text-gray-700 dark:text-gray-300">🔗 {{ __('Anyone with this link can see the list, tick items off and add new ones – no login needed.') }}</p>
                        <div class="mt-2 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
                            <x-text-input readonly value="{{ $shareUrl }}" class="block min-w-0 flex-1 text-sm" aria-label="{{ __('Public link') }}" x-on:focus="$el.select()" />
                            <x-secondary-button type="button" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($shareUrl) }}).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"><span x-text="copied ? @js(__('Copied!')) : @js(__('Copy'))"></span></x-secondary-button>
                            <x-secondary-button type="button" x-show="navigator.share" x-cloak x-on:click="navigator.share({ title: {{ \Illuminate\Support\Js::from($list->name) }}, url: {{ \Illuminate\Support\Js::from($shareUrl) }} })">↗ {{ __('Share') }}</x-secondary-button>
                            <button type="button" wire:click="revokeShareLink" wire:confirm="{{ __('Turn off the public link?') }}" class="text-red-600 underline dark:text-red-400">{{ __('Turn off link') }}</button>
                        </div>
                        <x-share-expiry :expires="$list->share_expires_at" action="setShareLinkExpiry" class="mt-2" />
                    </div>
                @endif

                <form wire:submit="add" class="mt-4 flex flex-wrap gap-2 sm:flex-nowrap">
                    <div class="relative min-w-0 basis-full sm:basis-auto sm:flex-1">
                        <x-text-input id="shopping-label" wire:model="label" list="shopping-suggestions" autocomplete="off" class="block w-full" type="text" placeholder="{{ __('What do you need?') }}" aria-label="{{ __('Item') }}" />
                        <datalist id="shopping-suggestions">
                            @foreach ($suggestions as $suggestion)
                                <option value="{{ $suggestion }}"></option>
                            @endforeach
                        </datalist>
                    </div>
                    <x-text-input wire:model="quantity" class="block w-24 flex-1 sm:flex-none" type="text" placeholder="{{ __('Qty') }}" aria-label="{{ __('Quantity') }}" />
                    <x-voice-button for="shopping-label" />
                    <a href="{{ route('shopping-list.scan', ['list' => $list->id]) }}" wire:navigate class="inline-flex shrink-0 items-center rounded-md border border-gray-300 px-3 dark:border-gray-600" aria-label="{{ __('Scan items') }}" title="{{ __('Scan items') }}"><x-icon name="camera" class="h-5 w-5" /></a>
                    <x-primary-button type="submit">{{ __('Add') }}</x-primary-button>
                </form>
                <x-input-error :messages="$errors->get('label')" class="mt-2" />

                @if ($frequent !== [])
                    <div class="mt-3">
                        <p class="mb-1.5 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Bought often') }}</p>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($frequent as $item)
                                <button type="button" wire:key="frequent-{{ md5($item['label']) }}" wire:click="addFrequent({{ \Illuminate\Support\Js::from($item['label']) }}, {{ \Illuminate\Support\Js::from($item['quantity']) }})" class="rounded-full bg-gray-100 px-2.5 py-1 text-xs text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-indigo-900/40">＋ {{ $item['label'] }}</button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </section>

            {{-- What is probably missing --}}
            @if ($needs !== [])
                <details class="rounded-2xl bg-white shadow-xs dark:bg-gray-800" wire:key="needs" wire:ignore.self>
                    <summary class="flex min-h-12 cursor-pointer items-center gap-2 px-4 text-sm font-medium text-gray-900 dark:text-gray-100"><x-icon name="sparkles" class="size-5 shrink-0 text-indigo-600 dark:text-indigo-400" /><span class="min-w-0 flex-1">{{ __('Anything missing?') }} <span class="font-normal text-gray-500 dark:text-gray-400">{{ trans_choice(':count suggestion|:count suggestions', count($needs)) }}</span></span><x-icon name="chevron-down" class="size-4 text-gray-400" /></summary>
                    <ul class="divide-y divide-gray-100 px-4 dark:divide-gray-700">
                        @foreach ($needs as $need)
                            <li wire:key="need-{{ md5($need['label']) }}" class="flex items-center gap-1 py-1.5">
                                <span class="min-w-0 flex-1"><span class="block break-words text-sm text-gray-900 dark:text-gray-100">{{ $need['label'] }}@if ($need['quantity']) <span class="text-gray-500 dark:text-gray-400">{{ $need['quantity'] }}</span>@endif</span><span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $need['reason'] }}</span></span>
                                <button type="button" wire:click="addNeed({{ \Illuminate\Support\Js::from($need['label']) }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-indigo-600 hover:bg-gray-100 dark:text-indigo-400 dark:hover:bg-gray-700" aria-label="{{ __('Add :title', ['title' => $need['label']]) }}"><x-icon name="plus" class="size-5" /></button>
                                <button type="button" wire:click="dismissNeed({{ \Illuminate\Support\Js::from($need['label']) }})" class="flex size-11 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700" aria-label="{{ __(':title is not needed', ['title' => $need['label']]) }}" title="{{ __('Not needed') }}"><x-icon name="x-mark" class="size-5" /></button>
                            </li>
                        @endforeach
                    </ul>
                    @if (count($needs) > 1)<div class="p-4 pt-2"><x-secondary-button type="button" wire:click="addNeed">{{ __('Add all') }}</x-secondary-button></div>@endif
                </details>
            @endif

            {{-- Going shopping as a part of the day --}}
            @if (! $shoppingMode && ! $isForeign && ($openCount > 0 || $trip))
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-1 text-sm" x-data="{ choose: false }">
                    <span class="text-gray-600 dark:text-gray-400">🗓️ {{ $trip ? __('Planned: :day', ['day' => $trip->dueDate() ? \App\Support\TaskInput::dueLabel($trip->dueDate()) : __('No date')]) : __('Plan the shopping?') }}</span>
                    @if ($trip)<button type="button" x-show="! choose" x-on:click="choose = true" class="min-h-10 text-indigo-600 underline dark:text-indigo-400">{{ __('Change') }}</button>@endif
                    <span class="flex flex-wrap items-center gap-2" @if ($trip) x-show="choose" x-cloak @endif>
                        @foreach (\App\Support\Shopping\ShoppingTrip::days() as $day)
                            <button type="button" wire:click="planTrip('{{ $day['date'] }}')" x-on:click="choose = false" class="min-h-10 rounded-full bg-white px-3 text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700">{{ $day['label'] }}</button>
                        @endforeach
                        <input type="date" min="{{ today()->toDateString() }}" x-on:change="if ($event.target.value) { $wire.planTrip($event.target.value); choose = false }" class="min-h-10 rounded-full border-gray-200 py-1 text-sm dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200" aria-label="{{ __('Another day') }}">
                    </span>
                </div>
            @endif

            {{-- Pinned reminders: free-text notes that stay visible while scrolling the list --}}
            <div x-data="{ pin: @js($reminders->isNotEmpty()) }" wire:key="reminders-{{ $reminders->isEmpty() ? 'none' : 'some' }}" @class(['sticky top-[4.5rem] z-20 lg:top-4' => $reminders->isNotEmpty()])>
            <button type="button" x-show="! pin" x-on:click="pin = true; $nextTick(() => $refs.reminder.focus())" class="inline-flex min-h-10 items-center gap-1.5 text-sm font-medium text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">📌 {{ __('Pin a note to the list') }}</button>
            <section x-show="pin" x-cloak class="rounded-2xl bg-amber-100 p-3 shadow-md ring-1 ring-amber-300 dark:bg-amber-900 dark:ring-amber-700">
                @if ($reminders->isNotEmpty())
                    <ul class="space-y-1.5">
                        @foreach ($reminders as $reminder)
                            <li wire:key="reminder-{{ $reminder->id }}" class="flex items-center gap-2 text-sm">
                                <input type="checkbox" wire:click="toggleReminder({{ $reminder->id }})" @checked($reminder->done_at) class="rounded-sm border-amber-300 text-amber-600 focus:ring-amber-500" aria-label="{{ __('Done') }}">
                                <span class="min-w-0 flex-1 break-words {{ $reminder->done_at ? 'text-amber-500/70 line-through dark:text-amber-200/50' : 'font-medium text-amber-900 dark:text-amber-100' }}">📌 {{ $reminder->text }}</span>
                                <button type="button" wire:click="deleteReminder({{ $reminder->id }})" class="shrink-0 rounded-full px-1.5 text-amber-500 hover:bg-amber-100 hover:text-red-600 dark:hover:bg-amber-900/40" aria-label="{{ __('Remove') }}">✕</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <form wire:submit="addReminder" class="flex items-center gap-2 {{ $reminders->isNotEmpty() ? 'mt-2' : '' }}">
                    <input type="text" x-ref="reminder" wire:model="newReminder" maxlength="255" class="block w-full rounded-lg border-amber-300 bg-white text-sm placeholder:text-amber-500/80 focus:border-amber-400 focus:ring-amber-400 dark:border-amber-700 dark:bg-gray-900 dark:text-amber-50" placeholder="{{ __('Pin a note (e.g. take the deposit bottles) …') }}" aria-label="{{ __('Pinned note') }}">
                    <button type="submit" class="shrink-0 rounded-lg bg-amber-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-amber-600">📌 {{ __('Pin') }}</button>
                </form>
            </section>
            </div>

            {{-- Items --}}
            <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800 sm:p-5">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($byAisle && $list->store)
                            🏪 {{ __('Sorted by the walking route of :store', ['store' => $list->store->name]) }}
                        @else
                            <span class="sm:hidden">{{ __('Swipe an item left to delete it.') }}</span>
                            <span class="hidden sm:inline">{{ __('Drag items to sort them or to move them to another section.') }}</span>
                        @endif
                    </p>
                    <div class="inline-flex rounded-lg bg-gray-100 p-0.5 text-xs dark:bg-gray-900" role="group" aria-label="{{ __('Sorting') }}">
                        <button type="button" wire:click="$set('byAisle', true)" aria-pressed="{{ $byAisle ? 'true' : 'false' }}" @class(['rounded-md px-2 py-1', 'bg-white font-medium shadow-xs dark:bg-gray-700 dark:text-gray-100' => $byAisle, 'text-gray-600 dark:text-gray-400' => ! $byAisle])>🏪 {{ __('By section') }}</button>
                        <button type="button" wire:click="$set('byAisle', false)" aria-pressed="{{ ! $byAisle ? 'true' : 'false' }}" @class(['rounded-md px-2 py-1', 'bg-white font-medium shadow-xs dark:bg-gray-700 dark:text-gray-100' => ! $byAisle, 'text-gray-600 dark:text-gray-400' => $byAisle])>🕒 {{ __('Newest first') }}</button>
                    </div>
                </div>

                <div class="space-y-4">
                    @forelse ($groups as $groupKey => $group)
                        <div wire:key="group-{{ $list->id }}-{{ $groupKey }}">
                            @if ($group['label'])
                                <h4 class="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400"><span aria-hidden="true">{{ $group['icon'] }}</span> {{ $group['label'] }} <span class="font-normal normal-case text-gray-500 dark:text-gray-400">· {{ $group['entries']->count() }}</span></h4>
                            @endif
                            <ul class="min-h-[2.5rem] space-y-1.5 rounded-xl"
                                @if ($group['key'])
                                    x-sort="$wire.moveEntry($item, @js($group['key']), $position)"
                                    x-sort:group="shopping-{{ $list->id }}"
                                    x-sort:config="{ animation: 150, handle: '.drag-handle', ghostClass: 'opacity-40' }"
                                @endif
                            >
                                @foreach ($group['entries'] as $entry)
                                    <li
                                        wire:key="entry-{{ $entry->id }}"
                                        x-sort:item="{{ $entry->id }}"
                                        x-data="e11Swipe({ onRight: () => $wire.toggle({{ $entry->id }}), leaveOnRight: true, onLeft: () => $wire.delete({{ $entry->id }}), leaveOnLeft: true })"
                                        class="relative overflow-hidden rounded-xl"
                                    >
                                        <div class="absolute inset-0 flex items-center justify-between rounded-xl px-4 text-sm font-medium text-white" aria-hidden="true" :class="dx > 0 ? 'bg-emerald-600' : (dx < 0 ? 'bg-red-600' : '')">
                                            <span x-show="dx > 0" x-cloak>✓ {{ __('Bought') }}</span>
                                            <span x-show="dx < 0" x-cloak class="ml-auto">{{ __('Delete') }}</span>
                                        </div>
                                        <div
                                            x-ref="content"
                                            style="touch-action: pan-y"
                                            x-on:pointerdown="start($event)" x-on:pointermove="move($event)" x-on:pointerup="end()" x-on:pointercancel="end()"
                                            :class="{ 'opacity-40': leaving }"
                                            @class(['relative flex items-center gap-3 rounded-xl border border-gray-200 bg-white transition-opacity dark:border-gray-700 dark:bg-gray-800', 'px-3 py-2.5' => ! $shoppingMode, 'px-4 py-4' => $shoppingMode])
                                        >
                                            @if ($group['key'])
                                                <span class="drag-handle hidden cursor-grab select-none text-gray-300 hover:text-gray-500 sm:inline dark:text-gray-400 dark:hover:text-gray-300" aria-hidden="true" title="{{ __('Drag to sort') }}">⋮⋮</span>
                                            @endif
                                            <input type="checkbox" x-on:click="E11Haptic()" wire:click="toggle({{ $entry->id }})" @checked($entry->checked) aria-label="{{ __('Bought: :item', ['item' => $entry->label]) }}"
                                                @class(['rounded-full border-gray-300 text-emerald-600 focus:ring-emerald-500 dark:border-gray-600', 'h-5 w-5' => ! $shoppingMode, 'h-7 w-7' => $shoppingMode]) />
                                            <button type="button" wire:click="startEdit({{ $entry->id }})" class="min-w-0 flex-1 text-start">
                                                <span @class(['block truncate text-gray-900 dark:text-gray-100', 'text-lg font-medium' => $shoppingMode])>{{ $entry->label }}</span>
                                                @if ($entry->note || $entry->price)
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $entry->note }}@if ($entry->note && $entry->price) · @endif @if ($entry->price){{ $euro($entry->price) }}@endif</span>
                                                @endif
                                                @if ($showsAuthors && $entry->creator)
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $entry->addedText() }}</span>
                                                @endif
                                            </button>
                                            @if ($entry->quantity)
                                                <span @class(['shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-gray-700 dark:bg-gray-700 dark:text-gray-200', 'text-xs' => ! $shoppingMode, 'text-sm' => $shoppingMode])>{{ $entry->quantity }}</span>
                                            @endif
                                            <button type="button" wire:click="delete({{ $entry->id }})" class="hidden shrink-0 rounded-lg p-1 text-gray-300 hover:bg-red-50 hover:text-red-600 sm:inline dark:text-gray-600 dark:hover:bg-red-900/30" aria-label="{{ __('Delete :item', ['item' => $entry->label]) }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @empty
                        <div class="py-8 text-center">
                            <p class="text-4xl" aria-hidden="true">{{ $done->isNotEmpty() ? '🎉' : '🧺' }}</p>
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $done->isNotEmpty() ? __('Everything bought!') : __('Shopping list is empty.') }}</p>
                            @if ($done->isEmpty())
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Add items above, tap “Bought often” or add the ingredients of a recipe.') }}</p>
                            @endif
                        </div>
                    @endforelse
                </div>

                @if ($done->isNotEmpty())
                    <details class="mt-5 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40" @if ($groups->isEmpty()) open @endif>
                        <summary class="flex cursor-pointer items-center justify-between gap-2 text-sm font-medium text-gray-600 dark:text-gray-300">
                            <span>✓ {{ trans_choice(':count bought|:count bought', $done->count()) }}</span>
                            <span class="flex gap-3 text-xs font-normal">
                                <button type="button" wire:click.stop="uncheckAll" class="text-indigo-600 underline dark:text-indigo-400">{{ __('Back to the list') }}</button>
                                <button type="button" wire:click.stop="clearDone" class="text-red-600 underline dark:text-red-400">{{ __('Remove') }}</button>
                            </span>
                        </summary>
                        <ul class="mt-2 space-y-1">
                            @foreach ($done as $entry)
                                <li wire:key="done-{{ $entry->id }}" class="flex items-center gap-3 rounded-lg px-2 py-1.5">
                                    <input type="checkbox" x-on:click="E11Haptic()" wire:click="toggle({{ $entry->id }})" checked class="h-5 w-5 rounded-full border-gray-300 text-emerald-600 dark:border-gray-600" aria-label="{{ __('Not bought yet: :item', ['item' => $entry->label]) }}" />
                                    <span class="flex-1 text-gray-500 dark:text-gray-400 line-through">{{ $entry->label }}</span>
                                    @if ($entry->quantity)<span class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->quantity }}</span>@endif
                                    <button type="button" wire:click="delete({{ $entry->id }})" class="text-xs text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Delete :item', ['item' => $entry->label]) }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </section>

            @unless ($shoppingMode)
                <details class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                    <summary class="flex cursor-pointer flex-wrap items-center gap-2 text-sm font-medium text-gray-800 dark:text-gray-100">👥 {{ __('Who sees this list?') }} <x-audience-badge :model="$list" /></summary>
                    <div class="mt-3"><livewire:sharing.panel type="shopping" :id="$list->id" :wire:key="'share-shopping-'.$list->id" /></div>
                </details>
                @if ($sharedWithMe->isNotEmpty())
                    <section class="rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">↪ {{ __('Lists shared with me') }}</h3>
                        <ul class="mt-2 flex flex-wrap gap-2">
                            @foreach ($sharedWithMe as $sharedList)
                                <li wire:key="shared-list-{{ $sharedList->id }}"><button type="button" wire:click="selectList({{ $sharedList->id }})" class="inline-flex items-center gap-1 rounded-full bg-violet-50 px-3 py-1.5 text-sm text-violet-900 ring-1 ring-violet-200 hover:bg-violet-100 dark:bg-violet-900/30 dark:text-violet-100 dark:ring-violet-800">{{ $sharedList->icon }} {{ $sharedList->name }} <span class="text-xs text-violet-700 dark:text-violet-300">· {{ $sharedList->household?->name }}</span></button></li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @endunless
        </div>
    </div>

    {{-- Edit an item --}}
    @if ($editingId)
        <x-sheet close="closeEdit" :label="__('Edit item')" size="md" wire:key="edit-entry-{{ $editingId }}">
            <x-slot name="header">✎ {{ __('Edit item') }}</x-slot>
            <form wire:submit="saveEdit" id="edit-entry-form" class="space-y-3">
                <div>
                    <x-input-label for="edit-label" :value="__('Item')" />
                    <input id="edit-label" wire:model="edit.label" class="{{ $input }} mt-1">
                    <x-input-error :messages="$errors->get('edit.label')" class="mt-1" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="edit-quantity" :value="__('Quantity')" />
                        <input id="edit-quantity" wire:model="edit.quantity" class="{{ $input }} mt-1">
                    </div>
                    <div @class(['hidden' => $isForeign])>
                        <x-input-label for="edit-list" :value="__('List')" />
                        <select id="edit-list" wire:model="edit.list" class="{{ $input }} mt-1">
                            @foreach ($isForeign ? [$list] : $lists->where('household_id', $this->householdId) as $option)
                                <option value="{{ $option->id }}">{{ $option->icon }} {{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div>
                    <x-input-label for="edit-note" :value="__('Note (brand, variety …)')" />
                    <input id="edit-note" wire:model="edit.note" class="{{ $input }} mt-1">
                </div>
                @if (($editedEntry = $entries->firstWhere('id', $editingId)) && $editedEntry->addedText() !== '')
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Added: :who', ['who' => $editedEntry->addedText()]) }}</p>
                @endif
            </form>
            <x-slot name="footer">
                <x-primary-button form="edit-entry-form">{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('editingId', null)">{{ __('Cancel') }}</x-secondary-button>
            </x-slot>
        </x-sheet>
    @endif

    {{-- New / edit list --}}
    @if ($listFormOpen)
        <x-sheet close="closeListForm" :label="$editingListId ? __('Edit list') : __('New list')" size="md" wire:key="list-form-{{ $editingListId ?? 'new' }}">
            <x-slot name="header">{{ $editingListId ? __('Edit list') : __('New list') }}</x-slot>
            <form wire:submit="saveList" id="list-form" class="space-y-4">
                <div>
                    <x-input-label for="list-name" :value="__('Name')" />
                    <input id="list-name" wire:model="listForm.name" placeholder="{{ __('e.g. Weekly shop, Drugstore, Party') }}" class="{{ $input }} mt-1">
                    <x-input-error :messages="$errors->get('listForm.name')" class="mt-1" />
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Icon') }}</p>
                    <div class="mt-1 flex flex-wrap gap-1.5" role="radiogroup">
                        @foreach ($icons as $icon)
                            <label @class(['flex h-10 w-10 cursor-pointer items-center justify-center rounded-xl text-xl ring-1', 'bg-indigo-50 ring-indigo-500 dark:bg-indigo-900/40' => $listForm['icon'] === $icon, 'ring-gray-200 dark:ring-gray-700' => $listForm['icon'] !== $icon])>
                                <input type="radio" wire:model.live="listForm.icon" value="{{ $icon }}" class="sr-only"> {{ (string) $icon }}
                            </label>
                        @endforeach
                    </div>
                </div>
                <div>
                    <x-input-label for="list-store-form" :value="__('Store (sorts the list by its walking route)')" />
                    <select id="list-store-form" wire:model="listForm.store_id" class="{{ $input }} mt-1">
                        <option value="">{{ __('Any store') }}</option>
                        @foreach ($stores as $store)
                            <option value="{{ $store->id }}">{{ $store->name }}</option>
                        @endforeach
                    </select>
                </div>
                <label class="flex min-h-11 items-start gap-3 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model="listForm.to_pantry" class="mt-0.5 size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
                    <span><span class="font-medium">{{ __('Bought items go to the pantry') }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Ticked off by mistake? Take the tick away and the pantry is as before.') }}</span></span>
                </label>
                <div>
                    <label for="shopping-ask" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Suggest going shopping (for you, all lists)') }}</label>
                    <select id="shopping-ask" wire:change="askFrom($event.target.value)" class="{{ $input }} mt-1">
                        @foreach (\App\Support\Shopping\ShoppingTrip::CHOICES as $choice)
                            <option value="{{ $choice }}" @selected($askFrom === $choice)>{{ $choice === 0 ? __('Never') : __('From :count items on', ['count' => $choice]) }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($askFrom > 0)
                    <div>
                        <label for="shopping-remind" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Then also ask with a notification') }}</label>
                        <select id="shopping-remind" wire:change="remindAt($event.target.value)" class="{{ $input }} mt-1">
                            @foreach (\App\Support\Shopping\ShoppingReminder::HOURS as $hour)
                                <option value="{{ $hour }}" @selected($remindHour === $hour)>{{ $hour === 0 ? __('Never') : __('At :time', ['time' => $hour.':00']) }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </form>
            <x-slot name="footer">
                <x-primary-button form="list-form">{{ __('Save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('listFormOpen', false)">{{ __('Cancel') }}</x-secondary-button>
                @if ($editingListId && $lists->where('household_id', $this->householdId)->count() > 1)
                    <button type="button" wire:click="deleteList({{ $editingListId }})" class="ms-auto text-sm text-red-600 underline dark:text-red-400">{{ __('Delete list') }}</button>
                @endif
            </x-slot>
        </x-sheet>
    @endif

    {{-- Stores and their walking route --}}
    @if ($storesOpen)
        <x-sheet close="closeStores" :label="__('Stores & walking route')" size="md" wire:key="stores-sheet">
            <x-slot name="header">🏪 {{ __('Stores & walking route') }}</x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Add the stores you shop at and drag the sections into the order you walk through the store. Lists with this store are sorted that way.') }}</p>

            <ul class="mt-4 space-y-2">
                @forelse ($stores as $store)
                    <li wire:key="store-{{ $store->id }}" class="rounded-xl border border-gray-200 dark:border-gray-700">
                        <div class="flex items-center justify-between gap-2 px-3 py-2">
                            <button type="button" wire:click="$set('sortingStoreId', {{ $sortingStoreId === $store->id ? 'null' : $store->id }})" class="min-w-0 flex-1 text-start" aria-expanded="{{ $sortingStoreId === $store->id ? 'true' : 'false' }}">
                                <span class="font-medium text-gray-900 dark:text-gray-100">{{ $store->name }}</span>
                                @if ($store->chainName())<span class="text-xs text-gray-500"> · {{ $store->chainName() }}</span>@endif
                            </button>
                            <button type="button" wire:click="deleteStore({{ $store->id }})" class="text-xs text-red-600 underline dark:text-red-400">{{ __('Delete') }}</button>
                        </div>
                        @if ($sortingStoreId === $store->id)
                            <label class="flex items-start gap-2 border-t border-gray-100 px-3 py-3 text-sm text-gray-700 dark:border-gray-700 dark:text-gray-300"><input type="checkbox" wire:click="toggleLearning({{ $store->id }})" @checked($store->learns) class="mt-0.5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"><span>{{ __('Learn the order from ticking off') }}<span class="block text-xs text-gray-500 dark:text-gray-400">{{ $store->learned ? __('Adapted to your last shopping trips.') : __('After two or three trips the order fits your way.') }}</span></span></label>
                            <ol class="space-y-1 border-t border-gray-100 p-2 dark:border-gray-700" x-sort="$wire.sortAisle({{ $store->id }}, $item, $position)" x-sort:config="{ animation: 150 }">
                                @foreach ($store->aisleOrder() as $index => $aisleKey)
                                    <li wire:key="store-{{ $store->id }}-aisle-{{ $aisleKey }}" x-sort:item="@js($aisleKey)" class="flex cursor-grab items-center gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm dark:bg-gray-900/50">
                                        <span class="text-gray-500 dark:text-gray-400" aria-hidden="true">⋮⋮</span>
                                        <span class="w-5 text-xs text-gray-500 dark:text-gray-400">{{ $index + 1 }}.</span>
                                        <span aria-hidden="true">{{ $aisles[$aisleKey]['icon'] }}</span> {{ $aisles[$aisleKey]['label'] }}
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </li>
                @empty
                    <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No stores yet.') }}</li>
                @endforelse
            </ul>

            <form wire:submit="addStore" class="mt-4 space-y-2 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Add store') }}</p>
                <div>
                    <label class="sr-only" for="store-name">{{ __('Name') }}</label>
                    <input id="store-name" wire:model="storeForm.name" placeholder="{{ __('e.g. REWE Hauptstraße') }}" class="{{ $input }}">
                    <x-input-error :messages="$errors->get('storeForm.name')" class="mt-1" />
                </div>
                <div class="flex gap-2">
                    <label class="sr-only" for="store-chain">{{ __('Chain') }}</label>
                    <select id="store-chain" wire:model="storeForm.chain" class="{{ $input }} flex-1">
                        <option value="">{{ __('Chain (optional)') }}</option>
                        @foreach ($chains as $key => $chain)
                            <option value="{{ $key }}">{{ $key === 'other' ? __('Other') : $chain['name'] }}</option>
                        @endforeach
                    </select>
                    <x-secondary-button type="submit" class="shrink-0 justify-center">＋ {{ __('Add') }}</x-secondary-button>
                </div>
            </form>
        </x-sheet>
    @endif
</div>
