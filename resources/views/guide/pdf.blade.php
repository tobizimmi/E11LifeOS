{{-- The guide as PDF: the whole one or the short one; accent from the household's PDF design. --}}
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @php($accent = $theme['accent'])
        @page { margin: 16mm 16mm 20mm; }
        body { font-size: 10pt; color: #1d1d1f; line-height: 1.45; }
        h1 { font-size: 24pt; line-height: 1.1; margin: 0 0 4pt; }
        .lead { color: #6e6e73; margin: 0 0 16pt; }
        h2 { font-size: 15pt; margin: 18pt 0 6pt; color: {{ $accent }}; page-break-after: avoid; }
        .card { border-top: 0.8pt solid #d2d2d7; padding: 9pt 0 6pt; page-break-inside: avoid; }
        h3 { font-size: 12pt; margin: 0 0 3pt; }
        p { margin: 0 0 4pt; }
        .example { color: #6e6e73; }
        ol, ul { margin: 3pt 0 5pt; padding-left: 16pt; }
        li { margin: 0 0 2pt; }
        .label { font-size: 8.5pt; font-weight: bold; margin: 5pt 0 0; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="lead">{{ $short ? $address : __('What each area is for and how to start. In the app, the question mark at the top opens the matching page.') }}</p>

    @if ($short)
        @foreach ($parts as $part)
            <div class="card"><h3>{{ $loop->iteration }}. {{ $part['title'] }}</h3><p>{{ $part['text'] }}</p><ul>@foreach ($part['points'] as $point)<li>{{ $point }}</li>@endforeach</ul></div>
        @endforeach
    @else
        @foreach ($groups as $title => $cards)
            <h2>{{ $title }}</h2>
            @foreach ($cards as $card)
                <div class="card">
                    <h3>{{ $card['label'] }}</h3>
                    <p>{{ $card['why'] }}</p>
                    <p class="example">{{ __('Example') }}: {{ $card['example'] }}</p>
                    <p class="label">{{ __('How to start') }}</p>
                    <ol>@foreach ($card['steps'] as $step)<li>{{ $step['text'] }}</li>@endforeach</ol>
                    @if ($card['tips'] !== [])<p class="label">{{ __('Good to know') }}</p><ul>@foreach ($card['tips'] as $tip)<li>{{ $tip }}</li>@endforeach</ul>@endif
                    @foreach ($card['faq'] as $question => $answer)<p><strong>{{ $question }}</strong> {{ $answer }}</p>@endforeach
                </div>
            @endforeach
        @endforeach
    @endif
</body>
</html>
