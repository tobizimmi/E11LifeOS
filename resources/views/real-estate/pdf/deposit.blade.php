@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $flat = ($tenant->unit ? $tenant->unit.', ' : '').($realEstate->address() ?: $realEstate->name);
    $payout = $settlement->payout();
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Abrechnung der Kaution – {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    @include('real-estate.pdf.letter-head', ['date' => $settlement->settled_on, 'newAddress' => true])
    <h1>Abrechnung der Kaution</h1>
    <p>Sehr geehrte Damen und Herren,</p>
    <p>für die Wohnung {{ $flat }}{{ $tenant->move_out_on ? ', Mietende am '.$tenant->move_out_on->format('d.m.Y').',' : '' }} rechne ich die Kaution wie folgt ab:</p>
    <table class="grid" style="margin: 8pt 0;">
        <tr><td>Geleistete Kaution</td><td class="num">{{ $euro($settlement->deposit) }}</td></tr>
        @if ($settlement->interest > 0)<tr><td>Zinsen</td><td class="num">{{ $euro($settlement->interest) }}</td></tr>@endif
        @foreach ($settlement->deductions ?? [] as $row)
            <tr><td>{{ $row['label'] }}</td><td class="num">– {{ $euro($row['amount']) }}</td></tr>
        @endforeach
        @if ($settlement->retained > 0)<tr><td>Vorläufig einbehalten für die noch offene Betriebskostenabrechnung</td><td class="num">– {{ $euro($settlement->retained) }}</td></tr>@endif
        <tr class="total"><td>{{ $payout >= 0 ? 'Auszahlung an Sie' : 'Noch von Ihnen zu zahlen' }}</td><td class="num">{{ $euro(abs($payout)) }}</td></tr>
    </table>
    @if ($payout > 0)
        <p>{{ $settlement->paid_out_on ? 'Der Betrag wurde am '.$settlement->paid_out_on->format('d.m.Y').' überwiesen.' : 'Bitte nennen Sie mir Ihre aktuelle Bankverbindung, damit ich den Betrag überweisen kann.' }}</p>
    @elseif ($payout < 0)
        <p>Bitte überweisen Sie den Betrag innerhalb von 14 Tagen{{ $realEstate->landlord_iban ? ' auf das Konto IBAN '.trim(chunk_split($realEstate->landlord_iban, 4, ' ')) : '' }}.</p>
    @endif
    @if ($settlement->retained > 0)
        <p>Den einbehaltenen Betrag rechne ich mit der Betriebskostenabrechnung ab.</p>
    @endif
    @if ($settlement->notes)<p style="white-space: pre-line;">{{ $settlement->notes }}</p>@endif
    <p>Mit freundlichen Grüßen</p>
    <table class="signature"><tr><td><div class="line">{{ $realEstate->landlordNames() ?: 'Vermieter' }}</div></td><td></td></tr></table>
</body>
</html>
