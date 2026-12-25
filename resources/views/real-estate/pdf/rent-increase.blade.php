@php
    $euro = fn ($value) => number_format((float) $value, 2, ',', '.').' €';
    $details = $change->details ?? [];
    $flat = ($tenant->unit ? $tenant->unit.', ' : '').($realEstate->address() ?: $realEstate->name);
    $title = match ($change->kind) {
        'comparison' => 'Mieterhöhung bis zur ortsüblichen Vergleichsmiete (§ 558 BGB)',
        'modernisation' => 'Mieterhöhung nach Modernisierung (§ '.(($details['simplified'] ?? false) ? '559c' : '559').' BGB)',
        'advance' => 'Anpassung der Vorauszahlung für die Betriebskosten (§ 560 BGB)',
        'graduated' => 'Nächste Stufe Ihrer Staffelmiete (§ 557a BGB)',
        default => 'Vereinbarung über die Miete (§ 557 BGB)',
    };
@endphp
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} – {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    @include('real-estate.pdf.letter-head', ['date' => $change->declared_on])
    <h1 style="font-size: 14pt;">{{ $title }}</h1>
    <p>Sehr geehrte Damen und Herren,</p>

    @if ($change->kind === 'comparison')
        <p>die Nettokaltmiete für die Wohnung {{ $flat }} beträgt zurzeit {{ $euro($change->old_cold_rent) }}. Ich bitte Sie, der Erhöhung bis zur ortsüblichen Vergleichsmiete auf <strong>{{ $euro($change->new_cold_rent) }}</strong> monatlich zuzustimmen.</p>
        <p>
            @switch($details['reason'] ?? null)
                @case('rent_index') Zur Begründung beziehe ich mich auf den Mietspiegel. @break
                @case('database') Zur Begründung beziehe ich mich auf die Auskunft aus einer Mietdatenbank. @break
                @case('expert') Zur Begründung beziehe ich mich auf das beigefügte Gutachten eines öffentlich bestellten und vereidigten Sachverständigen. @break
                @case('comparables') Zur Begründung nenne ich folgende vergleichbare Wohnungen: @break
                @default Begründung (§ 558a BGB):
            @endswitch
        </p>
        <p>{!! nl2br(e($details['reason_text'] ?? '____________________________________________')) !!}</p>
    @elseif ($change->kind === 'modernisation')
        <p>in der Wohnung {{ $flat }} wurde modernisiert. Nach Abschluss der Arbeiten erhöht sich die Nettokaltmiete von {{ $euro($change->old_cold_rent) }} auf <strong>{{ $euro($change->new_cold_rent) }}</strong> monatlich.@if ($details['simplified'] ?? false) Die Erhöhung ist im vereinfachten Verfahren berechnet (§ 559c BGB).@endif</p>
        <p>Durchgeführte Arbeiten und Begründung:<br>{!! nl2br(e($details['measure'] ?? '____________________________________________')) !!}</p>
    @elseif ($change->kind === 'advance')
        <p>nach der letzten Abrechnung passe ich die monatliche Vorauszahlung für die Betriebskosten der Wohnung {{ $flat }} an, von {{ $euro($change->old_advance) }} auf <strong>{{ $euro($change->new_advance) }}</strong>.</p>
    @elseif ($change->kind === 'graduated')
        <p>wie im Mietvertrag vereinbart, beträgt die Nettokaltmiete für die Wohnung {{ $flat }} ab dem {{ $change->effective_on->format('d.m.Y') }} <strong>{{ $euro($change->new_cold_rent) }}</strong> monatlich.</p>
    @else
        <p>für die Wohnung {{ $flat }} vereinbaren Vermieter und Mieter ab dem {{ $change->effective_on->format('d.m.Y') }} eine Nettokaltmiete von <strong>{{ $euro($change->new_cold_rent) }}</strong> monatlich (bisher {{ $euro($change->old_cold_rent) }}).</p>
    @endif

    @if (($details['steps'] ?? []) !== [])
        <h2>Berechnung</h2>
        <table class="grid" style="margin: 4pt 0 8pt;">
            @foreach ($details['steps'] as $step)
                <tr><td>{{ $step['label'] }}</td><td class="num">{{ $step['value'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <table class="grid" style="margin: 8pt 0;">
        <tr><th>Monatlich</th><th class="num">bisher</th><th class="num">ab {{ $change->effective_on->format('d.m.Y') }}</th></tr>
        <tr><td>Nettokaltmiete</td><td class="num">{{ $euro($change->old_cold_rent) }}</td><td class="num">{{ $euro($change->new_cold_rent) }}</td></tr>
        <tr><td>Vorauszahlung für die Betriebskosten</td><td class="num">{{ $euro($change->old_advance) }}</td><td class="num">{{ $euro($change->new_advance) }}</td></tr>
        <tr class="total"><td>Gesamtmiete</td><td class="num">{{ $euro($change->old_cold_rent + $change->old_advance) }}</td><td class="num">{{ $euro($change->new_cold_rent + $change->new_advance) }}</td></tr>
    </table>

    @if ($change->kind === 'comparison')
        <p>Bitte stimmen Sie bis zum <strong>{{ $change->consent_until?->format('d.m.Y') }}</strong> zu. Die neue Miete ist dann ab dem {{ $change->effective_on->format('d.m.Y') }} zu zahlen. Sie können dafür den Abschnitt unten unterschrieben zurückgeben.</p>
        <p class="small">Ihnen steht nach diesem Schreiben ein Sonderkündigungsrecht zu (§ 561 BGB).</p>
    @elseif ($change->kind === 'modernisation')
        <p>Die neue Miete ist ab dem <strong>{{ $change->effective_on->format('d.m.Y') }}</strong> zu zahlen (§ 559b BGB).</p>
        <p class="small">Ihnen steht nach diesem Schreiben ein Sonderkündigungsrecht zu (§ 561 BGB).</p>
    @else
        <p>Die neue Miete ist ab dem <strong>{{ $change->effective_on->format('d.m.Y') }}</strong> zu zahlen.</p>
    @endif
    @if ($realEstate->landlord_iban)
        <p>Bitte passen Sie Ihren Dauerauftrag an (IBAN {{ trim(chunk_split($realEstate->landlord_iban, 4, ' ')) }}).</p>
    @endif
    <p>Mit freundlichen Grüßen</p>
    <table class="signature">
        <tr>
            <td><div class="line">{{ $realEstate->landlordNames() ?: 'Vermieter' }}</div></td>
            <td>@if ($change->kind === 'agreement')<div class="line">Mieter ({{ $tenant->name }})</div>@endif</td>
        </tr>
    </table>

    @if ($change->kind === 'comparison')
        <div class="box" style="margin-top: 24pt; page-break-inside: avoid;">
            <p><strong>Zustimmung</strong></p>
            <p>Der Erhöhung der Nettokaltmiete für die Wohnung {{ $flat }} auf {{ $euro($change->new_cold_rent) }} ab dem {{ $change->effective_on->format('d.m.Y') }} stimme ich zu.</p>
            <table class="signature" style="margin-top: 24pt;"><tr><td><div class="line">Ort, Datum</div></td><td><div class="line">{{ $tenant->name }}</div></td></tr></table>
        </div>
    @endif
</body>
</html>
