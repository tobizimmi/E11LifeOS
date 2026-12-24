@php
    $euro = fn (float $value, int $decimals = 2) => number_format($value, $decimals, ',', '.').' €';
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>{{ __('Overview for ELSTER') }}</title>
    <style>
        @page { margin: 15mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #1f2937; line-height: 1.35; }
        h1 { font-size: 16pt; margin: 0 0 2pt; } h2 { font-size: 10.5pt; margin: 12pt 0 3pt; color: #4338ca; border-bottom: 1px solid #c7d2fe; padding-bottom: 2pt; page-break-after: avoid; }
        .muted { color: #6b7280; font-size: 7.5pt; } table { width: 100%; border-collapse: collapse; } td, th { padding: 2.5pt 3pt; border-bottom: 1px solid #f3f4f6; text-align: left; vertical-align: top; }
        th { font-size: 7pt; color: #6b7280; font-weight: normal; } .num { text-align: right; white-space: nowrap; } .strong td { font-weight: bold; border-top: 1px solid #9ca3af; }
    </style>
</head>
<body>
    <h1>{{ __('Income tax return :year', ['year' => $return->year]) }}</h1>
    <div class="muted">{{ trim($return->personal('first').' '.$return->personal('name')) }} · {{ __('Tax number') }}: {{ $return->personal('tax_number') ?: '–' }} · {{ __('Tax ID') }}: {{ $return->personal('tax_id') ?: '–' }} · {{ now()->format('d.m.Y') }}</div>
    @foreach ($sections as $key => $section)
        @continue(! $fields->has($key))
        @foreach ($fields[$key]->groupBy('group', true) as $group => $rows)
            <h2>{{ $section['form'] }} – {{ $section['title'] }}{{ $group !== '' ? ' ('.$group.')' : '' }}</h2>
            <table>
                <tr><th style="width: 9%">{{ __('Line') }}</th><th style="width: 9%">{{ __('Field code') }}</th><th>{{ __('Entry') }}</th><th style="width: 27%">{{ __('Source') }}</th><th class="num" style="width: 16%">{{ __('Amount in €') }}</th></tr>
                @foreach ($rows as $field)
                    <tr><td>{{ $field['line'] ?: '–' }}</td><td>{{ $field['code'] ?: '–' }}</td><td>{{ $field['label'] }}</td><td class="muted">{{ $field['own'] ? __('own entry') : $field['source'] }}</td><td class="num">{{ in_array($field['type'], ['days', 'km'], true) ? number_format($field['value'], 0, ',', '.').' '.($field['type'] === 'km' ? 'km' : __('days')) : $euro($field['value']) }}</td></tr>
                @endforeach
            </table>
        @endforeach
    @endforeach
    <h2>{{ __('Calculation') }}</h2>
    <table>
        @foreach ($result['rows'] as $row)@continue(abs($row['amount']) < 0.5)<tr><td>{{ $row['label'] }}</td><td class="num">{{ $euro($row['amount']) }}</td></tr>@endforeach
        <tr class="strong"><td>{{ __('Taxable income') }}</td><td class="num">{{ $euro($result['taxable']) }}</td></tr>
        <tr><td>{{ __('Income tax, surcharge and church tax') }}</td><td class="num">{{ $euro(array_sum($result['due'])) }}</td></tr>
        <tr><td>{{ __('Already paid') }}</td><td class="num">{{ $euro(array_sum($result['paid'])) }}</td></tr>
        <tr class="strong"><td>{{ $result['refund'] >= 0 ? __('Estimated refund') : __('Estimated back payment') }}</td><td class="num">{{ $euro(abs($result['refund'])) }}</td></tr>
    </table>
    @if ($data->notes !== [])<h2>{{ __('Please check') }}</h2>@foreach ($data->notes as $note)<p>{{ $note }}</p>@endforeach @endif
    <p class="muted" style="margin-top: 12pt">{{ __('Lines and codes of the 2025 forms. Estimate from your own data, no tax advice; the notice of the tax office decides.') }}</p>
</body>
</html>
