{{-- The native list lies invisibly on top of what stands below a column, so one tap opens it everywhere. Expects: $property, $save. --}}
@use('App\Support\Collections\ColumnSummary')
@php
    $rounding = ColumnSummary::rounding($property);
    $step = (int) (explode(':', $rounding ?? 'up:0')[1]);
@endphp
<select wire:key="summary-{{ $property->id ?? 'title' }}-{{ ColumnSummary::current($property) }}-{{ $rounding }}" wire:change="{{ $save }}" aria-label="{{ __('Below the column :name', ['name' => $property->name]) }}" class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
    @foreach (ColumnSummary::choices($property) as $choice => $choiceLabel)
        <option value="{{ $choice }}" @selected(ColumnSummary::current($property) === $choice)>{{ $choiceLabel }}</option>
    @endforeach
    @if (ColumnSummary::canRound($property))
        <optgroup label="{{ __('Rounding') }}">
            <option value="round:">{{ $rounding === null ? '✓ ' : '' }}{{ __('Exactly') }}</option>
            @foreach (ColumnSummary::roundingModes() as $mode => $modeLabel)
                <option value="round:{{ $mode }}:{{ $step }}">{{ $rounding === $mode.':'.$step ? '✓ ' : '' }}{{ $modeLabel }}</option>
            @endforeach
        </optgroup>
    @endif
</select>
