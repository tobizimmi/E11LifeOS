@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $percent = fn ($value) => $value === null ? '–' : number_format($value, 2, ',', '.').' %';
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Jahresbericht {{ $year }} – {{ $realEstate->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    <h1>Jahresbericht {{ $year }}</h1>
    <p class="muted">{{ $realEstate->name }}{{ $realEstate->address() ? ', '.$realEstate->address() : '' }} · Stand {{ $until->format('d.m.Y') }}</p>

    <h2>Überblick</h2>
    <table class="grid">
        <tr><td>Eingegangene Mieten</td><td class="num">{{ $euro($sums['rent']) }}</td></tr>
        <tr><td class="muted">davon Kaltmiete</td><td class="num muted">{{ $euro($cold) }}</td></tr>
        <tr><td class="muted">davon Vorauszahlungen für Nebenkosten</td><td class="num muted">{{ $euro($utilities) }}</td></tr>
        <tr><td>Laufende Kosten</td><td class="num">{{ $euro($sums['running']) }}</td></tr>
        <tr><td>Reparaturen und Wartung</td><td class="num">{{ $euro($sums['upkeep']) }}</td></tr>
        <tr><td>Kreditraten und Sondertilgung</td><td class="num">{{ $euro($sums['loan']) }}</td></tr>
        <tr class="total"><td>Übrig aus der Vermietung, vor Steuern</td><td class="num">{{ $euro($ledger['operating']) }}</td></tr>
    </table>
    @if ($sums['building'] || $sums['purchase'] || $sums['funding'])
        <table class="grid" style="margin-top: 8pt;">
            @foreach (['purchase' => 'Kauf', 'building' => 'Renovierung und Anschaffungen', 'funding' => 'Ausgezahlte Darlehen und Zuschüsse'] as $kind => $label)
                @if ($sums[$kind])<tr><td>{{ $label }}</td><td class="num">{{ $euro($sums[$kind]) }}</td></tr>@endif
            @endforeach
        </table>
    @endif

    <h2>Kennzahlen</h2>
    <table class="grid">
        <tr><td>Bruttorendite (Kaltmiete des Jahres zum Kaufpreis)</td><td class="num">{{ $percent($gross_yield) }}</td></tr>
        <tr><td>Nettorendite (Kaltmiete minus eigene Kosten zu allen Ausgaben)</td><td class="num">{{ $percent($net_yield) }}</td></tr>
        <tr><td>Restschuld am {{ $until->format('d.m.Y') }}</td><td class="num">{{ $euro($debt) }}</td></tr>
        @if ($tax)<tr><td>Ergebnis für die Anlage V (geschätzt)</td><td class="num">{{ $euro($tax['result']) }}</td></tr>@endif
    </table>

    @if ($rent && $rent['tenants'] !== [])
        <h2>Mieter</h2>
        <table class="grid">
            <thead><tr><th>Mieter</th><th>Wohnung</th><th class="num">Soll im Jahr</th><th class="num">Eingegangen</th><th class="num">Rückstand</th></tr></thead>
            @foreach ($rent['tenants'] as $row)
                <tr><td>{{ $row['tenant']->name }}</td><td>{{ $row['tenant']->unit ?: '–' }}</td><td class="num">{{ $euro($row['expected']) }}</td><td class="num">{{ $euro($row['paid']) }}</td><td class="num">{{ $euro($row['arrears']) }}</td></tr>
            @endforeach
        </table>
        @foreach (array_filter($vacancy, fn ($row) => $row['days'] > 0) as $row)<p class="small">Leerstand {{ $row['unit'] }}: {{ $row['days'] }} {{ $row['days'] === 1 ? 'Tag' : 'Tage' }}</p>@endforeach
    @endif

    <div style="page-break-inside: avoid;">
    <h2>Monat für Monat</h2>
    <table class="grid">
        <thead><tr><th>Monat</th><th class="num">Einnahmen</th><th class="num">Ausgaben</th><th class="num">Saldo</th></tr></thead>
        @foreach ($ledger['months'] as $row)
            @continue(\Illuminate\Support\Carbon::create($year, $row['month'], 1)->gt($until))
            <tr><td>{{ \Illuminate\Support\Carbon::create($year, $row['month'], 1)->translatedFormat('F') }}</td><td class="num">{{ $euro($row['income']) }}</td><td class="num">{{ $euro($row['expenses']) }}</td><td class="num">{{ $euro($row['balance']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Summe</td><td class="num">{{ $euro($ledger['income']) }}</td><td class="num">{{ $euro($ledger['expenses']) }}</td><td class="num">{{ $euro($ledger['balance']) }}</td></tr>
    </table>
    <p class="small muted" style="margin-top: 8pt;">Mieten und Rechnungen zählen am Tag der Zahlung. Laufende Kosten und Kreditraten stammen aus deinen Angaben. Kautionen sind nicht enthalten.</p>
    </div>
</body>
</html>
