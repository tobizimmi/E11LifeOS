@php
    $flat = ($tenant->unit ? $tenant->unit.', ' : '').($realEstate->address() ?: $realEstate->name);
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Bestätigung der Kündigung – {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    @include('real-estate.pdf.letter-head')
    <h1>{{ $tenant->notice_by === 'agreement' ? 'Ende des Mietverhältnisses' : 'Bestätigung Ihrer Kündigung' }}</h1>
    <p>Sehr geehrte Damen und Herren,</p>
    @if ($tenant->notice_by === 'agreement')
        <p>wir haben vereinbart, dass das Mietverhältnis über die Wohnung {{ $flat }} am <strong>{{ $tenant->move_out_on->format('d.m.Y') }}</strong> endet.</p>
    @else
        <p>Ihre Kündigung der Wohnung {{ $flat }} habe ich am {{ $tenant->notice_received_on->format('d.m.Y') }} erhalten. Das Mietverhältnis endet damit am <strong>{{ $tenant->move_out_on->format('d.m.Y') }}</strong>.</p>
    @endif
    <p>Für die Übergabe vereinbaren wir bitte rechtzeitig einen Termin. Dabei halten wir den Zustand der Wohnung, die Zählerstände und die Schlüssel in einem Protokoll fest.</p>
    <p>Bitte nennen Sie mir bis dahin Ihre neue Anschrift und die Bankverbindung für die Kaution. Über die Kaution und die Betriebskosten rechne ich nach dem Auszug ab.</p>
    <p>Mit freundlichen Grüßen</p>
    <table class="signature"><tr><td><div class="line">{{ $realEstate->landlordNames() ?: 'Vermieter' }}</div></td><td></td></tr></table>
</body>
</html>
