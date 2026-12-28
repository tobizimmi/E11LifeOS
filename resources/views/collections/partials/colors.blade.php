{{-- Colours by rule: the first rule that fits colours the entry in table, list and cards (variables from collections/show). --}}
@use('App\Models\CollectionProperty')
@use('App\Support\EntryFilters')
@php
    $colorNames = ['gray' => __('Gray'), 'blue' => __('Blue'), 'green' => __('Green'), 'yellow' => __('Yellow'), 'orange' => __('Orange'), 'red' => __('Red'), 'purple' => __('Purple'), 'pink' => __('Pink')];
    $colorField = 'w-full min-w-0 rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
@endphp
<x-sheet close="closeColors" :label="__('Colour by rule')" size="md" wire:key="colors-sheet">
    <x-slot:header><strong class="text-gray-900 dark:text-gray-100">🎨 {{ __('Colour by rule') }}</strong></x-slot:header>
    <div class="space-y-4">
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Entries that match get a colour in the table, list and cards. If several rules match, the first one counts.') }}</p>
        @foreach ($colorRules as $index => $rule)
            @php $ruleProperty = $rule['property'] === 'title' ? null : $properties->firstWhere('id', (int) $rule['property']); @endphp
            <div wire:key="color-{{ $index }}-{{ $rule['property'] }}-{{ $rule['operator'] }}-{{ $rule['color'] }}" class="space-y-2 rounded-xl p-3 ring-1 ring-gray-200 dark:ring-gray-700 e11-tint-{{ $rule['color'] }}">
                <div class="grid grid-cols-2 gap-2">
                    <select wire:change="setColorRule({{ $index }}, 'property', $event.target.value)" class="{{ $colorField }}" aria-label="{{ __('Column') }}">
                        <option value="title" @selected($ruleProperty === null)>{{ $collection->titleName() }}</option>
                        @foreach ($properties as $property)
                            @if (EntryFilters::operators($property) !== [])
                                <option value="{{ $property->id }}" @selected($ruleProperty?->id === $property->id)>{{ $property->name }}</option>
                            @endif
                        @endforeach
                    </select>
                    <select wire:change="setColorRule({{ $index }}, 'operator', $event.target.value)" class="{{ $colorField }}" aria-label="{{ __('Condition') }}">
                        @foreach (EntryFilters::operators($ruleProperty ?? $titleColumn) as $operator => $operatorLabel)
                            <option value="{{ $operator }}" @selected($rule['operator'] === $operator)>{{ $operatorLabel }}</option>
                        @endforeach
                    </select>
                </div>
                @if (EntryFilters::needsValue($rule['operator']))
                    @if ($ruleProperty && ($ruleProperty->hasOptions() || in_array($ruleProperty->type, [CollectionProperty::TYPE_RELATION, CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CREATED_BY], true)))
                        <select wire:change="setColorRule({{ $index }}, 'value', $event.target.value)" class="{{ $colorField }}" aria-label="{{ __('Value') }}">
                            <option value="">—</option>
                            @foreach ($ruleProperty->hasOptions() ? collect($ruleProperty->selectOptions())->pluck('name', 'id') : ($ruleProperty->type === CollectionProperty::TYPE_RELATION ? $relationChoices[$ruleProperty->id] ?? [] : $members->pluck('name', 'id')) as $choice => $choiceName)
                                <option value="{{ $choice }}" @selected($rule['value'] === (string) $choice)>{{ $choiceName }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="{{ in_array(($ruleProperty ?? $titleColumn)->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true) ? 'date' : 'text' }}" value="{{ $rule['value'] }}" wire:change="setColorRule({{ $index }}, 'value', $event.target.value)" class="{{ $colorField }}" aria-label="{{ __('Value') }}" />
                    @endif
                @endif
                <label class="flex min-h-8 items-center gap-2 text-sm text-gray-700 dark:text-gray-200"><input type="checkbox" @checked($rule['cell']) wire:change="setColorRule({{ $index }}, 'cell', $event.target.checked ? '1' : '')" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> {{ __('Only this cell of the table') }}</label>
                <div class="flex items-center gap-2" role="group" aria-label="{{ __('Colour') }}">
                    @foreach ($colorNames as $color => $colorName)
                        <button type="button" wire:click="setColorRule({{ $index }}, 'color', '{{ $color }}')" title="{{ $colorName }}" aria-label="{{ $colorName }}" aria-pressed="{{ $rule['color'] === $color ? 'true' : 'false' }}" class="h-7 w-7 rounded-full ring-offset-2 dark:ring-offset-gray-800 {{ $rule['color'] === $color ? 'ring-2 ring-gray-900 dark:ring-white' : '' }}" style="background-color: var(--color-{{ $color }}-500)"></button>
                    @endforeach
                    <button type="button" wire:click="removeColorRule({{ $index }})" class="ms-auto p-2 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Remove') }}"><x-icon name="trash" class="h-5 w-5" /></button>
                </div>
            </div>
        @endforeach
        @if (count($colorRules) < 10)
            <x-secondary-button type="button" wire:click="addColorRule">＋ {{ __('Add a rule') }}</x-secondary-button>
        @endif
    </div>
    <x-slot:footer><x-primary-button type="button" x-on:click="close()">{{ __('Close') }}</x-primary-button></x-slot:footer>
</x-sheet>
