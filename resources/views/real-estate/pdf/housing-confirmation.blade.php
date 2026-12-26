<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Wohnungsgeberbestätigung – {{ $tenant->name }}</title>
    <style>@include('real-estate.pdf.styles')</style>
</head>
<body>
    <h1>Wohnungsgeberbestätigung</h1>
    <p class="muted">zur Vorlage bei der Meldebehörde (§ 19 Bundesmeldegesetz)</p>

    <h2>Wohnungsgeber</h2>
    <div class="box">{{ $realEstate->landlordNames() ?: '______________________________' }}<br>{{ $realEstate->landlord_address ?: '______________________________' }}</div>
    <p><span class="check">X</span> Der Wohnungsgeber ist zugleich Eigentümer der Wohnung.</p>
    <p><span class="check"></span> Eigentümer der Wohnung ist: ______________________________</p>

    <h2>Wohnung</h2>
    <div class="box">{{ $realEstate->address() ?: $realEstate->name }}@if ($tenant->unit)<br>{{ $tenant->unit }}@endif</div>

    <h2>Einzug</h2>
    <p>Hiermit bestätige ich den Einzug am <strong>{{ $tenant->move_in_on->format('d.m.Y') }}</strong> für folgende {{ $tenant->persons === 1 ? 'Person' : 'Personen' }}:</p>
    <table class="grid">
        <tr><td>{{ $tenant->name }}</td></tr>
        @for ($i = 1; $i < min(8, $tenant->persons); $i++)
            <tr><td style="height: 14pt;">&nbsp;</td></tr>
        @endfor
    </table>

    <p class="small" style="margin-top: 14pt;">Es ist verboten, eine Wohnanschrift anzubieten oder zur Verfügung zu stellen, wenn ein tatsächlicher Bezug weder stattfindet noch beabsichtigt ist. Ein Verstoß kann ebenso wie eine fehlende oder falsche Bestätigung mit einer Geldbuße geahndet werden (§ 54 in Verbindung mit § 19 Bundesmeldegesetz).</p>

    <table class="signature"><tr><td><div class="line">Ort, Datum</div></td><td><div class="line">Unterschrift des Wohnungsgebers</div></td></tr></table>
</body>
</html>
