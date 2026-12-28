{{-- One column: name first, then how it looks, then what it does. Opened from the table head, "Fields" and the settings (variables from collections/show). --}}
@use('App\Models\CollectionProperty')
@use('App\Support\Collections\PropertyConversion')
@use('App\Support\Collections\PropertyFormat')
@use('App\Support\Symbols')

@php
    $columnProperty = ctype_digit($column) ? $properties->firstWhere('id', (int) $column) : null;
    $sectionTitle = 'mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100';
    $choice = 'flex w-full items-center gap-2 rounded-lg px-3 py-2 text-start text-sm ring-1';
    $chosen = 'bg-indigo-50 text-indigo-800 ring-indigo-500 dark:bg-indigo-900/40 dark:text-indigo-100';
    $free = 'text-gray-700 ring-gray-200 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700';
    $quick = 'rounded-lg px-3 py-2 text-sm text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 disabled:opacity-40 dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-gray-700';
@endphp

@if ($column === 'new')
    <x-sheet close="closeColumn" :label="__('New column')" size="md" wire:key="column-new">
        <x-slot:header><strong class="text-gray-900 dark:text-gray-100">{{ __('New column') }}</strong></x-slot:header>
        <form id="column-form" wire:submit="addProperty" class="space-y-5">
            <div>
                <x-input-label for="newPropertyName" :value="__('Name')" />
                <x-text-input wire:model="newPropertyName" id="newPropertyName" class="mt-1 block w-full" maxlength="100" autocomplete="off" placeholder="{{ __('e.g. Priority') }}" x-init="$nextTick(() => $el.focus())" />
                <x-input-error :messages="$errors->get('newPropertyName')" class="mt-1" />
            </div>
            <fieldset>
                <legend class="{{ $sectionTitle }}">{{ __('What goes in here?') }}</legend>
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($propertyTypes as $type => $typeLabel)
                        <label class="cursor-pointer">
                            <input type="radio" name="newPropertyType" value="{{ $type }}" wire:model="newPropertyType" class="peer sr-only" />
                            <span class="{{ $choice }} {{ $free }} h-full peer-checked:bg-indigo-50 peer-checked:text-indigo-800 peer-checked:ring-indigo-500 peer-focus-visible:ring-2 dark:peer-checked:bg-indigo-900/40 dark:peer-checked:text-indigo-100">
                                <span class="w-5 shrink-0 text-center">{!! Symbols::html($typeIcons[$type] ?? '') !!}</span>{{ $typeLabel }}
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </form>
        <x-slot:footer>
            <x-primary-button type="submit" form="column-form">{{ __('Add column') }}</x-primary-button>
            <button type="button" x-on:click="close()" class="ms-auto rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
        </x-slot:footer>
    </x-sheet>
@elseif ($column === 'title')
    <x-sheet close="closeColumn" :label="__('Edit column')" size="md" wire:key="column-title">
        <x-slot:header><strong class="text-gray-900 dark:text-gray-100">{{ __('Edit column') }}</strong></x-slot:header>
        <div class="space-y-5">
            <div>
                <x-input-label for="column-name" :value="__('Name')" />
                <x-text-input id="column-name" class="mt-1 block w-full" maxlength="100" autocomplete="off" value="{{ $collection->titleName() }}" wire:change="renameTitleColumn($event.target.value)" x-on:keydown.enter="$el.blur()" />
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('The first column names the entry and always stays in front.') }}</p>
            </div>
            @if ($collection->system_key === null)
                <fieldset>
                    <legend class="{{ $sectionTitle }}">{{ __('What goes in here?') }}</legend>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (\App\Support\Collections\TitleColumn::choices() as $type => $typeLabel)
                            <button type="button" wire:key="title-type-{{ $type }}" wire:click="setTitleType('{{ $type }}')" aria-pressed="{{ $titleColumn->type === $type ? 'true' : 'false' }}" class="{{ $choice }} {{ $titleColumn->type === $type ? $chosen : $free }}">
                                <span aria-hidden="true">{!! Symbols::html($typeIcons[$type] ?? '') !!}</span>{{ $typeLabel }}
                            </button>
                        @endforeach
                    </div>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Entries that do not fit keep their text. Nothing is deleted.') }}</p>
                </fieldset>
                @if ($titleColumn->type !== 'text')
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-700 dark:text-gray-300">@include('collections.partials.column-summary', ['property' => $titleColumn, 'call' => 'setTitleSummary('])</div>
                @endif
            @endif
            @if ($currentView === 'table')
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="sortColumn('title', 'asc')" class="{{ $quick }}">↑ {{ in_array($titleColumn->type, ['number', 'date'], true) ? __('Ascending') : __('Sort A to Z') }}</button>
                    <button type="button" wire:click="sortColumn('title', 'desc')" class="{{ $quick }}">↓ {{ in_array($titleColumn->type, ['number', 'date'], true) ? __('Descending') : __('Sort Z to A') }}</button>
                </div>
            @endif
        </div>
        <x-slot:footer><x-primary-button type="button" x-on:click="close()">{{ __('Close') }}</x-primary-button></x-slot:footer>
    </x-sheet>
