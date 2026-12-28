{{-- Filters, on their own and in groups: "open and (due today or important)" (variables from collections/show). --}}
@php
    $loose = array_filter($filterRows, fn ($row) => ($row['filter']['group'] ?? '') === '');
    $grouped = collect($filterRows)->reject(fn ($row) => ($row['filter']['group'] ?? '') === '')->groupBy(fn ($row) => $row['filter']['group'], preserveKeys: true);
    $matchField = 'rounded-md border-gray-300 py-0.5 text-xs dark:border-gray-700 dark:bg-gray-900';
@endphp
<div class="space-y-2 rounded-lg bg-white p-3 shadow-xs dark:bg-gray-800" aria-label="{{ __('Filter') }}">
    @if (count($loose) + $grouped->count() > 1)
        <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
            <span>{{ __('Match') }}</span>
            <select wire:model.live="filterMatch" class="{{ $matchField }}" aria-label="{{ __('Match all or any filter') }}">
                <option value="all">{{ __('all filters (AND)') }}</option>
                <option value="any">{{ __('any filter (OR)') }}</option>
            </select>
        </div>
    @endif
    @foreach ($loose as $index => $row)
        @include('collections.partials.filter-row', ['match' => $filterMatch, 'groupId' => ''])
    @endforeach
    @foreach ($grouped as $groupId => $groupRows)
        @php $groupMatch = $filterGroups[$groupId] ?? 'any'; @endphp
        <div wire:key="filter-group-{{ $groupId }}" class="space-y-2 rounded-xl bg-gray-50 p-3 ring-1 ring-gray-200 dark:bg-gray-900/40 dark:ring-gray-700">
            <div class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                @if ($loose !== [] || ! $loop->first)<span>{{ $filterMatch === 'any' ? __('or') : __('and') }}</span>@endif
                <select wire:change="$set('filterGroups.{{ $groupId }}', $event.target.value)" class="{{ $matchField }}" aria-label="{{ __('How this group is read') }}">
                    <option value="any" @selected($groupMatch === 'any')>{{ __('one of these') }}</option>
                    <option value="all" @selected($groupMatch === 'all')>{{ __('all of these') }}</option>
                </select>
            </div>
            @foreach ($groupRows as $index => $row)
                @include('collections.partials.filter-row', ['match' => $groupMatch, 'groupId' => $groupId])
            @endforeach
            <button type="button" wire:click="addFilter('{{ $groupId }}')" class="text-sm text-indigo-600 underline dark:text-indigo-400">+ {{ __('Filter in this group') }}</button>
        </div>
    @endforeach
    <div class="flex flex-wrap gap-4">
        <button type="button" wire:click="addFilter" class="text-sm text-indigo-600 underline dark:text-indigo-400">+ {{ __('Add filter') }}</button>
        <button type="button" wire:click="addFilterGroup" class="text-sm text-indigo-600 underline dark:text-indigo-400">+ {{ __('Add a group') }}</button>
    </div>
</div>
