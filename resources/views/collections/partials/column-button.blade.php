{{-- Column sheet: what a button does (EntryButton). --}}
@use('App\Models\CollectionProperty')
@use('App\Support\Collections\EntryButton')
@php
    $button = EntryButton::config($property);
    $settable = $properties->filter(fn ($column) => EntryButton::canSet($column));
    $buttonField = 'min-w-0 rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
@endphp
<div class="space-y-4" wire:key="button-{{ $property->id }}">
    <label class="block text-sm text-gray-600 dark:text-gray-400">{{ __('On the button') }}
        <input type="text" maxlength="40" autocomplete="off" value="{{ $button['label'] }}" wire:change="setButton({{ $property->id }}, 'label', $event.target.value)" class="{{ $buttonField }} mt-1 block w-full">
    </label>
    <div class="space-y-2">
        <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('What happens') }}</p>
        @foreach ($button['steps'] as $at => $step)
            @php
                $column = $settable->firstWhere('id', $step['property']);
                $moving = $column ? EntryButton::moving($column) : [];
            @endphp
            @continue($column === null)
            <div wire:key="step-{{ $at }}-{{ $step['property'] }}-{{ $step['value'] }}" class="flex flex-wrap items-center gap-2" x-data="{ steps: @js($button['steps']) }">
                <span class="min-w-0 truncate text-sm text-gray-700 dark:text-gray-200">{{ $column->name }} →</span>
                @php $save = "steps[{$at}].value = \$event.target.value; \$wire.setButton({$property->id}, 'steps', steps)"; @endphp
                @if ($column->hasOptions() || $column->type === CollectionProperty::TYPE_PERSON || $column->type === CollectionProperty::TYPE_CHECKBOX || $column->type === CollectionProperty::TYPE_RATING || $column->type === CollectionProperty::TYPE_DATE)
                    <select x-on:change="{{ $save }}" aria-label="{{ $column->name }}" class="{{ $buttonField }} flex-1">
                        <option value="">{{ $column->type === CollectionProperty::TYPE_CHECKBOX ? __('not ticked') : __('— empty —') }}</option>
                        @foreach ($moving as $value => $label)<option value="{{ $value }}" @selected($step['value'] === (string) $value)>{{ $label }}</option>@endforeach
                        @if ($column->type === CollectionProperty::TYPE_DATE && $step['value'] !== '' && ! array_key_exists($step['value'], $moving))<option value="{{ $step['value'] }}" selected>{{ $step['value'] }}</option>@endif
                        @if ($column->hasOptions())
                            @foreach ($column->selectOptions() as $option)<option value="{{ $option['id'] }}" @selected($step['value'] === $option['id'])>{{ $option['name'] }}</option>@endforeach
                        @elseif ($column->type === CollectionProperty::TYPE_PERSON)
                            @foreach ($members as $member)<option value="{{ $member->id }}" @selected($step['value'] === (string) $member->id)>{{ $member->name }}</option>@endforeach
                        @elseif ($column->type === CollectionProperty::TYPE_RATING)
                            @foreach ([5, 4, 3, 2, 1] as $stars)<option value="{{ $stars }}" @selected($step['value'] === (string) $stars)>{{ str_repeat('★', $stars) }}</option>@endforeach
                        @endif
                    </select>
                @else
                    <input type="text" value="{{ $step['value'] }}" x-on:change="{{ $save }}" placeholder="{{ $moving === [] ? __('empty') : __('e.g. 5, or +1 to count up') }}" aria-label="{{ $column->name }}" autocomplete="off" class="{{ $buttonField }} flex-1">
                @endif
                <button type="button" x-on:click="steps.splice({{ $at }}, 1); $wire.setButton({{ $property->id }}, 'steps', steps)" class="p-2 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Remove') }}: {{ $column->name }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
            </div>
        @endforeach
        @if (count($button['steps']) < EntryButton::MOST_STEPS && $settable->isNotEmpty())
            <select wire:key="add-step-{{ count($button['steps']) }}" x-data="{ steps: @js($button['steps']), first: @js($settable->mapWithKeys(fn ($column) => [$column->id => (string) (array_key_first(EntryButton::moving($column)) ?? '')])) }" x-on:change="if ($event.target.value) { steps.push({ property: Number($event.target.value), value: first[$event.target.value] }); $wire.setButton({{ $property->id }}, 'steps', steps); }" aria-label="{{ __('Change a field …') }}" class="{{ $buttonField }} w-full">
                <option value="">＋ {{ __('Change a field …') }}</option>
                @foreach ($settable as $column)<option value="{{ $column->id }}">{{ $column->name }}</option>@endforeach
            </select>
        @endif
        @if ($settable->isEmpty())<p class="text-sm text-amber-700 dark:text-amber-300">{{ __('Add another column first, for example a date or a choice.') }}</p>@endif
    </div>
    <label class="block text-sm text-gray-600 dark:text-gray-400">{{ __('Also add this task') }}
        <input type="text" maxlength="200" autocomplete="off" value="{{ $button['task'] }}" wire:change="setButton({{ $property->id }}, 'task', $event.target.value)" placeholder="{{ __('e.g. Check {Title} in 7 days') }}" class="{{ $buttonField }} mt-1 block w-full">
    </label>
    <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
        <input type="checkbox" @checked($button['confirm']) wire:change="setButton({{ $property->id }}, 'confirm', $event.target.checked)" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900"> {{ __('Ask before') }}
    </label>
</div>
