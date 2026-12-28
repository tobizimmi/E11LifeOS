<?php

use App\Events\HouseholdItemsChanged;
use App\Http\Middleware\RequireVault;
use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Support\Collections\EntryCompare;
use App\Support\Collections\FormulaEvaluator;
use App\Support\Security\ProtectedCollections;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Compares two columns, a few entries or two whole collections, see EntryCompare.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    private const MOST_ROWS = 300;

    #[Locked]
    public int $collectionId;

    #[Url(except: 'columns')]
    public string $mode = 'columns';

    #[Url(except: '')]
    public string $a = '';

    #[Url(except: '')]
    public string $b = '';

    /** The other collection. */
    #[Url(as: 'with', except: '')]
    public string $other = '';

    /** Chosen entries, "12,15". */
    #[Url(except: '')]
    public string $ids = '';

    #[Url(except: false)]
    public bool $onlyDifferent = false;

    public function mount(int $collection): void
    {
        $this->resolveHousehold();
        $model = $this->collection($collection);
        $this->collectionId = $model->id;
        $this->mode = in_array($this->mode, EntryCompare::MODES, true) ? $this->mode : 'columns';
        $this->mode === 'columns' ? $this->suggestColumns() : null;
    }

    private function collection(int $id): Collection
    {
        return Collection::query()->visibleTo(Auth::user(), (int) $this->householdId)->with('properties')->findOrFail($id);
    }

    public function setMode(string $mode): void
    {
        abort_unless(in_array($mode, EntryCompare::MODES, true), 422);
        $this->mode = $mode;
        $this->reset('a', 'b');
        $mode === 'columns' ? $this->suggestColumns() : null;
    }

    public function updatedOther(): void
    {
        $this->reset('a', 'b');
    }

    public function toggleEntry(int $id): void
    {
        $chosen = $this->chosen();
        $this->ids = implode(',', in_array($id, $chosen, true) ? array_diff($chosen, [$id]) : array_slice([...$chosen, $id], -EntryCompare::MOST_ENTRIES));
    }

    /**
     * The first two numbers, otherwise the first two dates or columns.
     */
    private function suggestColumns(): void
    {
        $collection = $this->collection($this->collectionId);
        $columns = array_map(strval(...), array_keys(EntryCompare::columns($collection)));

        if (in_array($this->a, $columns, true) && in_array($this->b, $columns, true)) {
            return;
        }

        $best = collect([CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE])
            ->map(fn (string $type) => $collection->properties->where('type', $type)->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all())
            ->first(fn (array $ids): bool => count($ids) > 1) ?? [...array_slice($columns, 1), ...$columns];
        [$this->a, $this->b] = [$best[0], $best[1] ?? $best[0]];
    }

    /**
     * @return list<int>
     */
    private function chosen(): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map(intval(...), explode(',', $this->ids))))), 0, EntryCompare::MOST_ENTRIES);
    }

    /**
     * Keeps the difference as a column of its own that is always up to date.
     */
    public function keepAsColumn(): void
    {
        $collection = $this->collection($this->collectionId);
        $columns = EntryCompare::columns($collection);
        abort_unless(isset($columns[$this->a], $columns[$this->b]), 422);
        $formula = '{'.$columns[$this->b].'} - {'.$columns[$this->a].'}';

        if (FormulaEvaluator::problem($formula, $collection->properties, $collection->titleName()) !== null) {
            $this->dispatch('toast', message: __('These columns cannot be calculated with.'));

            return;
        }

        $collection->properties()->create([
            'name' => mb_substr(__('Difference').' '.$columns[$this->b].' – '.$columns[$this->a], 0, 100),
            'type' => CollectionProperty::TYPE_FORMULA,
            'options' => ['formula' => $formula] + array_intersect_key($collection->properties->firstWhere('id', (int) $this->b)->options ?? [], ['format' => 0, 'unit' => 0, 'decimals' => 0]),
            'position' => (int) $collection->properties()->max('position') + 1,
        ]);
        HouseholdItemsChanged::dispatch((int) $this->householdId, 'collection');
        $this->dispatch('toast', message: __('The difference is now a column of the collection.'));
    }

    public function with(): array
    {
        $collection = $this->collection($this->collectionId);
        $compare = new EntryCompare(Auth::user(), (int) $this->householdId);
        $columns = EntryCompare::columns($collection);
        $second = $this->mode === 'collections' && ctype_digit($this->other) ? $this->collection((int) $this->other) : null;
        $isClosed = $second?->protected && ProtectedCollections::areClosed(Auth::user());
        $secondColumns = $second ? EntryCompare::columns($second) : [];
        [$keyA, $keyB] = [isset($columns[$this->a]) ? $this->a : 'title', isset($secondColumns[$this->b]) ? $this->b : 'title'];

        if ($second?->protected && ! $isClosed) {
            request()->attributes->set(RequireVault::SHOWN, true);
        }

        return [
            'collection' => $collection,
            'columns' => $columns,
            'second' => $second,
            'secondColumns' => $secondColumns,
            'isClosed' => $isClosed,
            'chosen' => $this->chosen(),
            'mostRows' => self::MOST_ROWS,
            'keys' => [$keyA, $keyB],
            'others' => $this->mode === 'collections' ? Collection::query()->visibleTo(Auth::user(), (int) $this->householdId)->whereNull('system_key')->whereKeyNot($collection->id)->orderBy('name')->get(['id', 'name', 'icon']) : collect(),
            'allEntries' => $this->mode === 'entries' ? \App\Models\Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())->where('collection_id', $collection->id)->orderBy('title')->limit(500)->get(['id', 'title', 'collection_id']) : collect(),
            'result' => match (true) {
                $this->mode === 'columns' && isset($columns[$this->a], $columns[$this->b]) => $compare->byColumns($collection, $this->a, $this->b),
                $this->mode === 'entries' && count($this->chosen()) > 1 => $compare->byEntries($collection, $this->chosen()),
                $second !== null && ! $isClosed => $compare->byCollections($collection, $second, $keyA, $keyB),
                default => null,
            },
        ];
    }
}; ?>

