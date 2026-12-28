{{-- Changing several entries at once: stays at the bottom while ticking (variables from collections/show). --}}
@use('App\Models\CollectionProperty')
@php
    $bulkColumn = $bulkProperty !== '' ? $properties->firstWhere('id', (int) $bulkProperty) : null;
    $bulkField = 'min-w-0 rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
@endphp
<div class="sticky bottom-20 z-30 mx-auto max-w-4xl px-4 lg:bottom-6" wire:key="bulk-bar">
    <div class="flex flex-wrap items-center gap-2 rounded-2xl bg-white p-3 shadow-xl ring-1 ring-gray-200 dark:bg-gray-800 dark:ring-gray-700" role="toolbar" aria-label="{{ __('Change chosen entries') }}">
        <span class="px-1 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ trans_choice(':count chosen|:count chosen', count($selected)) }}</span>
        @if ($selected === [])
            <span class="flex-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Tick the entries in the table.') }}</span>
        @else
            <select wire:model.live="bulkProperty" class="{{ $bulkField }}" aria-label="{{ __('Change a field') }}">
                <option value="">{{ __('Change a field …') }}</option>
                @foreach ($properties as $property)
                    @if (! $property->isComputed() && ! $property->isFiles() && $property->type !== CollectionProperty::TYPE_RELATION)
                        <option value="{{ $property->id }}">{{ $property->name }}</option>
                    @endif
                @endforeach
            </select>
            @if ($bulkColumn)
                @if ($bulkColumn->hasOptions() || in_array($bulkColumn->type, [CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_RATING], true))
                    <select wire:model="bulkValue" wire:key="bulk-value-{{ $bulkColumn->id }}" class="{{ $bulkField }}" aria-label="{{ __('New value') }}">
                        <option value="">{{ $bulkColumn->type === CollectionProperty::TYPE_CHECKBOX ? __('not ticked') : __('— empty —') }}</option>
                        @if ($bulkColumn->hasOptions())
                            @foreach ($bulkColumn->selectOptions() as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach
                        @elseif ($bulkColumn->type === CollectionProperty::TYPE_PERSON)
                            @foreach ($members as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach
                        @elseif ($bulkColumn->type === CollectionProperty::TYPE_RATING)
                            @foreach ([5, 4, 3, 2, 1] as $stars)<option value="{{ $stars }}">{{ str_repeat('★', $stars) }}</option>@endforeach
                        @else
                            <option value="1">{{ __('ticked') }}</option>
                        @endif
                    </select>
                @else
                    <input type="{{ match ($bulkColumn->type) { CollectionProperty::TYPE_DATE => 'date', CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_PROGRESS => 'number', default => 'text' } }}" step="any" wire:model="bulkValue" wire:key="bulk-value-{{ $bulkColumn->id }}" class="{{ $bulkField }}" aria-label="{{ __('New value') }}" />
                @endif
                <x-primary-button type="button" wire:click="applyBulk">{{ __('Apply') }}</x-primary-button>
            @endif
            <span class="flex-1"></span>
            @if (count($selected) > 1 && count($selected) <= \App\Support\Collections\EntryCompare::MOST_ENTRIES)
                <a href="{{ route('collections.compare', ['collection' => $collection, 'mode' => 'entries', 'ids' => implode(',', $selected)]) }}" wire:navigate class="rounded-lg px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-gray-100 dark:text-indigo-300 dark:hover:bg-gray-700">⇄ {{ __('Compare') }}</a>
            @endif
            <x-secondary-button type="button" wire:click="duplicateSelected" title="{{ __('Duplicate') }}" aria-label="{{ __('Duplicate') }}"><x-icon name="document-duplicate" class="h-5 w-5" /></x-secondary-button>
            <x-danger-button type="button" wire:click="deleteSelected" wire:confirm="{{ trans_choice('Delete :count entry? Files are gone for good.|Delete :count entries? Files are gone for good.', count($selected)) }}">{{ __('Delete') }}</x-danger-button>
        @endif
        <button type="button" wire:click="toggleSelecting" class="rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Close') }}</button>
        <x-input-error :messages="$errors->get('bulkValue')" class="w-full" />
    </div>
</div>
