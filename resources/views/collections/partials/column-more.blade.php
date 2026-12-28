{{-- Column sheet, second level: summary, required, default, hint (variables from collections/partials/column). --}}
@if ($property->type === \App\Models\CollectionProperty::TYPE_NUMBER)
    <label class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
        Σ {{ __('Summary under the table') }}
        <select wire:change="setPropertySummary({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1.5 text-sm">
            @foreach (['sum' => __('Sum'), 'avg' => __('Average'), 'min' => __('Minimum'), 'max' => __('Maximum'), 'count' => __('Count')] as $value => $label)
                <option value="{{ $value }}" @selected($property->summaryFunction() === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
@endif
@if ($property->type !== \App\Models\CollectionProperty::TYPE_RELATION)
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-600 dark:text-gray-400">
        <label class="flex items-center gap-1.5">
            <input type="checkbox" @checked($property->required) wire:change="setPropertyRequired({{ $property->id }}, $event.target.checked)" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
            {{ __('Required field') }}
        </label>
        <label class="flex items-center gap-1.5">
            {{ __('Default') }}
            @switch($property->type)
                @case(\App\Models\CollectionProperty::TYPE_DATE)
                    <select wire:change="setPropertyDefault({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">{{ __('none') }}</option>
                        @foreach (['today' => __('today'), 'today+7' => __('in 1 week'), 'today+14' => __('in 2 weeks'), 'today+30' => __('in 30 days'), 'today+365' => __('in 1 year')] as $defaultKey => $defaultLabel)
                            <option value="{{ $defaultKey }}" @selected($property->default_value === $defaultKey)>{{ $defaultLabel }}</option>
                        @endforeach
                    </select>
                    @break
                @case(\App\Models\CollectionProperty::TYPE_SELECT)
                    <select wire:change="setPropertyDefault({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">{{ __('none') }}</option>
                        @foreach ($property->selectOptions() as $option)
                            <option value="{{ $option['id'] }}" @selected($property->default_value === $option['id'])>{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    @break
                @case(\App\Models\CollectionProperty::TYPE_MULTI_SELECT)
                    <select wire:change="setPropertyDefault({{ $property->id }}, $event.target.value ? [$event.target.value] : null)" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">{{ __('none') }}</option>
                        @foreach ($property->selectOptions() as $option)
                            <option value="{{ $option['id'] }}" @selected(in_array($option['id'], (array) $property->default_value, true))>{{ $option['name'] }}</option>
                        @endforeach
                    </select>
                    @break
                @case(\App\Models\CollectionProperty::TYPE_PERSON)
                    <select wire:change="setPropertyDefault({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">{{ __('none') }}</option>
                        <option value="me" @selected($property->default_value === 'me')>{{ __('the person creating it') }}</option>
                        @foreach ($members as $member)
                            <option value="{{ $member->id }}" @selected($property->default_value === $member->id)>{{ $member->name }}</option>
                        @endforeach
                    </select>
                    @break
                @case(\App\Models\CollectionProperty::TYPE_CHECKBOX)
                    <select wire:change="setPropertyDefault({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">{{ __('not ticked') }}</option>
                        <option value="1" @selected($property->default_value === true)>{{ __('ticked') }}</option>
                    </select>
                    @break
                @default
                    <input type="{{ $property->type === \App\Models\CollectionProperty::TYPE_NUMBER ? 'number' : 'text' }}" step="any" value="{{ is_scalar($property->default_value) ? $property->default_value : '' }}" wire:change="setPropertyDefault({{ $property->id }}, $event.target.value)" class="w-36 rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" aria-label="{{ __('Default') }}">
            @endswitch
        </label>
        <input type="text" value="{{ $property->help }}" wire:change="setPropertyHelp({{ $property->id }}, $event.target.value)" placeholder="{{ __('Hint below the field (optional)') }}" aria-label="{{ __('Hint below the field') }}" class="min-w-[12rem] flex-1 rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
    </div>
@endif
