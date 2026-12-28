{{-- One filter. Expects: $index, $row, $match (how it goes together with the one before), $groupId. --}}
<div wire:key="filter-{{ $index }}" class="flex flex-wrap items-center gap-2 text-sm">
    <span class="w-10 text-xs text-gray-500 dark:text-gray-400">{{ $loop->first ? ($groupId === '' ? __('Where') : '') : ($match === 'any' ? __('or') : __('and')) }}</span>
    <select wire:change="setFilterProperty({{ $index }}, $event.target.value)" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm" aria-label="{{ __('Property') }}">
        <option value="title" @selected($row['property'] === null)>{{ $collection->titleName() }}</option>
        @foreach ($properties as $property)
            <option value="{{ $property->id }}" @selected($row['property']?->id === $property->id)>{{ $property->name }}</option>
        @endforeach
    </select>
    <select wire:model.live="filters.{{ $index }}.operator" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm" aria-label="{{ __('Condition') }}">
        @foreach ($row['operators'] as $operator => $operatorLabel)
            <option value="{{ $operator }}">{{ $operatorLabel }}</option>
        @endforeach
    </select>
    @if (\App\Support\EntryFilters::needsValue($row['filter']['operator'] ?? ''))
        @if ($row['property'] && $row['property']->hasOptions())
            <select wire:model.live="filters.{{ $index }}.value" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm" aria-label="{{ __('Value') }}">
                <option value="">—</option>
                @foreach ($row['property']->selectOptions() as $option)
                    <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                @endforeach
            </select>
        @elseif ($row['property']?->type === \App\Models\CollectionProperty::TYPE_RELATION)
            <select wire:model.live="filters.{{ $index }}.value" class="min-w-0 max-w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm sm:max-w-xs" aria-label="{{ __('Value') }}">
                <option value="">—</option>
                @foreach ($relationChoices[$row['property']->id] ?? [] as $key => $choiceName)
                    <option value="{{ $key }}">{{ $choiceName }}</option>
                @endforeach
            </select>
        @elseif ($row['property'] && in_array($row['property']->type, [\App\Models\CollectionProperty::TYPE_PERSON, \App\Models\CollectionProperty::TYPE_CREATED_BY], true))
            <select wire:model.live="filters.{{ $index }}.value" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm" aria-label="{{ __('Value') }}">
                <option value="">—</option>
                @foreach ($members as $member)
                    <option value="{{ $member->id }}">{{ $member->name }}</option>
                @endforeach
            </select>
        @else
            <input
                type="{{ in_array(($row['property'] ?? $titleColumn)->type, [\App\Models\CollectionProperty::TYPE_DATE, \App\Models\CollectionProperty::TYPE_CREATED_AT, \App\Models\CollectionProperty::TYPE_UPDATED_AT], true) ? 'date' : (($row['property'] ?? $titleColumn)->type === \App\Models\CollectionProperty::TYPE_NUMBER ? 'number' : 'text') }}"
                wire:model.live.debounce.400ms="filters.{{ $index }}.value"
                class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1 text-sm"
                aria-label="{{ __('Value') }}"
            />
        @endif
    @endif
    <button type="button" wire:click="removeFilter({{ $index }})" class="text-gray-500 dark:text-gray-400 hover:text-red-600" aria-label="{{ __('Remove filter') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
</div>
