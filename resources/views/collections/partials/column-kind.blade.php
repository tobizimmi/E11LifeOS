{{-- Column sheet: what only this kind of column needs – reminder, formula, rollup (variables from collections/partials/column). --}}
@if ($property->type === \App\Models\CollectionProperty::TYPE_DATE && $property->system_key === null)
    <label class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
        🔔 {{ __('E-mail reminder') }}
        <select wire:change="setPropertyReminder({{ $property->id }}, $event.target.value)" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1.5 text-sm">
            <option value="" @selected($property->remindDays() === null)>{{ __('none') }}</option>
            @foreach ([0, 1, 3, 7, 14, 30, 60, 90] as $days)
                <option value="{{ $days }}" @selected($property->remindDays() === $days)>{{ $days === 0 ? __('on the day') : trans_choice(':count day before|:count days before', $days) }}</option>
            @endforeach
        </select>
    </label>
    @if ($property->remindDays() !== null)
        <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
            <input type="checkbox" wire:click="togglePropertyTask({{ $property->id }})" @checked($property->createsTask()) class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">
            ✅ {{ __('Also create a task') }}
        </label>
    @endif
@endif
@if ($property->type === \App\Models\CollectionProperty::TYPE_FORMULA)
    @php
        $numericColumns = $properties
            ->filter(fn ($p) => in_array($p->type, [\App\Models\CollectionProperty::TYPE_NUMBER, \App\Models\CollectionProperty::TYPE_RATING, \App\Models\CollectionProperty::TYPE_PROGRESS], true))
            ->pluck('name');
    @endphp
    <div class="flex flex-col gap-1">
        <label class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
            ƒ {{ __('Formula') }}
            <input type="text" value="{{ $property->formulaExpression() }}" wire:change="setPropertyFormula({{ $property->id }}, $event.target.value)" placeholder="{{ __('e.g. {Price} * {Quantity}') }}" aria-label="{{ __('Formula') }}" class="min-w-[14rem] flex-1 rounded-md border-gray-300 py-1.5 font-mono text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('Use + − × ÷ and ( ). Reference columns in braces:') }}
            @if ($numericColumns->isNotEmpty())
                <span class="font-mono">{{ $numericColumns->map(fn ($n) => '{'.$n.'}')->implode(' ') }}</span>
            @else
                {{ __('(add number, rating or progress columns first)') }}
            @endif
        </p>
    </div>
@endif
@if ($property->type === \App\Models\CollectionProperty::TYPE_ROLLUP)
    @php
        $relationColumns = $properties->where('type', \App\Models\CollectionProperty::TYPE_RELATION);
        $rollup = $property->rollupConfig();
    @endphp
    <div class="flex flex-col gap-1">
        @if ($relationColumns->isEmpty())
            <p class="text-xs text-amber-700 dark:text-amber-300">{{ __('Add a relation column first; a rollup aggregates linked entries.') }}</p>
        @else
            <div class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
                Σ {{ __('Rollup:') }}
                <select wire:change="setRollupOption({{ $property->id }}, 'aggregate', $event.target.value)" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1.5 text-sm">
                    @foreach (['sum' => __('Sum'), 'avg' => __('Average'), 'min' => __('Minimum'), 'max' => __('Maximum'), 'count' => __('Count')] as $value => $label)
                        <option value="{{ $value }}" @selected($rollup['aggregate'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                {{ __('via') }}
                <select wire:change="setRollupOption({{ $property->id }}, 'relation', $event.target.value)" class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 py-1.5 text-sm">
                    <option value="">{{ __('— relation —') }}</option>
                    @foreach ($relationColumns as $relation)
                        <option value="{{ $relation->id }}" @selected($rollup['relation'] === $relation->id)>{{ $relation->name }}</option>
                    @endforeach
                </select>
                @if ($rollup['aggregate'] !== 'count')
                    {{ __('of') }}
                    <input type="text" value="{{ $rollup['target'] }}" wire:change="setRollupOption({{ $property->id }}, 'target', $event.target.value)" placeholder="{{ __('target column name') }}" aria-label="{{ __('Target column') }}" class="w-36 rounded-md border-gray-300 py-1.5 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                @endif
            </div>
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Aggregates the linked entries of the chosen relation; for sum/average/min/max name a number column on those entries.') }}</p>
        @endif
    </div>
@endif
@if ($property->type === \App\Models\CollectionProperty::TYPE_RELATION && $property->system_key === null)
    <label class="block text-sm text-gray-600 dark:text-gray-400">
        {{ __('What can be linked?') }}
        <select wire:change="setRelationTarget({{ $property->id }}, $event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
            @foreach (\App\Support\LinkTargets::relationTargets(auth()->user(), $collection->household_id) as $value => $label)
                <option value="{{ $value }}" @selected((string) data_get($property->options, 'target', '') === (string) $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
@endif
@if ($property->type === \App\Models\CollectionProperty::TYPE_LOOKUP)
    @php
        $relationColumns = $properties->where('type', \App\Models\CollectionProperty::TYPE_RELATION);
        $chosenRelation = $relationColumns->firstWhere('id', (int) data_get($property->options, 'relation'));
    @endphp
    @if ($relationColumns->isEmpty())
        <p class="text-sm text-amber-700 dark:text-amber-300">{{ __('First add a column of the kind “Relation”. Then a value of what is linked can stand here.') }}</p>
    @else
        <div class="space-y-3">
            <label class="block text-sm text-gray-600 dark:text-gray-400">{{ __('From which relation?') }}
                <select wire:change="setLookup({{ $property->id }}, 'relation', $event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                    <option value="">{{ __('Please choose') }}</option>
                    @foreach ($relationColumns as $relation)<option value="{{ $relation->id }}" @selected($chosenRelation?->id === $relation->id)>{{ $relation->name }}</option>@endforeach
                </select>
            </label>
            @if ($chosenRelation)
                <label class="block text-sm text-gray-600 dark:text-gray-400" wire:key="lookup-field-{{ $chosenRelation->id }}">{{ __('Which value?') }}
                    <select wire:change="setLookup({{ $property->id }}, 'field', $event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        <option value="">{{ __('Please choose') }}</option>
                        @foreach (\App\Support\Collections\LookupResolver::choices($chosenRelation, auth()->user(), $collection->household_id) as $heading => $fields)
                            <optgroup label="{{ $heading }}">
                                @foreach ($fields as $field => $name)<option value="{{ $field }}" @selected(data_get($property->options, 'field') === $field)>{{ $name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
            @endif
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('The value is read from what is linked and changed only there.') }}</p>
        </div>
    @endif
@endif
