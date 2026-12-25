@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $address = trim(implode(', ', array_filter([$realEstate->street, trim($realEstate->postal_code.' '.$realEstate->city)])));
    $groups = [
        'service' => 'Haushaltsnahe Dienstleistungen (§ 35a Abs. 2 EStG)',
        'craftsman' => 'Handwerkerleistungen (§ 35a Abs. 3 EStG)',
    ];
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Bescheinigung § 35a EStG {{ $statement->year }} – {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    <p class="small muted">{{ $realEstate->landlordNames() }}@if ($realEstate->landlord_address) · {{ $realEstate->landlord_address }}@endif</p>
    <p style="margin: 18pt 0;">{{ $tenant->name }}<br>{{ $tenant->unit ? $tenant->unit.', ' : '' }}{{ $address ?: $realEstate->name }}</p>
    <p style="text-align: right;">{{ today()->format('d.m.Y') }}</p>

    <h1>Bescheinigung für die Steuererklärung</h1>
    <p>Anlage zur Betriebskostenabrechnung {{ $statement->year }} ({{ $statement->period_start->format('d.m.Y') }} – {{ $statement->period_end->format('d.m.Y') }}): Aufwendungen im Sinne des § 35a EStG für {{ $address ?: $realEstate->name }}{{ $tenant->unit ? ', '.$tenant->unit : '' }}.</p>

    @foreach ($groups as $kind => $title)
        @php($lines = array_filter($row['labor_lines'], fn ($line) => $line['kind'] === $kind))
        @if ($lines !== [])
            <h2>{{ $title }}</h2>
            <table class="grid">
                <thead><tr><th>Leistung</th><th class="num">Arbeitskosten gesamt</th><th class="num">Ihr Anteil</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr><td>{{ $line['label'] }}</td><td class="num">{{ $euro($line['total']) }}</td><td class="num">{{ $euro($line['amount']) }}</td></tr>
                    @endforeach
                    <tr class="total"><td colspan="2">Summe Ihres Anteils</td><td class="num">{{ $euro($row['labor'][$kind]) }}</td></tr>
                </tbody>
            </table>
        @endif
    @endforeach

    <p style="margin-top: 12pt;">Enthalten sind nur Arbeits-, Maschinen- und Fahrtkosten einschließlich Umsatzsteuer, keine Materialkosten. Die Anteile sind nach demselben Schlüssel verteilt wie die Kosten in der Abrechnung. Für die Leistungen liegen Rechnungen vor; sie wurden unbar bezahlt.</p>
    <p class="small muted">Über die Steuerermäßigung entscheidet das Finanzamt.</p>

    <table class="signature"><tr><td><div class="line">Ort, Datum</div></td><td><div class="line">Unterschrift {{ $realEstate->landlordNames() }}</div></td></tr></table>
</body>
</html>
