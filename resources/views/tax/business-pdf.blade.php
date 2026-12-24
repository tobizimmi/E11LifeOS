@php
    $euro = fn (float $value) => number_format($value, 2, ',', '.').' €';
    $lines = \App\Support\Business\BookkeepingCategories::euerLines();
    $report = $business['report'];
    $profile = $business['profile'];
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>{{ __('Business declaration') }}</title>
    <style>
        @page { margin: 16mm 15mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; line-height: 1.4; }
        h1 { font-size: 16pt; margin: 0 0 2pt; } h2 { font-size: 11pt; margin: 14pt 0 4pt; color: #4338ca; border-bottom: 1px solid #c7d2fe; padding-bottom: 2pt; }
        .muted { color: #6b7280; font-size: 8pt; } table { width: 100%; border-collapse: collapse; } td { padding: 3pt; border-bottom: 1px solid #f3f4f6; } .num { text-align: right; white-space: nowrap; } .strong td { font-weight: bold; border-top: 1px solid #9ca3af; }
    </style>
</head>
<body>
    <h1>{{ $business['separate'] ? __('Business declaration :year', ['year' => $return->year]) : __('Anlage EÜR :year', ['year' => $return->year]) }}</h1>
    <div class="muted">{{ $profile->company_name }} · {{ $profile->owner_name }} · {{ trim($profile->street.', '.$profile->postal_code.' '.$profile->city, ', ') }} · {{ __('Tax number') }}: {{ $profile->tax_number ?: '–' }}<br>{{ \App\Support\Tax\BusinessTax::forms()[$profile->legal_form]['label'] ?? '' }} · {{ $profile->small_business ? __('Small business rule (§ 19 UStG)') : __('subject to VAT') }}</div>
    @foreach (['income' => [__('Business income'), 'incomeTotal'], 'expense' => [__('Business expenses'), 'expenseTotal']] as $kind => [$heading, $total])
        <h2>{{ $heading }}</h2>
        <table>
            @foreach ($lines as $key => $line)@continue($line['section'] !== $kind || abs($report['lines'][$key]) < 0.005)<tr><td>{{ $line['label'] }}</td><td class="num">{{ $euro($report['lines'][$key]) }}</td></tr>@endforeach
            <tr class="strong"><td>{{ __('Total') }}</td><td class="num">{{ $euro($report[$total]) }}</td></tr>
        </table>
    @endforeach
    <table style="margin-top: 8pt"><tr class="strong"><td>{{ $report['profit'] >= 0 ? __('Profit') : __('Loss') }}</td><td class="num">{{ $euro($report['profit']) }}</td></tr>
        @if ($profile->legal_form === 'partnership')<tr><td>{{ __('Your share (:share %)', ['share' => number_format((float) $profile->partner_share, 2, ',', '.')]) }}</td><td class="num">{{ $euro($business['personal_profit']) }}</td></tr>@endif
        @if ($report['nonDeductible'] > 0)<tr><td class="muted">{{ __('Not deductible (30 % of business meals)') }}</td><td class="num muted">{{ $euro($report['nonDeductible']) }}</td></tr>@endif
    </table>
    @unless ($profile->small_business)
        <h2>{{ __('VAT for the year') }}</h2>
        <table><tr><td>{{ __('Revenue, net') }}</td><td class="num">{{ $euro($business['vat']['revenue']) }}</td></tr><tr><td>{{ __('VAT on it') }}</td><td class="num">{{ $euro($business['vat']['tax']) }}</td></tr><tr><td>{{ __('Input VAT') }}</td><td class="num">{{ $euro($business['vat']['input']) }}</td></tr><tr class="strong"><td>{{ __('VAT due for the year') }}</td><td class="num">{{ $euro($business['vat']['due']) }}</td></tr></table>
    @endunless
    @if ($profile->legal_form !== 'freelance')
        <h2>{{ __('Trade tax (estimate)') }}</h2>
        <table><tr><td>{{ $profile->legal_form === 'company' ? __('Base amount (3.5 % of the profit)') : __('Base amount (3.5 % above 24,500 €)') }}</td><td class="num">{{ $euro($business['trade_tax']['base']) }}</td></tr><tr class="strong"><td>{{ __('Trade tax at a multiplier of :rate %', ['rate' => $profile->trade_tax_multiplier]) }}</td><td class="num">{{ $euro($business['trade_tax']['tax']) }}</td></tr></table>
    @endif
    @if ($profile->legal_form === 'company')
        <h2>{{ __('Corporation tax (estimate)') }}</h2>
        <table><tr><td>{{ __('Corporation tax') }}</td><td class="num">{{ $euro($business['corporation_tax']) }}</td></tr><tr><td>{{ __('Solidarity surcharge') }}</td><td class="num">{{ $euro($business['soli']) }}</td></tr></table>
    @endif
    <h2>{{ __('Declarations to hand in') }}</h2>
    @foreach ($business['documents'] as $document)<p><strong>{{ $document['name'] }}</strong> – {{ $document['text'] }}</p>@endforeach
    <p class="muted" style="margin-top: 12pt">{{ __('Template for ELSTER – business declarations can only be sent electronically. No tax advice.') }}</p>
</body>
</html>
