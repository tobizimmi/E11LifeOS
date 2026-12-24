{{-- The finance report itself: heading and the blocks of every section (data from ReportRunner::data()). --}}
@php
    // The PDF fonts have no emojis; names people chose may contain some.
    $plain = fn ($text) => trim((string) preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', (string) $text));
@endphp
<div class="fr">
    <h1>{{ $plain($title) }}</h1>
    <div class="fr-meta">{{ $subtitle }} · {{ $user->name }}</div>
    @if ($limits)<div class="fr-meta">{{ __('Contains: :what', ['what' => $plain($limits)]) }}</div>@endif
    <div></div>
    @if ($report->intro)
        <div class="fr-intro">{{ $plain($report->intro) }}</div>
    @endif

    @forelse ($sections as $section)
        <h2 class="accent">{{ $section['title'] }}</h2>
        @foreach ($section['blocks'] as $block)
            @switch($block['type'])
                @case('kpis')
                    <table class="fr-kpis"><tr>
                        @foreach ($block['items'] as [$label, $value, $hint])
                            <td><div class="fr-label">{{ $label }}</div><div class="fr-value">{{ $value }}</div>@if ($hint)<div class="fr-muted">{{ $hint }}</div>@endif</td>
                        @endforeach
                    </tr></table>
                    @break

                @case('table')
                    @if ($block['caption'])<div class="fr-caption">{{ $plain($block['caption']) }}</div>@endif
                    <table class="fr-table">
                        <thead><tr>@foreach ($block['columns'] as $column)<th @class(['fr-num' => $column['number']])>{{ $column['label'] }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($block['rows'] as $row)
                                <tr @class(['fr-strong' => $row['strong'], 'fr-indent' => $row['indent']])>@foreach ($row['cells'] as $index => $cell)<td @class(['fr-num' => $block['columns'][$index]['number'] ?? false])>{{ $plain($cell) }}</td>@endforeach</tr>
                            @endforeach
                            @if ($block['total'])
                                <tr class="fr-total">@foreach ($block['total'] as $index => $cell)<td @class(['fr-num' => $block['columns'][$index]['number'] ?? false])>{{ $cell }}</td>@endforeach</tr>
                            @endif
                        </tbody>
                    </table>
                    @break

                @case('bars')
                    @if ($block['caption'])<div class="fr-muted">{{ $block['caption'] }}</div>@endif
                    <table class="fr-bars">
                        @foreach ($block['rows'] as $row)
                            <tr>
                                <td style="width: 32%">{{ $plain($row['label']) }}</td>
                                <td style="width: 30%"><div class="fr-track"><div class="fr-bar" style="width: {{ round(max(0.5, min(100, $row['value'] / $block['max'] * 100)), 1) }}%"></div></div></td>
                                <td class="fr-right" style="width: 38%"><b>{{ $row['text'] }}</b>@if ($row['hint'])<br><span class="fr-muted">{{ $row['hint'] }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </table>
                    @break

                @case('pairs')
                    @php($peak = max(0.01, collect($block['rows'])->flatMap(fn (array $row) => [$row['a'], $row['b']])->max() ?? 1))
                    <div class="fr-muted"><span class="fr-swatch"></span> {{ $block['legend'][0] }} &nbsp;&nbsp; <span class="fr-swatch fr-swatch-b"></span> {{ $block['legend'][1] }}</div>
                    <table class="fr-bars">
                        @foreach ($block['rows'] as $row)
                            <tr>
                                <td style="width: 14%">{{ $row['label'] }}</td>
                                <td style="width: 41%"><div class="fr-bar" style="width: {{ round(max(0.5, $row['a'] / $peak * 100), 1) }}%"></div><div class="fr-bar fr-bar-b" style="margin-top: 2px; width: {{ round(max(0.5, $row['b'] / $peak * 100), 1) }}%"></div></td>
                                <td class="fr-right" style="width: 15%">{{ $row['a_text'] }}</td>
                                <td class="fr-right" style="width: 15%">{{ $row['b_text'] }}</td>
                                <td class="fr-right" style="width: 15%"><b>{{ $row['result'] }}</b></td>
                            </tr>
                        @endforeach
                    </table>
                    @break

                @case('line')
                    <img class="fr-line" src="{{ \App\Support\Finance\Reports\ReportChart::line($block['points']) }}" alt="{{ $block['points'][0]['label'] }} – {{ $block['points'][count($block['points']) - 1]['label'] }}">
                    <table><tr><td class="fr-muted">{{ $block['points'][0]['label'] }}</td><td class="fr-muted" style="text-align: center">{{ __('lowest :min, highest :max', ['min' => $block['min'], 'max' => $block['max']]) }}</td><td class="fr-muted fr-right">{{ $block['points'][count($block['points']) - 1]['label'] }}</td></tr></table>
                    @break

                @case('tip')
                    <div class="fr-tip"><b>{{ $plain($block['title']) }}</b><br>{{ $plain($block['text']) }}</div>
                    @break

                @case('note')
                    <p class="fr-muted">{{ $plain($block['text']) }}</p>
                    @break

                @default
                    <p>{{ $plain($block['text']) }}</p>
            @endswitch
        @endforeach
    @empty
        <p class="fr-muted">{{ __('Choose at least one section.') }}</p>
    @endforelse
</div>
