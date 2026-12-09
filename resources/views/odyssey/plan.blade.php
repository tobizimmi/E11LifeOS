<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 10pt; color: #1d1d1f; margin: 16mm 16mm; line-height: 1.4; }
        h1 { font-size: 20pt; margin: 0; }
        .sub { color: #6e6e73; margin: 1mm 0 0; font-size: 9pt; }
        .plan { margin: 7mm 0 0; padding-top: 4mm; border-top: 0.4pt solid #d2d2d7; page-break-inside: avoid; }
        h2 { font-size: 12pt; margin: 0 0 1mm; }
        .label { text-transform: uppercase; letter-spacing: 0.06em; color: #6e6e73; font-size: 8.5pt; }
        .summary { white-space: pre-line; margin: 1mm 0 0; color: #3a3a3c; }
        h3 { font-size: 9.5pt; text-transform: uppercase; letter-spacing: 0.05em; color: #6e6e73; margin: 4mm 0 1.5mm; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 0 0 1.5mm; }
        td.year { width: 20mm; color: #6e6e73; }
        td.date { width: 26mm; color: #6e6e73; }
        ul { margin: 0; padding-left: 5mm; }
        .gauges span { display: inline-block; margin-right: 6mm; color: #3a3a3c; }
        .weather { font-style: italic; color: #6e6e73; margin-top: 2mm; }
    </style>
</head>
<body>
    <h1>{{ __('Odyssey plan') }}</h1>
    <p class="sub">{{ $user->name }} · {{ now()->translatedFormat('j. F Y') }}</p>

    @foreach ($plans as $key => $plan)
        <div class="plan">
            <p class="label">{{ $variants[$key]['label'] }}</p>
            <h2>{{ $plan && $plan->isStarted() ? ($plan->title ?: __('(untitled)')) : __('Not filled in yet') }}</h2>
            @if ($plan && $plan->summary)<p class="summary">{{ $plan->summary }}</p>@endif

            @if ($plan)
                @php($hasYears = collect(range(1, $years))->contains(fn ($n) => $plan->year($n) !== ''))
                @if ($hasYears)
                    <h3>{{ __('Five-year timeline') }}</h3>
                    <table>
                        @for ($n = 1; $n <= $years; $n++)
                            @if ($plan->year($n) !== '')
                                <tr>
                                    <td class="year">{{ __('Year :n', ['n' => $n]) }}</td>
                                    <td class="date">{{ $plan->yearDate($n) ? \Illuminate\Support\Carbon::parse($plan->yearDate($n))->translatedFormat('j. M Y') : '' }}</td>
                                    <td>{{ $plan->year($n) }}</td>
                                </tr>
                            @endif
                        @endfor
                    </table>
                @endif

                @php($qs = collect($plan->questions ?? [])->filter(fn ($q) => trim((string) $q) !== ''))
                @if ($qs->isNotEmpty())
                    <h3>{{ __('Open questions') }}</h3>
                    <ul>@foreach ($qs as $q)<li>{{ $q }}</li>@endforeach</ul>
                @endif

                @if (trim((string) $plan->next_step) !== '')
                    <h3>{{ __('Next small step') }}</h3>
                    <p class="summary">{{ $plan->next_step }}</p>
                @endif

                <h3>{{ __('Dashboard') }}</h3>
                <p class="gauges">@foreach ($gauges as $gaugeKey => $gauge)<span>{{ $gauge['label'] }}: {{ $plan->gauge($gaugeKey) }}/{{ $gaugeMax }}</span>@endforeach</p>

                @if (trim((string) $plan->weather) !== '')
                    <p class="weather">🌦 {{ $plan->weather }}</p>
                @endif
            @endif
        </div>
    @endforeach
</body>
</html>