@php
    $field = 'block w-full min-w-0 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
    $card = 'rounded-2xl bg-white shadow-xs ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700';
    $entryUrl = fn (int $collectionId, int $id): string => route('collections.show', ['collection' => $collectionId, 'entry' => $id]);
    $isDifferent = 'bg-amber-50 text-amber-950 dark:bg-amber-900/30 dark:text-amber-100';
@endphp

<div @if ($collection->protected || $second?->protected) data-vault-content @endif>
    <x-slot name="header">
        <x-page-header :title="__('Compare')" :back="[route('collections.show', $collection), $collection->name]" />
    </x-slot>

    <div class="mx-auto max-w-5xl space-y-4 px-4 py-6 sm:px-6 lg:px-8">
        <div class="grid grid-cols-3 gap-1 rounded-xl bg-gray-100 p-1 text-sm dark:bg-gray-900" role="tablist" aria-label="{{ __('What to compare') }}">
            @foreach (['columns' => __('Columns'), 'entries' => __('Entries'), 'collections' => __('Tables')] as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $mode === $key ? 'true' : 'false' }}" wire:click="setMode('{{ $key }}')" @class(['min-h-10 rounded-lg px-2 font-medium', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-white' => $mode === $key, 'text-gray-600 dark:text-gray-300' => $mode !== $key])>{{ $label }}</button>
            @endforeach
        </div>

        @if ($mode === 'columns')
            <div class="{{ $card }} grid gap-3 p-4 sm:grid-cols-[1fr_auto_1fr] sm:items-end">
                <label class="min-w-0 text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('First column') }}
                    <select wire:model.live="a" class="{{ $field }} mt-1">@foreach ($columns as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                </label>
                <button type="button" wire:click="$set('a', '{{ $b }}'); $set('b', '{{ $a }}')" class="hidden min-h-10 rounded-lg px-3 text-gray-600 hover:bg-gray-100 sm:block dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Swap') }}" title="{{ __('Swap') }}">⇄</button>
                <label class="min-w-0 text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Second column') }}
                    <select wire:model.live="b" class="{{ $field }} mt-1">@foreach ($columns as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                </label>
            </div>

            @if ($result !== null)
                @php $rows = array_values(array_filter($result['rows'], fn (array $row): bool => ! $onlyDifferent || ! $row['same'])); $numbers = $result['total'] !== null || array_filter($result['rows'], fn (array $row): bool => $row['difference'] !== null) !== []; @endphp
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-700 dark:text-gray-200">
                    <span><strong>{{ $result['same'] }}</strong> {{ __('equal') }}</span>
                    <span><strong>{{ $result['different'] }}</strong> {{ __('different') }}</span>
                    <label class="flex min-h-10 items-center gap-2"><input type="checkbox" wire:model.live="onlyDifferent" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Only differences') }}</label>
                    @if ($numbers && $a !== $b)
                        <x-secondary-button type="button" wire:click="keepAsColumn" class="ms-auto">＋ {{ __('Keep the difference as a column') }}</x-secondary-button>
                    @endif
                </div>
                <div class="{{ $card }} overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="border-b border-gray-200 text-left text-gray-600 dark:border-gray-700 dark:text-gray-300">
                            <tr>
                                <th class="px-3 py-2 font-medium">{{ $collection->titleName() }}</th>
                                <th class="px-3 py-2 font-medium">{{ $columns[$a] }}</th>
                                <th class="px-3 py-2 font-medium">{{ $columns[$b] }}</th>
                                <th class="px-3 py-2 font-medium">{{ __('Difference') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse (array_slice($rows, 0, $mostRows) as $row)
                                <tr wire:key="row-{{ $row['id'] }}">
                                    <td class="px-3 py-2"><a href="{{ $entryUrl($collection->id, $row['id']) }}" wire:navigate class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $row['title'] }}</a></td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $row['a'] ?: '–' }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $row['b'] ?: '–' }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">
                                        @if ($row['same'])<span class="text-gray-500 dark:text-gray-400">= {{ __('equal') }}</span>
                                        @elseif ($row['difference'] !== null)<strong>{{ $row['direction'] > 0 ? '▲' : ($row['direction'] < 0 ? '▼' : '') }} {{ $row['difference'] }}</strong>@if ($row['percent'] !== null) <span class="text-gray-500 dark:text-gray-400">({{ $row['percent'] }})</span>@endif
                                        @else<span class="rounded-full px-2 py-0.5 {{ $isDifferent }}">≠ {{ __('different') }}</span>@endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-3 py-6 text-center text-gray-500 dark:text-gray-400">{{ $result['rows'] === [] ? __('No entries yet.') : __('Everything is the same.') }}</td></tr>
                            @endforelse
                        </tbody>
                        @if ($result['total'] !== null)
                            <tfoot class="border-t border-gray-200 font-semibold dark:border-gray-700">
                                <tr>
                                    <td class="px-3 py-2">{{ __('Sum') }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $result['total']['a'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $result['total']['b'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $result['total']['difference'] }}@if ($result['total']['percent'] !== null) <span class="font-normal text-gray-500 dark:text-gray-400">({{ $result['total']['percent'] }})</span>@endif</td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
                @if (count($rows) > $mostRows)<p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Showing the first :count.', ['count' => $mostRows]) }}</p>@endif
            @endif
        @elseif ($mode === 'entries')
            <details class="{{ $card }} p-4" @if (count($chosen) < 2) open @endif>
                <summary class="cursor-pointer text-sm font-medium text-gray-800 dark:text-gray-100">{{ __('Choose entries (2 to :count)', ['count' => \App\Support\Collections\EntryCompare::MOST_ENTRIES]) }}</summary>
                <div class="mt-3 max-h-72 space-y-1 overflow-y-auto">
                    @foreach ($allEntries as $entry)
                        <label wire:key="pick-{{ $entry->id }}" class="flex min-h-10 items-center gap-3 rounded-lg px-2 text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                            <input type="checkbox" @checked(in_array($entry->id, $chosen, true)) wire:change="toggleEntry({{ $entry->id }})" wire:key="pick-{{ $entry->id }}-{{ in_array($entry->id, $chosen, true) ? 1 : 0 }}" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
                            <span class="min-w-0 truncate text-gray-800 dark:text-gray-100">{{ $entry->title }}</span>
                        </label>
                    @endforeach
                </div>
            </details>
            @if ($result !== null)
                <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-200"><input type="checkbox" wire:model.live="onlyDifferent" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Only differences') }}</label>
                <div class="{{ $card }} overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="border-b border-gray-200 text-left dark:border-gray-700">
                            <tr>
                                <th class="sticky start-0 bg-white px-3 py-2 dark:bg-gray-800"><span class="sr-only">{{ __('Column') }}</span></th>
                                @foreach ($result['entries'] as $entry)<th class="min-w-[9rem] px-3 py-2"><a href="{{ $entryUrl($collection->id, $entry['id']) }}" wire:navigate class="hover:underline">{{ $entry['title'] }}</a></th>@endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($result['rows'] as $row)
                                @continue($onlyDifferent && $row['same'])
                                <tr>
                                    <th scope="row" class="sticky start-0 bg-white px-3 py-2 text-left font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">{{ $row['name'] }}</th>
                                    @foreach ($row['cells'] as $cell)<td @class(['px-3 py-2 align-top', $isDifferent => ! $row['same']])>{{ $cell ?: '–' }}</td>@endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Marked lines differ.') }}</p>
            @endif
        @else
            <div class="{{ $card }} space-y-3 p-4">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Compare “:name” with', ['name' => $collection->name]) }}
                    <select wire:model.live="other" class="{{ $field }} mt-1">
                        <option value="">{{ __('Choose a table …') }}</option>
                        @foreach ($others as $choice)<option value="{{ $choice->id }}">{{ $choice->displayIcon() }} {{ $choice->name }}</option>@endforeach
                    </select>
                </label>
                @if ($second && ! $isClosed)
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="min-w-0 text-sm text-gray-600 dark:text-gray-300">{{ __('Same entry if this matches:') }} {{ $collection->name }}
                            <select wire:model.live="a" class="{{ $field }} mt-1">@foreach ($columns as $id => $name)<option value="{{ $id }}" @selected($keys[0] === (string) $id)>{{ $name }}</option>@endforeach</select>
                        </label>
                        <label class="min-w-0 text-sm text-gray-600 dark:text-gray-300">{{ __('and this:') }} {{ $second->name }}
                            <select wire:model.live="b" class="{{ $field }} mt-1">@foreach ($secondColumns as $id => $name)<option value="{{ $id }}" @selected($keys[1] === (string) $id)>{{ $name }}</option>@endforeach</select>
                        </label>
                    </div>
                @endif
            </div>
            @if ($isClosed)
                <p class="{{ $card }} p-4 text-sm text-gray-700 dark:text-gray-200">🔒 {{ __('This table is protected.') }} <a href="{{ route('collections.show', $second) }}" wire:navigate class="text-indigo-700 underline dark:text-indigo-300">{{ __('Open it first') }}</a></p>
            @elseif ($result !== null)
                <div class="grid grid-cols-2 gap-2 text-center text-sm sm:grid-cols-4">
                    @foreach ([[$result['same'], __('equal')], [count($result['different']), __('different')], [count($result['only_a']), __('only in “:name”', ['name' => $collection->name])], [count($result['only_b']), __('only in “:name”', ['name' => $second->name])]] as [$count, $label])
                        <div class="{{ $card }} p-3"><strong class="block text-2xl tabular-nums text-gray-900 dark:text-gray-100">{{ $count }}</strong><span class="text-gray-600 dark:text-gray-300">{{ $label }}</span></div>
                    @endforeach
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $result['columns'] === [] ? __('The tables have no columns with the same name, so only the entries are compared.') : __('Compared columns: :names', ['names' => implode(', ', $result['columns'])]) }}</p>
                @if ($result['different'] !== [])
                    <section class="{{ $card }} p-4">
                        <h3 class="mb-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Different') }}</h3>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach (array_slice($result['different'], 0, $mostRows) as $row)
                                <li class="py-3 text-sm" wire:key="different-{{ $row['id'] }}">
                                    <a href="{{ $entryUrl($collection->id, $row['id']) }}" wire:navigate class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $row['title'] }}</a>
                                    @foreach ($row['cells'] as $cell)
                                        <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $cell['name'] }}: <span class="text-gray-900 dark:text-gray-100">{{ $cell['a'] ?: '–' }}</span> → <strong class="rounded-sm px-1 {{ $isDifferent }}">{{ $cell['b'] ?: '–' }}</strong></p>
                                    @endforeach
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @foreach ([['only_a', $collection], ['only_b', $second]] as [$part, $owner])
                    @if ($result[$part] !== [])
                        <section class="{{ $card }} p-4" wire:key="{{ $part }}">
                            <h3 class="mb-2 font-semibold text-gray-900 dark:text-gray-100">{{ __('Only in “:name”', ['name' => $owner->name]) }}</h3>
                            <ul class="grid gap-x-4 sm:grid-cols-2">
                                @foreach (array_slice($result[$part], 0, $mostRows) as $row)<li class="min-w-0"><a href="{{ $entryUrl($owner->id, $row['id']) }}" wire:navigate class="block min-h-9 truncate py-1.5 text-sm text-gray-800 hover:underline dark:text-gray-100">{{ $row['title'] }}</a></li>@endforeach
                            </ul>
                        </section>
                    @endif
                @endforeach
            @endif
        @endif
    </div>
</div>
