@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $day = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d.m.Y') : '–';
    $number = fn ($value, $decimals = 2) => $value === null ? '–' : number_format((float) $value, $decimals, ',', '.');
    $total = $data['total'];
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Unterlagen für die Bank</title>
    <style>@include('real-estate.pdf.styles') table.grid td, table.grid th { font-size: 8pt; padding: 3.5pt 3pt; } tr { page-break-inside: avoid; }</style>
</head>
<body>
    <h1>Meine Immobilien</h1>
    <p class="muted">{{ $user->name }} · Stand {{ now()->format('d.m.Y') }}</p>

    <table class="grid">
        <tr><td>Wert aller Immobilien</td><td class="num">{{ $euro($total['value']) }}</td><td>Kaltmiete im Monat</td><td class="num">{{ $euro($total['rent']) }}</td></tr>
        <tr><td>Restschuld</td><td class="num">{{ $euro($total['debt']) }}</td><td>Eigene laufende Kosten im Monat</td><td class="num">{{ $euro($total['costs']) }}</td></tr>
        <tr><td>Wert minus Schulden</td><td class="num"><strong>{{ $euro($total['value'] - $total['debt']) }}</strong></td><td>Kreditraten im Monat</td><td class="num">{{ $euro($total['instalments']) }}</td></tr>
        <tr><td>Beleihung</td><td class="num">{{ $total['value'] > 0 ? $number($total['debt'] / $total['value'] * 100, 1).' %' : '–' }}</td><td>Bleibt im Monat, vor Steuern</td><td class="num"><strong>{{ $euro($total['left']) }}</strong></td></tr>
    </table>

    <h2>Objekte</h2>
    @foreach ($data['rows'] as $row)
        <table class="grid" style="margin-bottom: 8pt;">
            <tr><th colspan="4">{{ $row['name'] }}@if ($row['address']) · {{ $row['address'] }}@endif</th></tr>
            <tr><td>Nutzung</td><td class="num">{{ $row['usage'] }}</td><td>Baujahr / Wohnfläche</td><td class="num">{{ $row['construction_year'] ?: '–' }} / {{ $row['area'] > 0 ? $number($row['area'], 0).' m²' : '–' }}</td></tr>
            <tr><td>Gekauft am</td><td class="num">{{ $day($row['bought_on']) }}</td><td>Kaufpreis</td><td class="num">{{ $euro($row['price']) }}</td></tr>
            <tr><td>{{ $row['estimated'] ? 'Geschätzter Wert' : 'Wert (Kaufpreis)' }}</td><td class="num">{{ $euro($row['value']) }}</td><td>Restschuld / Beleihung</td><td class="num">{{ $euro($row['debt']) }} / {{ $row['loan_to_value'] === null ? '–' : $number($row['loan_to_value'], 1).' %' }}</td></tr>
            <tr><td>Kaltmiete im Monat</td><td class="num">{{ $euro($row['rent']) }}</td><td>Kosten + Raten im Monat</td><td class="num">{{ $euro($row['costs'] + $row['instalments']) }}</td></tr>
        </table>
    @endforeach

    @if ($data['loans'] !== [])
        <h2>Darlehen</h2>
        <table class="grid">
            <thead><tr><th>Objekt</th><th>Bank</th><th class="num">Betrag</th><th class="num">Restschuld</th><th class="num">Zins</th><th class="num">Fest bis</th><th class="num">Rate</th></tr></thead>
            @foreach ($data['loans'] as $loan)<tr><td>{{ $loan['estate'] }}</td><td>{{ $loan['lender'] }}</td><td class="num">{{ $euro($loan['amount']) }}</td><td class="num">{{ $euro($loan['balance']) }}</td><td class="num">{{ $number($loan['rate']) }} %</td><td class="num">{{ $day($loan['fixed_until']) }}</td><td class="num">{{ $euro($loan['instalment']) }}</td></tr>@endforeach
        </table>
    @endif

    @if ($data['rents'] !== [])
        <h2>Mietliste</h2>
        <table class="grid">
            <thead><tr><th>Objekt</th><th>Wohnung</th><th>{{ $names ? 'Mieter' : 'Stand' }}</th><th class="num">Fläche</th><th class="num">Kaltmiete</th><th class="num">je m²</th><th class="num">Seit</th></tr></thead>
            @foreach ($data['rents'] as $rent)<tr><td>{{ $rent['estate'] }}</td><td>{{ $rent['unit'] }}</td><td>{{ ! $rent['let'] ? 'frei' : ($rent['tenant'] ?? 'vermietet') }}</td><td class="num">{{ $rent['area'] ? $number($rent['area'], 0).' m²' : '–' }}</td><td class="num">{{ $euro($rent['rent']) }}</td><td class="num">{{ $rent['per_area'] ? $number($rent['per_area']).' €' : '–' }}</td><td class="num">{{ $day($rent['since']) }}</td></tr>@endforeach
        </table>
    @endif

    @if ($data['worth'])
        <h2>Vermögen und Schulden</h2>
        <table class="grid">
            @foreach ($data['worth']['groups'] as $group)
                <tr><td>{{ $group['label'] }}</td><td class="num">{{ $group['liability'] ? '−' : '' }}{{ $euro($group['total']) }}</td></tr>
            @endforeach
            <tr class="total"><td>Reinvermögen</td><td class="num">{{ $euro($data['worth']['net']) }}</td></tr>
        </table>
    @endif
    <p class="small muted" style="margin-top: 8pt;">Werte ohne Gutachten sind eigene Schätzungen. Mieten und Kosten nach heutigem Stand.</p>
</body>
</html>
