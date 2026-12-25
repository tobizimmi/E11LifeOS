@php
    $euro = fn ($value) => number_format((float) $value, 0, ',', '.').' €';
    $titles = ['rent' => 'Exposé zur Vermietung', 'sale' => 'Exposé zum Verkauf', 'bank' => 'Exposé für die Bank'];
    $texts = ['location' => 'Lage', 'description' => $unit ? 'Die Wohnung' : 'Das Objekt', 'equipment' => 'Ausstattung', 'plan' => 'Vorhaben', 'other' => 'Sonstiges'];
    $energy = $in['energy_type'] !== '' ? $in['energy_type'] : null;
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>{{ $in['headline'] ?: $realEstate->name }}</title>
    <style>
        @include('real-estate.pdf.styles')
        h1 { font-size: 20pt; line-height: 1.2; }
        .cover { width: 100%; max-height: 105mm; }
        .facts td { width: 25%; padding: 5pt 6pt 5pt 0; vertical-align: top; }
        .facts strong { display: block; font-size: 11.5pt; }
        .photos td { width: 50%; padding: 0 5pt 8pt 0; vertical-align: top; }
        .photos img { width: 100%; max-height: 62mm; }
        .keep { page-break-inside: avoid; }
    </style>
</head>
<body>
    <p class="muted small">{{ $titles[$purpose] }} · {{ now()->format('d.m.Y') }}</p>
    <h1>{{ $in['headline'] ?: $realEstate->name }}</h1>
    <p class="muted">{{ implode(', ', array_filter([$in['show_address'] ? $realEstate->address() : trim($realEstate->postal_code.' '.$realEstate->city), $unit?->name])) }}</p>
    @if ($cover)<p><img class="cover" src="{{ $cover }}" alt=""></p>@endif

    @if ($facts !== [])
        <table class="facts keep">
            @foreach (array_chunk($facts, 4, true) as $row)
                <tr>@foreach ($row as $label => $value)<td><span class="muted small">{{ $label }}</span><strong>{{ $value }}</strong></td>@endforeach @for ($empty = count($row); $empty < 4; $empty++)<td></td>@endfor</tr>
            @endforeach
        </table>
    @endif

    @foreach ($texts as $key => $title)
        @continue($in[$key] === '' || ($key === 'plan' && $purpose !== 'bank'))
        <h2>{{ $title }}</h2>
        <p>{!! nl2br(e($in[$key])) !!}</p>
    @endforeach

    @if ($money)
        <h2>Zahlen</h2>
        @foreach ($money as $title => $rows)
            @continue($rows === [])
            <table class="grid keep" style="margin-bottom: 8pt;">
                <tr><th colspan="2">{{ $title }}</th></tr>
                @foreach ($rows as $label => $amount)<tr @class(['total' => $loop->last && count($rows) > 1 && $title !== 'Finanzierung'])><td>{{ $label }}</td><td class="num">{{ $euro($amount) }}</td></tr>@endforeach
            </table>
        @endforeach
        <p class="small muted">Der Marktwert und die monatlichen Zahlen sind eigene Schätzungen, kein Gutachten.</p>
    @endif

    @if ($energy)
        <div class="keep">
            <h2>Energie</h2>
            @if ($energy === 'exempt')
                <p>Ein Energieausweis ist für dieses Gebäude nicht nötig.</p>
            @else
                <p>{{ $energy === 'demand' ? 'Bedarfsausweis' : 'Verbrauchsausweis' }}@if ($in['energy_value'] !== null) · {{ number_format($in['energy_value'], 1, ',', '.') }} kWh/(m²·a)@endif @if ($in['energy_class'] !== '') · Klasse {{ $in['energy_class'] }}@endif @if ($in['energy_carrier'] !== '') · Energieträger: {{ $in['energy_carrier'] }}@endif @if ($realEstate->construction_year) · Baujahr {{ $realEstate->construction_year }}@endif</p>
            @endif
        </div>
    @endif

    @if ($pairs !== [])
        <h2>Vorher und nachher</h2>
        @foreach ($pairs as $pair)
            <div class="keep">
                <p><strong>{{ $pair['title'] }}</strong></p>
                <table class="photos"><tr><td>@if ($pair['before'])<img src="{{ $pair['before'] }}" alt="">@endif</td><td>@if ($pair['after'])<img src="{{ $pair['after'] }}" alt="">@endif</td></tr></table>
            </div>
        @endforeach
    @endif

    @if ($photos !== [])
        <h2 @if (count($photos) > 2) style="page-break-before: always;" @endif>Bilder</h2>
        <table class="photos">
            @foreach (array_chunk($photos, 2) as $row)
                <tr class="keep">@foreach ($row as $photo)<td><img src="{{ $photo['uri'] }}" alt="">@if ($photo['caption'])<br><span class="small muted">{{ $photo['caption'] }}</span>@endif</td>@endforeach @if (count($row) < 2)<td></td>@endif</tr>
            @endforeach
        </table>
    @endif

    @if ($in['contact_name'] || $in['contact_phone'] || $in['contact_email'])
        <div class="keep">
            <h2>Kontakt</h2>
            <p>{{ implode(' · ', array_filter([$in['contact_name'], $in['contact_phone'], $in['contact_email']])) }}</p>
        </div>
    @endif
    @if ($purpose !== 'bank')<p class="small muted">Alle Angaben nach bestem Wissen, ohne Gewähr. Es gilt, was im Vertrag steht.</p>@endif
</body>
</html>
