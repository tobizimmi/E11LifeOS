{{-- What stands below a column and how it is rounded, in the settings of the column. Expects: $property, $call ("setPropertySummary(12, "). --}}
@use('App\Support\Collections\ColumnSummary')
@php
    $rounding = ColumnSummary::rounding($property);
    [$roundMode, $roundStep] = explode(':', $rounding ?? ':0');
    $selectClass = 'rounded-lg border-gray-300 py-1.5 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
@endphp
<label class="flex items-center gap-2">{{ __('Below the column') }}
    <select wire:change="{{ $call }}$event.target.value)" class="{{ $selectClass }}">
        @foreach (ColumnSummary::choices($property) as $choice => $choiceLabel)
            <option value="{{ $choice }}" @selected(ColumnSummary::current($property) === $choice)>{{ $choiceLabel }}</option>
        @endforeach
    </select>
</label>
@if (ColumnSummary::canRound($property) && in_array(ColumnSummary::current($property), ['sum', 'avg', 'median', 'min', 'max'], true))
    <div class="flex flex-wrap items-center gap-2" wire:key="rounding-{{ $rounding }}">
        <select wire:change="{{ $call }}$event.target.value === '' ? 'round:' : 'round:' + $event.target.value + ':{{ $roundStep }}')" aria-label="{{ __('Rounding') }}" class="{{ $selectClass }}">
            <option value="">{{ __('Exactly') }}</option>
            @foreach (ColumnSummary::roundingModes() as $mode => $modeLabel)
                <option value="{{ $mode }}" @selected($roundMode === $mode)>{{ $modeLabel }}</option>
            @endforeach
        </select>
        @if ($rounding !== null)
            <select wire:change="{{ $call }}'round:{{ $roundMode }}:' + $event.target.value)" aria-label="{{ __('Rounded to') }}" class="{{ $selectClass }}">
                @foreach (ColumnSummary::roundingSteps() as $step => $stepLabel)
                    <option value="{{ $step }}" @selected((int) $roundStep === $step)>{{ $stepLabel }}</option>
                @endforeach
            </select>
        @endif
    </div>
@endif
