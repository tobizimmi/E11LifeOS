@props(['property', 'source', 'fieldClass' => '', 'id' => null])

{{--
    Input for the date of a column, as exact as the column wants it: a year, month and year, a day,
    or a day with a time. $source is JavaScript for the value (resources/js/app.js, e11DateValue);
    every change sends "date-value" with the new one.
--}}
@use('App\Support\Collections\PropertyFormat')
@php $precision = PropertyFormat::precision($property); $timed = PropertyFormat::hasTime($property); @endphp

<div x-data="e11DateValue({{ $source }}, @js($timed))" {{ $attributes->class('flex items-center gap-1.5') }}>
    @if ($precision === 'day')
        <input @if ($id) id="{{ $id }}" @endif type="date" aria-label="{{ $property->name }}" :value="day" x-on:change="setDay($event.target.value)" class="{{ $fieldClass }}" />
        @if ($timed)
            <input type="time" aria-label="{{ __(':name, time', ['name' => $property->name]) }}" :value="clock" x-on:change="setClock($event.target.value)" class="{{ $fieldClass }} !w-28 shrink-0" />
        @endif
    @else
        @if ($precision === 'month')
            <select @if ($id) id="{{ $id }}" @endif aria-label="{{ __(':name, month', ['name' => $property->name]) }}" x-on:change="setMonth($event.target.value)" class="{{ $fieldClass }}">
                <option value="">—</option>
                @for ($month = 1; $month <= 12; $month++)
                    <option value="{{ sprintf('%02d', $month) }}" :selected="month === '{{ sprintf('%02d', $month) }}'">{{ \Illuminate\Support\Carbon::create(2026, $month, 1)->translatedFormat('F') }}</option>
                @endfor
            </select>
        @endif
        <input @if ($id && $precision === 'year') id="{{ $id }}" @endif type="number" min="1000" max="9999" step="1" inputmode="numeric" placeholder="{{ __('Year') }}" aria-label="{{ __(':name, year', ['name' => $property->name]) }}" :value="year" x-on:change="setYear($event.target.value)" class="{{ $fieldClass }} !w-24 shrink-0" />
    @endif
</div>
