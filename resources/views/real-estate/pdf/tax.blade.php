@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d.m.Y') : '–';
    $groups = ['income' => 'Einnahmen', 'costs' => 'Werbungskosten', 'reduction' => 'Verbilligte Vermietung', 'info' => 'Zuschüsse'];
    $lines = collect($page['lines']);
    $rental = $page['rental'];
    $invoices = collect($page['invoices'])->filter(fn ($row) => str_starts_with((string) $row['paid_on'], (string) $page['year']) && $row['treatment'] !== 'none');
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Ausfüllhilfe Anlage V {{ $page['year'] }} – {{ $realEstate->name }}</title>
    <style>@include('real-estate.pdf.styles')
        td.line { width: 34pt; white-space: nowrap; color: #374151; }
        td.code { width: 28pt; color: #6b7280; }
    </style>
</head>
<body>
    <h1>Anlage V {{ $page['year'] }}</h1>
    <p class="muted">Ausfüllhilfe für {{ $realEstate->name }}{{ $realEstate->address() ? ', '.$realEstate->address() : '' }}. Zeilen und Kennzahlen des Vordrucks {{ \App\Support\RealEstate\AnlageV::FORM_YEAR }}; andere Jahre können leicht abweichen.</p>

    @if ($page['details'] !== [])
        <h2>Angaben zum Objekt</h2>
        <table class="grid">
            @foreach ($page['details'] as $row)
                <tr><td class="line">Z. {{ $row['line'] }}</td><td>{{ $row['label'] }}</td><td class="num" style="white-space: normal;">{{ $row['value'] }}</td></tr>
            @endforeach
        </table>
    @endif

    @foreach ($groups as $key => $title)
        @if ($lines->where('group', $key)->isNotEmpty())
            <h2>{{ $title }}</h2>
            <table class="grid">
                @foreach ($lines->where('group', $key) as $row)
                    <tr>
                        <td class="line">Z. {{ $row['line'] }}</td><td class="code">{{ $row['code'] }}</td>
                        <td>{{ $row['label'] }}@if ($row['hint'])<br><span class="small muted">{{ $row['hint'] }}</span>@endif</td>
                        <td class="num">{{ $euro($row['value']) }}</td>
                    </tr>
                @endforeach
                @if ($key === 'income')
                    <tr class="total"><td class="line">Z. 32</td><td></td><td>Summe der Einnahmen</td><td class="num">{{ $euro($rental['rent'] + $rental['other_income']) }}</td></tr>
                @elseif ($key === 'costs')
                    <tr class="total"><td class="line">Z. 83</td><td></td><td>Summe der Werbungskosten</td><td class="num">{{ $euro($rental['expenses']) }}</td></tr>
                @endif
            </table>
        @endif
    @endforeach

    <table class="grid" style="margin-top: 8pt;">
        <tr class="total"><td class="line">Z. 85</td><td>{{ $rental['result'] < 0 ? 'Verlust' : 'Überschuss' }}</td><td class="num">{{ $euro($rental['result']) }}</td></tr>
        @foreach ($page['owners'] as $owner)
            <tr><td class="line"></td><td>Anteil {{ $owner['name'] }} ({{ number_format($owner['share'], 2, ',', '.') }} %)</td><td class="num">{{ $euro($owner['result']) }}</td></tr>
        @endforeach
    </table>
    @if (count($page['owners']) > 1)
        <p class="small muted">Mehrere Eigentümer, die nicht zusammen veranlagt werden, brauchen eine gesonderte und einheitliche Feststellung.</p>
    @endif

    @if ($page['assets'] !== [])
        <h2>Bewegliche Wirtschaftsgüter (Zeile 42 bis 45)</h2>
        <table class="grid">
            <tr><th>Bezeichnung</th><th>Angeschafft</th><th class="num">Kosten</th><th class="num">Jahre</th><th class="num">AfA {{ $page['year'] }}</th><th class="num">Restwert</th></tr>
            @foreach ($page['assets'] as $asset)
                <tr><td>{{ $asset['label'] }}</td><td>{{ $date($asset['bought_on']) }}</td><td class="num">{{ $euro($asset['cost']) }}</td><td class="num">{{ $asset['life'] }}</td><td class="num">{{ $euro($asset['amount']) }}</td><td class="num">{{ $euro($asset['left']) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if ($invoices->isNotEmpty())
        <h2>Bezahlte Rechnungen {{ $page['year'] }}</h2>
        <table class="grid">
            <tr><th>Bezahlt</th><th>Rechnung</th><th>Behandlung</th><th class="num">Betrag</th></tr>
            @foreach ($invoices->sortBy('paid_on') as $row)
                <tr><td>{{ $date($row['paid_on']) }}</td><td>{{ $row['vendor'] }}@if ($row['notes'] && $row['notes'] !== $row['vendor'])<br><span class="small muted">{{ $row['notes'] }}</span>@endif</td><td>{{ $row['treatment_label'] }}{{ $row['spread_years'] ? ', auf '.$row['spread_years'].' Jahre verteilt' : '' }}</td><td class="num">{{ $euro($row['amount']) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if ($page['sale'] && str_starts_with($page['sale']['sold_on'], (string) $page['year']))
        <h2>Verkauf (Anlage SO)</h2>
        <table class="grid">
            <tr><td>Verkaufspreis</td><td class="num">{{ $euro($page['sale']['price']) }}</td></tr>
            <tr><td>Kosten des Verkaufs</td><td class="num">– {{ $euro($page['sale']['costs']) }}</td></tr>
            <tr><td>Anschaffungskosten mit Nebenkosten</td><td class="num">– {{ $euro($page['sale']['purchase']) }}</td></tr>
            <tr><td>Nachträgliche Kosten</td><td class="num">– {{ $euro($page['sale']['additions']) }}</td></tr>
            <tr><td>Abgezogene Abschreibung</td><td class="num">{{ $euro($page['sale']['depreciation']) }}</td></tr>
            <tr class="total"><td>Gewinn{{ $page['sale']['tax_free'] ? ' (steuerfrei)' : '' }}</td><td class="num">{{ $euro($page['sale']['gain']) }}</td></tr>
        </table>
        @if ($page['sale']['reason'])<p class="small muted">{{ $page['sale']['reason'] }}</p>@endif
    @endif

    @if ($page['warnings'] !== [])
        <h2>Bitte prüfen</h2>
        @foreach ($page['warnings'] as $warning)<p>– {{ $warning }}</p>@endforeach
    @endif

    <p class="small muted" style="margin-top: 12pt;">Berechnet aus den Einträgen in E11LifeOS am {{ now()->format('d.m.Y') }}. Keine Steuerberatung – bitte vor der Abgabe prüfen.</p>
</body>
</html>