@elseif ($columnProperty)
    @php
        $property = $columnProperty;
        $targets = PropertyConversion::targets($property);
        $isNumeric = in_array($property->type, [CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP], true);
        $isHidden = in_array($property->id, array_map('intval', $hiddenProperties), true);
        $numberFormat = PropertyFormat::numberFormat($property);
        $dateFormat = PropertyFormat::dateFormat($property);
    @endphp
    <x-sheet close="closeColumn" :label="__('Edit column')" size="md" wire:key="column-{{ $property->id }}">
        <x-slot:header>
            <span class="text-gray-500 dark:text-gray-400">{!! Symbols::html($typeIcons[$property->type] ?? '') !!}</span>
            <strong class="truncate text-gray-900 dark:text-gray-100">{{ __('Edit column') }}</strong>
        </x-slot:header>

        <div class="space-y-6">
            <div>
                <x-input-label for="column-name" :value="__('Name')" />
                <x-text-input id="column-name" class="mt-1 block w-full" maxlength="100" autocomplete="off" value="{{ $property->name }}" wire:change="renameProperty({{ $property->id }}, $event.target.value)" x-on:keydown.enter="$el.blur()" />
            </div>

            <div>
                <x-input-label for="column-type" :value="__('Kind')" />
                @if ($targets === [])
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $propertyTypes[$property->type] ?? $property->type }}@if ($property->isSystem()) · {{ __('built-in, cannot be changed') }}@endif</p>
                @else
                    <select id="column-type" wire:key="type-{{ $property->id }}-{{ $property->type }}-{{ $typeChange['type'] ?? '' }}" wire:change="changePropertyType({{ $property->id }}, $event.target.value)" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        @foreach ($propertyTypes as $type => $typeLabel)
                            @if ($type === $property->type || in_array($type, $targets, true))
                                <option value="{{ $type }}" @selected($type === ($typeChange['type'] ?? $property->type))>{{ $typeLabel }}</option>
                            @endif
                        @endforeach
                    </select>
                @endif
                @if ($typeChange)
                    <div role="alert" class="mt-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">
                        <p>{{ trans_choice(':count value does not fit “:type” and would be removed.|:count values do not fit “:type” and would be removed.', $typeChange['lost'], ['type' => $propertyTypes[$typeChange['type']] ?? '']) }}</p>
                        <p class="mt-1 text-xs opacity-80">{{ __('For example: :values', ['values' => implode(' · ', $typeChange['examples'])]) }}</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <x-danger-button type="button" wire:click="changePropertyType({{ $property->id }}, '{{ $typeChange['type'] }}', true)">{{ __('Change anyway') }}</x-danger-button>
                            <x-secondary-button type="button" wire:click="keepPropertyType">{{ __('Leave as it is') }}</x-secondary-button>
                        </div>
                    </div>
                @endif
            </div>

            @includeWhen($property->type === CollectionProperty::TYPE_FORMULA, 'collections.partials.column-formula')

            @if ($isNumeric)
                <section>
                    <h3 class="{{ $sectionTitle }}">{{ __('Show as') }}</h3>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (PropertyFormat::numberChoices() as $formatChoice)
                            <button type="button" wire:key="format-{{ $formatChoice['key'] }}" wire:click="setPropertyFormat({{ $property->id }}, 'format', '{{ $formatChoice['key'] }}')" aria-pressed="{{ $numberFormat === $formatChoice['key'] ? 'true' : 'false' }}" class="{{ $choice }} {{ $numberFormat === $formatChoice['key'] ? $chosen : $free }}">
                                <span class="min-w-0"><span class="block font-medium">{{ $formatChoice['label'] }}</span><span class="block text-xs opacity-70 tabular-nums">{{ $formatChoice['example'] }}</span></span>
                            </button>
                        @endforeach
                    </div>
                    <div class="mt-3 flex flex-wrap items-end gap-3">
                        @if ($numberFormat === 'unit')
                            <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Unit') }}
                                <x-text-input class="mt-1 block !w-32" maxlength="12" placeholder="{{ __('e.g. kg, km, hrs') }}" value="{{ PropertyFormat::unit($property) }}" wire:change="setPropertyFormat({{ $property->id }}, 'unit', $event.target.value)" />
                            </label>
                        @endif
                        <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('Decimal places') }}
                            <select wire:change="setPropertyFormat({{ $property->id }}, 'decimals', $event.target.value)" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="" @selected(PropertyFormat::decimals($property) === null)>{{ __('Automatic') }}</option>
                                @foreach ([0, 1, 2, 3] as $decimals)
                                    <option value="{{ $decimals }}" @selected(PropertyFormat::decimals($property) === $decimals)>{{ $decimals }}</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="pb-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Looks like this: :example', ['example' => PropertyFormat::number($property, 1234.5)]) }}</p>
                    </div>
                </section>
            @elseif (in_array($property->type, [CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT], true))
                <section>
                    <h3 class="{{ $sectionTitle }}">{{ __('Show as') }}</h3>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (PropertyFormat::dateChoices() as $formatChoice)
                            @continue($property->isSystem() && in_array($formatChoice['key'], ['month', 'year'], true))
                            <button type="button" wire:key="format-{{ $formatChoice['key'] }}" wire:click="setPropertyFormat({{ $property->id }}, 'date_format', '{{ $formatChoice['key'] }}')" aria-pressed="{{ $dateFormat === $formatChoice['key'] ? 'true' : 'false' }}" class="{{ $choice }} {{ $dateFormat === $formatChoice['key'] ? $chosen : $free }}">
                                <span class="min-w-0"><span class="block font-medium">{{ $formatChoice['label'] }}</span><span class="block text-xs opacity-70 tabular-nums">{{ $formatChoice['example'] }}</span></span>
                            </button>
                        @endforeach
                    </div>
                    @if (! $property->isSystem() && PropertyFormat::precision($property) === 'day')
                        <label class="mt-3 flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <input type="checkbox" @checked(PropertyFormat::hasTime($property)) wire:change="setPropertyFormat({{ $property->id }}, 'time', $event.target.checked)" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" />
                            {{ __('With time of day') }}
                        </label>
                        @if ($property->type === CollectionProperty::TYPE_DATE)
                            <label class="mt-2 flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" @checked(PropertyFormat::hasEnd($property)) wire:change="setPropertyFormat({{ $property->id }}, 'range', $event.target.checked)" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" />
                                {{ __('With an end (from – to)') }}
                            </label>
                        @endif
                    @endif
                </section>
            @elseif ($property->type === CollectionProperty::TYPE_AUTO_NUMBER)
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('In front of the number') }}
                    <x-text-input class="mt-1 block !w-40" maxlength="12" placeholder="{{ __('e.g. RE-') }}" value="{{ data_get($property->options, 'prefix', '') }}" wire:change="setPropertyFormat({{ $property->id }}, 'prefix', $event.target.value)" />
                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ __('Each entry gets its number once and keeps it. Numbers of deleted entries do not come back.') }}</span>
                </label>
            @elseif ($property->hasOptions())
                <section>
                    <h3 class="{{ $sectionTitle }}">{{ __('Options') }}</h3>
                    <ul class="space-y-1.5">
                        @foreach ($property->selectOptions() as $option)
                            <li wire:key="option-{{ $property->id }}-{{ $option['id'] }}" class="flex items-center gap-2">
                                <span class="shrink-0"><x-option-badge :option="['name' => '●'] + $option" /></span>
                                <input type="text" value="{{ $option['name'] }}" maxlength="100" aria-label="{{ __('Rename option:') }} {{ $option['name'] }}" wire:change="renameOption({{ $property->id }}, @js($option['id']), $event.target.value)" class="min-w-0 flex-1 rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                                @unless ($property->isSystem())
                                    <button type="button" wire:click="deleteOption({{ $property->id }}, @js($option['id']))" wire:confirm="{{ __('Delete this option?') }}" class="p-2 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Delete') }}: {{ $option['name'] }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                    @unless ($property->isSystem())
                        <form x-data="{ name: '' }" x-on:submit.prevent="if (name.trim()) { $wire.addOption({{ $property->id }}, name); name = '' }" class="mt-2 flex gap-2">
                            <input x-model="name" type="text" maxlength="100" placeholder="{{ __('New option') }}" aria-label="{{ __('New option') }}" class="min-w-0 flex-1 rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                            <x-secondary-button type="submit">＋ {{ __('Add') }}</x-secondary-button>
                        </form>
                    @endunless
                </section>
            @endif

            @include('collections.partials.column-kind')

            <section>
                <h3 class="{{ $sectionTitle }}">{{ __('In the table') }}</h3>
                <div class="flex flex-wrap gap-2">
                    @if ($currentView === 'table')
                        <button type="button" wire:click="sortColumn('{{ $property->id }}', 'asc')" class="{{ $quick }}">↑ {{ __('Ascending') }}</button>
                        <button type="button" wire:click="sortColumn('{{ $property->id }}', 'desc')" class="{{ $quick }}">↓ {{ __('Descending') }}</button>
                    @endif
                    <button type="button" wire:click="moveProperty({{ $property->id }}, -1)" @disabled($properties->first()->id === $property->id) class="{{ $quick }}">← {{ __('Move left') }}</button>
                    <button type="button" wire:click="moveProperty({{ $property->id }}, 1)" @disabled($properties->last()->id === $property->id) class="{{ $quick }}">{{ __('Move right') }} →</button>
                    <button type="button" wire:click="toggleHiddenProperty({{ $property->id }})" class="{{ $quick }}">👁 {{ $isHidden ? __('Show') : __('Hide') }}</button>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-gray-700 dark:text-gray-300">
                    <label class="flex items-center gap-2">{{ __('Width') }}
                        <select wire:key="width-{{ $property->width() }}" wire:change="setColumnWidth({{ $property->id }}, $event.target.value)" class="rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @foreach (['' => __('Usual'), 110 => __('Narrow'), 280 => __('Wide'), 420 => __('Very wide')] as $width => $widthLabel)
                                <option value="{{ $width }}" @selected((string) $property->width() === (string) $width)>{{ $widthLabel }}</option>
                            @endforeach
                            @if ($property->width() !== null && ! in_array($property->width(), [110, 280, 420], true))
                                <option value="{{ $property->width() }}" selected>{{ __('By hand') }}</option>
                            @endif
                        </select>
                    </label>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" @checked($property->wraps()) wire:change="setColumnWrap({{ $property->id }}, $event.target.checked)" class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" />
                        {{ __('Show long texts in full') }}
                    </label>
                    @if ($property->type !== CollectionProperty::TYPE_BUTTON)
                    @include('collections.partials.column-summary', ['call' => 'setPropertySummary('.$property->id.', '])
                    @endif
                </div>
            </section>

            @if ($property->type !== CollectionProperty::TYPE_RELATION && ! $property->isComputed() && ! $property->isFiles())
                <details class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-900/40">
                    <summary class="cursor-pointer text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('More settings') }}</summary>
                    <div class="mt-3 space-y-3">@include('collections.partials.column-more')</div>
                </details>
            @endif
        </div>

        <x-slot:footer>
            <x-primary-button type="button" x-on:click="close()">{{ __('Close') }}</x-primary-button>
            @unless ($property->isSystem())
                <button type="button" wire:click="deleteProperty({{ $property->id }})" wire:confirm="{{ __('Delete this property and its values?') }}" class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/30">{{ __('Delete column') }}</button>
            @endunless
        </x-slot:footer>
    </x-sheet>
@endif
