@props(['value', 'unit' => false])

{{-- With "unit" the unit at the end of the label moves into the field (x-text-input unit="€"). --}}
<label {{ $attributes->merge(['class' => 'block font-medium text-sm text-gray-700 dark:text-gray-300']) }}>
    @if ($unit && isset($value)){!! \App\Support\Unit::label((string) $value) !!}@else{{ $value ?? $slot }}@endif
</label>
