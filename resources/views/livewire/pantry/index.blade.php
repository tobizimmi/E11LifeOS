<?php

use App\Livewire\Concerns\DeletesWithUndo;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\KeepsFormsComplete;
use App\Models\Item;
use App\Models\ShoppingList;
use App\Support\Pantry;
use App\Support\ShoppingLists;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The household stock: groceries and household supplies (toilet paper, detergent, …) with
 * quantity, minimum stock, storage place and best-before date. Kept in the pantry collection,
 * so recipes and the shopping list use the same stock. The crisis stock has a view of its own, in the
 * order in which it has to be used up.
 */
new #[Layout('layouts.app')] class extends Component
{
    use DeletesWithUndo, InteractsWithHousehold, KeepsFormsComplete;

    #[Url(as: 'stock', except: Pantry::RESERVE_NORMAL)]
    public string $stock = Pantry::RESERVE_NORMAL;

    #[Url(except: 'all')]
    public string $kind = 'all';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public bool $showForm = false;

    public ?int $editingId = null;

    /**
     * @var array{name: string, kind: string, quantity: string, unit: string, minimum: string, place: string, best_before: string, crisis: bool}
     */
    public array $entry = ['name' => '', 'kind' => Pantry::KIND_FOOD, 'quantity' => '1', 'unit' => '', 'minimum' => '', 'place' => '', 'best_before' => '', 'crisis' => false];

    public function mount(): void
    {
        $this->resolveHousehold();
    }

    public function create(): void
    {
        $this->reset('entry', 'editingId');
        $this->entry['crisis'] = $this->stock === Pantry::RESERVE_CRISIS;
        $this->entry['kind'] = $this->kind === Pantry::KIND_SUPPLIES ? Pantry::KIND_SUPPLIES : Pantry::KIND_FOOD;
        $this->resetValidation();
        $this->showForm = true;
    }

    public function edit(int $itemId): void
    {
        $this->findEntry($itemId);
        $row = Pantry::inventory(Auth::user(), (int) $this->householdId)->first(fn (array $row) => $row['item']->id === $itemId) ?? abort(404);
        $number = fn (?float $value) => $value === null ? '' : str_replace('.', ',', (string) ($value + 0));
        $this->editingId = $itemId;
        $this->entry = [
            'name' => $row['name'], 'kind' => $row['kind'], 'quantity' => $number($row['quantity']), 'unit' => $row['unit'], 'minimum' => $number($row['minimum']),
            'place' => $row['place_id'], 'best_before' => (string) $row['best_before']?->toDateString(), 'crisis' => $row['crisis'],
        ];
        $this->resetValidation();
        $this->showForm = true;
    }

    public function delete(int $itemId): void
    {
        $this->deleteWithUndo($this->findEntry($itemId));
        $this->reset('showForm', 'editingId', 'entry');
    }

    /**
     * Crisis stock that has to go: back to the normal stock, where recipes use it up.
     */
    public function release(int $itemId): void
    {
        $item = $this->findEntry($itemId);
        Pantry::setCrisis($item, false);
        $this->dispatch('toast', message: __(':name is now part of the normal stock.', ['name' => $item->title]));
    }

    public function save(): void
    {
        $this->entry['quantity'] = str_replace(',', '.', trim($this->entry['quantity']));
        $this->entry['minimum'] = str_replace(',', '.', trim($this->entry['minimum']));

        $data = $this->validate([
            'entry.name' => ['required', 'string', 'max:255'],
            'entry.kind' => ['required', Rule::in([Pantry::KIND_FOOD, Pantry::KIND_SUPPLIES])],
            'entry.quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'entry.unit' => ['nullable', 'string', 'max:30'],
            'entry.minimum' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'entry.place' => ['nullable', 'string', 'max:20'],
            'entry.best_before' => ['nullable', 'date'],
            'entry.crisis' => ['boolean'],
        ], attributes: ['entry.name' => __('Name'), 'entry.best_before' => $this->entry['crisis'] ? __('Use up by') : __('Best before')])['entry'];

        $values = [
            'name' => $data['name'],
            'kind' => $data['kind'],
            'quantity' => ($data['quantity'] ?? '') !== '' ? (float) $data['quantity'] : null,
            'unit' => trim((string) ($data['unit'] ?? '')),
            'minimum' => ($data['minimum'] ?? '') !== '' ? (float) $data['minimum'] : null,
            'place' => (string) ($data['place'] ?? ''),
            'best_before' => ($data['best_before'] ?? '') ?: null,
            'crisis' => (bool) $data['crisis'],
        ];

        if ($this->editingId) {
            Pantry::update(Auth::user(), $this->findEntry($this->editingId), $values);
        } else {
            Pantry::add(Auth::user(), (int) $this->householdId, $values);
        }

        // Shows the entry where it now belongs.
        $this->stock = $values['crisis'] ? Pantry::RESERVE_CRISIS : Pantry::RESERVE_NORMAL;
        $this->dispatch('toast', message: $this->editingId ? __('Saved.') : __(':name is in stock.', ['name' => $data['name']]));
        $this->reset('showForm', 'editingId', 'entry');
    }

    public function adjust(int $itemId, int $delta): void
    {
        Pantry::adjust($this->findEntry($itemId), $delta > 0 ? 1 : -1);
    }

    /**
     * Puts one entry (or, without id, everything running low) on the shopping list.
     */
    public function toShoppingList(?int $itemId = null): void
    {
        $rows = Pantry::inventory(Auth::user(), (int) $this->householdId)
            ->filter(fn (array $row) => $itemId === null ? $row['low'] && $row['crisis'] === $this->isCrisisView() : $row['item']->id === $itemId);
        $list = \App\Support\Shopping\MyLists::ownStandard(Auth::user(), (int) $this->householdId);

        foreach ($rows as $row) {
            ShoppingLists::add($list, $row['name'], Pantry::missing($row), Auth::id());
        }

        $this->dispatch('toast', message: trans_choice(':count item put on the shopping list.|:count items put on the shopping list.', $rows->count()));
    }

    private function isCrisisView(): bool
    {
        return $this->stock === Pantry::RESERVE_CRISIS;
    }

    /**
     * The crisis stock by the month in which it has to be used up.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, array<string, mixed>>>
     */
    private function byMonth($rows)
    {
        return $rows->sortBy(fn (array $row) => [$row['quantity'] === 0.0 ? 1 : 0, $row['best_before']?->toDateString() ?? '9999', mb_strtolower($row['name'])])
            ->groupBy(fn (array $row) => match (true) {
                $row['quantity'] === 0.0 => __('Used up'),
                $row['best_before'] === null => __('Without a use-by date'),
                $row['best_before']->lt(today()) => __('Use-by date has passed'),
                default => $row['best_before']->translatedFormat('F Y'),
            });
    }

    private function findEntry(int $itemId): Item
    {
        $collection = Pantry::collectionFor((int) $this->householdId) ?? abort(404);

        return Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->where('collection_id', $collection->id)->find($itemId) ?? abort(404);
    }

    public function with(): array
    {
        $user = Auth::user();
        $collection = Pantry::ensure($user, (int) $this->householdId);
        $everything = Pantry::inventory($user, (int) $this->householdId);
        $isCrisisView = $this->isCrisisView();
        $all = $everything->where('crisis', $isCrisisView)->values();
        $term = mb_strtolower(trim($this->search));
        $rows = $all
            ->filter(fn (array $row) => $this->kind === 'all' || $row['kind'] === $this->kind)
            ->filter(fn (array $row) => $term === '' || str_contains(mb_strtolower($row['name']), $term))
            ->sortBy(fn (array $row) => [$row['low'] ? 0 : 1, mb_strtolower($row['name'])])
            ->values();

        return [
            'collection' => $collection,
            'groups' => $isCrisisView ? $this->byMonth($rows) : collect(['' => $rows])->filter(fn ($group) => $group->isNotEmpty()),
            'isCrisisView' => $isCrisisView,
            'stockCounts' => [Pantry::RESERVE_NORMAL => $everything->where('crisis', false)->count(), Pantry::RESERVE_CRISIS => $everything->where('crisis', true)->count()],
            'crisisDue' => Pantry::crisisDue($user, (int) $this->householdId),
            'counts' => ['all' => $all->count(), Pantry::KIND_FOOD => $all->where('kind', Pantry::KIND_FOOD)->count(), Pantry::KIND_SUPPLIES => $all->where('kind', Pantry::KIND_SUPPLIES)->count()],
            'lowCount' => $all->where('low', true)->count(),
            'expiring' => Pantry::expiring($user, (int) $this->householdId, 7)->where('crisis', false)->values(),
            'places' => Pantry::places($collection),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
    $amount = fn (?float $value) => $value === null ? '–' : rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    $tabs = ['all' => __('All'), Pantry::KIND_FOOD => '🥫 '.__('Groceries'), Pantry::KIND_SUPPLIES => '🧻 '.__('Household supplies')];
@endphp

<div x-on:page-primary.window="$wire.create()">
    <x-slot name="header">
        <x-page-header :title="__('Pantry')" :action="__('Add to stock')" />
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-2 gap-1 rounded-xl bg-gray-200/70 p-1 dark:bg-gray-800" role="tablist" aria-label="{{ __('Stock type') }}">
                @foreach ([Pantry::RESERVE_NORMAL => '🥫 '.__('Normal stock'), Pantry::RESERVE_CRISIS => '🛟 '.__('Crisis stock')] as $stockKey => $stockLabel)
                    <button type="button" role="tab" wire:click="$set('stock', '{{ $stockKey }}')" aria-selected="{{ $stock === $stockKey ? 'true' : 'false' }}" @class(['min-h-10 rounded-lg px-3 py-1.5 text-sm font-medium', 'bg-white text-gray-900 shadow-xs dark:bg-gray-600 dark:text-white' => $stock === $stockKey, 'text-gray-600 dark:text-gray-300' => $stock !== $stockKey])>{{ $stockLabel }} <span class="opacity-70">{{ $stockCounts[$stockKey] }}</span></button>
                @endforeach
            </div>

            @if ($crisisDue->isNotEmpty())
                <section class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-orange-50 p-4 ring-1 ring-orange-200 dark:bg-orange-900/20 dark:ring-orange-800">
                    <p class="min-w-0 flex-1 text-sm text-orange-900 dark:text-orange-200">🛟 {{ trans_choice('Crisis stock: :count item has to be used up in the next months.|Crisis stock: :count items have to be used up in the next months.', $crisisDue->count()) }}
                        <span class="block text-xs">{{ $crisisDue->take(4)->map(fn (array $row) => $row['name'].' ('.$row['best_before']->format('d.m.Y').')')->implode(', ') }}{{ $crisisDue->count() > 4 ? ' …' : '' }}</span></p>
                    @if (! $isCrisisView)
                        <button type="button" wire:click="$set('stock', '{{ Pantry::RESERVE_CRISIS }}')" class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-orange-800 ring-1 ring-orange-300 hover:bg-orange-100 dark:bg-gray-800 dark:text-orange-200 dark:ring-orange-700">{{ __('Show') }}</button>
                    @endif
                </section>
            @endif

            @if ($lowCount > 0 || $expiring->isNotEmpty())
                <section class="grid gap-3 sm:grid-cols-2" aria-label="{{ __('What needs attention') }}">
                    @if ($lowCount > 0)
                        <div class="flex items-center justify-between gap-3 rounded-2xl bg-amber-50 p-4 ring-1 ring-amber-200 dark:bg-amber-900/20 dark:ring-amber-800">
                            <p class="text-sm text-amber-900 dark:text-amber-200">⚠️ {{ trans_choice(':count item is running low.|:count items are running low.', $lowCount) }}</p>
                            <button type="button" wire:click="toShoppingList" class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-amber-800 ring-1 ring-amber-300 hover:bg-amber-100 dark:bg-gray-800 dark:text-amber-200 dark:ring-amber-700">🛒 {{ __('On the shopping list') }}</button>
                        </div>
                    @endif
                    @if ($expiring->isNotEmpty() && ! $isCrisisView)
                        <div class="rounded-2xl bg-red-50 p-4 ring-1 ring-red-200 dark:bg-red-900/20 dark:ring-red-800">
                            <p class="text-sm text-red-900 dark:text-red-200">⏳ {{ __('Use soon') }}: {{ $expiring->take(5)->map(fn (array $row) => $row['name'].' ('.$row['best_before']->format('d.m.').')')->implode(', ') }}</p>
                            <a href="{{ route('recipes.index', ['pantry' => $expiring->pluck('name')->implode(', ')]) }}" wire:navigate class="mt-1 inline-block text-xs text-red-800 underline dark:text-red-300">{{ __('Find recipes for it') }}</a>
                        </div>
                    @endif
                </section>
            @endif

            @if ($showForm)
                <form wire:submit="save" class="grid gap-3 rounded-2xl bg-white p-5 shadow-xs sm:grid-cols-6 dark:bg-gray-800">
                    <label class="text-sm text-gray-700 sm:col-span-4 dark:text-gray-300">{{ __('What?') }}<input type="text" wire:model="entry.name" class="{{ $input }}" placeholder="{{ $entry['kind'] === Pantry::KIND_SUPPLIES ? __('e.g. toilet paper, dish soap, batteries') : __('e.g. pasta, rice, canned tomatoes') }}" autofocus><x-input-error :messages="$errors->get('entry.name')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Kind') }}
                        <select wire:model.live="entry.kind" class="{{ $input }}">
                            <option value="{{ Pantry::KIND_FOOD }}">🥫 {{ __('Groceries') }}</option>
                            <option value="{{ Pantry::KIND_SUPPLIES }}">🧻 {{ __('Household supplies') }}</option>
                        </select>
                    </label>
                    <label class="text-sm text-gray-700 sm:col-span-1 dark:text-gray-300">{{ __('Quantity') }}<input type="text" inputmode="decimal" wire:model="entry.quantity" class="{{ $input }}"><x-input-error :messages="$errors->get('entry.quantity')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-1 dark:text-gray-300">{{ __('Unit') }}<input type="text" wire:model="entry.unit" class="{{ $input }}" placeholder="{{ __('pcs') }}"></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Minimum stock') }}<input type="text" inputmode="decimal" wire:model="entry.minimum" class="{{ $input }}" placeholder="{{ __('optional') }}"><x-input-error :messages="$errors->get('entry.minimum')" /></label>
                    <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Place') }}
                        <select wire:model="entry.place" class="{{ $input }}">
                            <option value="">–</option>
                            @foreach ($places as $placeId => $placeName)
                                <option value="{{ $placeId }}">{{ $placeName }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if ($entry['kind'] === Pantry::KIND_FOOD || $entry['crisis'] || $entry['best_before'] !== '')
                        <label class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ $entry['crisis'] ? __('Use up by') : __('Best before') }}<x-typed-date model="entry.best_before" future :class="$input" wire:key="use-by-{{ $editingId ?? 'new' }}" /><x-input-error :messages="$errors->get('entry.best_before')" /></label>
                    @endif
                    <label class="flex items-start gap-2 text-sm text-gray-700 sm:col-span-6 dark:text-gray-300">
                        <input type="checkbox" wire:model.live="entry.crisis" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600">
                        <span>🛟 {{ __('Crisis stock') }}<span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Put aside for emergencies: recipes leave it alone. From half a year before the date you are reminded once a month.') }}</span></span>
                    </label>
                    <div class="flex flex-wrap items-end gap-2 sm:col-span-6">
                        <x-primary-button>{{ $editingId ? __('Save') : __('Add') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="$set('showForm', false)">{{ __('Cancel') }}</x-secondary-button>
                        @if ($editingId)
                            <button type="button" wire:click="delete({{ $editingId }})" class="ms-auto text-sm text-red-600 underline dark:text-red-400">{{ __('Delete') }}</button>
                        @else
                            <p class="ms-auto text-xs text-gray-500 dark:text-gray-400">{{ $entry['crisis'] ? __('Already in stock with the same date? The quantity is added.') : __('Already in stock? The quantity is added.') }}</p>
                        @endif
                    </div>
                </form>
            @endif

            <div class="flex flex-wrap items-center gap-2">
                <nav class="flex gap-1 overflow-x-auto" role="tablist" aria-label="{{ __('Kind') }}">
                    @foreach ($tabs as $tabKey => $tabLabel)
                        <button type="button" role="tab" wire:click="$set('kind', '{{ $tabKey }}')" aria-selected="{{ $kind === $tabKey ? 'true' : 'false' }}" @class(['shrink-0 rounded-full px-3 py-1.5 text-sm', 'bg-indigo-600 text-white' => $kind === $tabKey, 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700' => $kind !== $tabKey])>
                            {!! \App\Support\Symbols::html($tabLabel) !!} <span class="opacity-70">{{ $counts[$tabKey] }}</span>
                        </button>
                    @endforeach
                </nav>
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search') }}" aria-label="{{ __('Search') }}" class="ms-auto w-full rounded-full border-gray-300 px-4 py-1.5 text-sm sm:w-56 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
            </div>

            @if ($groups->isEmpty())
                <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800">
                    <p class="text-3xl" aria-hidden="true">🥫🧻</p>
                    <p class="mt-2 font-medium text-gray-900 dark:text-gray-100">{{ $search !== '' ? __('Nothing found.') : ($isCrisisView ? __('No crisis stock yet.') : __('Nothing in stock yet.')) }}</p>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $isCrisisView ? __('Water, cans, candles, medicine: enter what you put aside with its use-by date, and you see month by month what has to go.') : __('Keep track of groceries and household supplies – with a minimum stock they land on the shopping list in time.') }}</p>
                    <x-primary-button type="button" wire:click="create" class="mt-4">+ {{ __('Add to stock') }}</x-primary-button>
                </div>
            @else
                @foreach ($groups as $month => $rows)
                <section wire:key="stock-of-{{ md5($month) }}" class="space-y-2">
                @if ($month !== '')
                    <h2 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ $month }} <span class="font-normal opacity-70">{{ $rows->count() }}</span></h2>
                @endif
                <ul class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-xs dark:divide-gray-700 dark:bg-gray-800">
                    @foreach ($rows as $row)
                        @php($expiresSoon = $row['best_before'] && $row['best_before']->lte(today()->addDays(7)))
                        <li wire:key="stock-{{ $row['item']->id }}" class="flex items-center gap-3 px-4 py-3">
                            <span class="text-lg" aria-hidden="true">{{ $row['kind'] === Pantry::KIND_SUPPLIES ? '🧻' : '🥫' }}</span>
                            <div class="min-w-0 flex-1">
                                <button type="button" wire:click="edit({{ $row['item']->id }})" class="block max-w-full truncate text-start font-medium text-gray-900 hover:underline dark:text-gray-100" title="{{ __('Edit') }}">{{ $row['name'] }}</button>
                                <p class="flex flex-wrap gap-x-2 text-xs text-gray-500 dark:text-gray-400">
                                    @if ($row['place'] !== '')
                                        <span>📍 {{ $row['place'] }}</span>
                                    @endif
                                    @if ($row['minimum'] !== null)
                                        <span>{{ __('Minimum :amount', ['amount' => $amount($row['minimum'])]) }}</span>
                                    @endif
                                    @if ($row['best_before'])
                                        <span @class(['font-medium text-red-700 dark:text-red-300' => $expiresSoon])>⏳ {{ $row['best_before']->format('d.m.Y') }}@if ($isCrisisView) · {{ $row['best_before']->isToday() ? __('today') : $row['best_before']->diffForHumans(today(), ['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW]) }}@endif</span>
                                    @endif
                                    @if ($row['low'])
                                        <span class="font-medium text-amber-700 dark:text-amber-300">⚠️ {{ __('Running low') }}</span>
                                    @endif
                                </p>
                                @if ($isCrisisView && $row['best_before'] && $crisisDue->contains(fn (array $due) => $due['item']->id === $row['item']->id))
                                    <button type="button" wire:click="release({{ $row['item']->id }})" class="mt-1.5 min-h-8 rounded-lg px-2 py-1 text-xs text-orange-800 ring-1 ring-orange-300 hover:bg-orange-50 dark:text-orange-200 dark:ring-orange-700 dark:hover:bg-gray-700" title="{{ __('Move to the normal stock, so recipes use it up') }}">🍳 {{ __('Use up now') }}</button>
                                @endif
                            </div>
                            @if ($row['low'])
                                <button type="button" wire:click="toShoppingList({{ $row['item']->id }})" class="hidden rounded-lg px-2 py-1 text-xs text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 sm:inline-block dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700" title="{{ __('On the shopping list') }}">🛒</button>
                            @endif
                            <div class="flex items-center gap-1" role="group" aria-label="{{ __('Quantity') }}: {{ $row['name'] }}">
                                <button type="button" wire:click="adjust({{ $row['item']->id }}, -1)" class="flex h-8 w-8 items-center justify-center rounded-full text-lg text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-700 dark:hover:bg-gray-700 pointer-coarse:h-10 pointer-coarse:w-10" aria-label="{{ __('One less') }}">−</button>
                                <span class="min-w-[4.5rem] text-center text-sm tabular-nums text-gray-900 dark:text-gray-100">{{ $amount($row['quantity']) }} {{ $row['unit'] }}</span>
                                <button type="button" wire:click="adjust({{ $row['item']->id }}, 1)" class="flex h-8 w-8 items-center justify-center rounded-full text-lg text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-700 dark:hover:bg-gray-700 pointer-coarse:h-10 pointer-coarse:w-10" aria-label="{{ __('One more') }}">+</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
                </section>
                @endforeach
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    {{ $isCrisisView ? __('Recipes leave the crisis stock alone. “Use up now” moves an item to the normal stock.') : __('Cooking a recipe takes its ingredients out of the stock.') }}
                    <a href="{{ route('collections.show', $collection) }}" wire:navigate class="underline">{{ __('Edit all fields in the collection') }}</a>
                </p>
            @endif
        </div>
    </div>
</div>
