{{-- Attributes of a field for the first column. Expects: $type. A number stays a text field, so "1.234,5" can be typed. --}}
type="{{ ['date' => 'date', 'email' => 'email', 'phone' => 'tel'][$type] ?? 'text' }}" @if (in_array($type, ['number', 'url'], true)) inputmode="{{ $type === 'number' ? 'decimal' : 'url' }}" @endif
