@php
    $landlord = $realEstate->landlordNames() ?: '______________________________';
    $owners = $realEstate->owners;
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Mietvertrag {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    <p class="notice">Entwurf aus {{ config('app.name') }} – bitte vor der Unterschrift prüfen und bei Bedarf anpassen. Keine Rechtsberatung.</p>

    <h1>Mietvertrag über Wohnraum</h1>

    <p>Zwischen</p>
    <div class="box">
        @forelse ($owners as $owner)
            <strong>{{ $owner->name }}</strong>@if ($owner->address ?: $realEstate->landlord_address), {{ $owner->address ?: $realEstate->landlord_address }}@endif<br>
        @empty
            <strong>{{ $landlord }}</strong>@if ($realEstate->landlord_address), {{ $realEstate->landlord_address }}@endif<br>
        @endforelse
        <span class="muted small">– Vermieter –</span>
    </div>
    <p>und</p>
    <div class="box">
        <strong>{{ $tenant->name }}</strong>@if ($tenant->previous_address), bisher wohnhaft {{ $tenant->previous_address }}@endif<br>
        <span class="muted small">– Mieter –</span>
    </div>
    <p>wird folgender Mietvertrag geschlossen:</p>

    @foreach ($texts['clauses'] as $clause)
        <h2>§ {{ $loop->iteration }} {{ $clause['title'] }}</h2>
        {!! \App\Support\RealEstate\LeaseTexts::html($clause['body'], $tenant) !!}
    @endforeach

    @if ($texts['annexes'] !== [])
        <h2>Anlagen</h2>
        <p>Diese Anlagen gehören zum Vertrag: {{ collect($texts['annexes'])->map(fn (array $annex, int $index) => ($index + 1).'. '.$annex['title'])->implode(', ') }}.</p>
    @endif

    <table class="signature">
        <tr>
            <td><div class="line">Ort, Datum · Vermieter ({{ $landlord }})</div></td>
            <td><div class="line">Ort, Datum · Mieter ({{ $tenant->name }})</div></td>
        </tr>
    </table>

    @foreach ($texts['annexes'] as $annex)
        <div style="page-break-before: always;">
            <p class="small muted">Anlage {{ $loop->iteration }} zum Mietvertrag mit {{ $tenant->name }}</p>
            <h1>{{ $annex['title'] }}</h1>
            {!! \App\Support\RealEstate\LeaseTexts::html($annex['body'], $tenant) !!}
        </div>
    @endforeach
</body>
</html>
