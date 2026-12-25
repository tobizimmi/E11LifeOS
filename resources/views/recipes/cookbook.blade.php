{{-- Cookbook PDF: cover, table of contents by chapter, one recipe per page and an index, in the design of the PDF editor. Page numbers: App\Support\PdfPageNumbers. --}}
@php
    $accent = $theme['accent'];
    $small = $layout['paper'] === 'A5';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @include('recipes.partials.pdf-styles')
        .cover { text-align: left; padding-top: {{ $small ? '30mm' : '50mm' }}; }
        .cover-photo { width: 100%; border-radius: 12pt; margin-bottom: 24pt; }
        .cover-eyebrow { font-size: 8pt; font-weight: bold; text-transform: uppercase; letter-spacing: 1.6pt; color: {{ $accent }}; margin: 0 0 6pt; }
        .cover-title { font-size: {{ $small ? '30pt' : '42pt' }}; line-height: 1.05; letter-spacing: -0.8pt; font-weight: bold; margin: 0; }
        .cover-meta { font-size: 10pt; color: #86868b; margin-top: 10pt; }
        .toc { width: 100%; border-collapse: collapse; }
        .toc td { padding: 5pt 0; border-bottom: 0.5pt solid #e5e5ea; }
        .toc a { color: #1d1d1f; text-decoration: none; }
        .toc-page { width: 34pt; text-align: right; font-size: 9pt; }
        .toc-chapter td { padding-top: 14pt; font-weight: bold; color: {{ $accent }}; border-bottom: 0.8pt solid {{ $accent }}; }
        .toc-chapter a { color: {{ $accent }}; }
        .toc-meta { width: 60pt; text-align: right; color: #86868b; font-size: 8pt; white-space: nowrap; }
        .cover-intro { font-size: 11pt; color: #3a3a3c; margin-top: 18pt; }
        .chapter { padding-top: {{ $small ? '40mm' : '70mm' }}; }
        .chapter-title { font-size: {{ $small ? '26pt' : '36pt' }}; line-height: 1.1; letter-spacing: -0.6pt; font-weight: bold; margin: 0 0 6pt; }
        .chapter-mark { font-size: 8pt; font-weight: bold; color: {{ $accent }}; margin: 0 0 12pt; }
        .page { page-break-before: always; }
    </style>
</head>
<body>
    <div class="cover">
        @if ($cover)
            <img src="{{ $cover }}" alt="" class="cover-photo">
        @endif
        <p class="cover-eyebrow">{{ __('Cookbook') }}</p>
        <h1 class="cover-title">{{ $title }}</h1>
        <p class="cover-meta">@if ($part){{ $part }} · @endif{{ trans_choice(':count recipe|:count recipes', $count) }} · {{ $household->name }}</p>
        @if ($intro !== '')<p class="cover-intro">{!! nl2br(e($intro)) !!}</p>@endif
    </div>

    <div class="page">
        <h2>{{ __('Contents') }}</h2>
        <table class="toc">
            @foreach ($chapters as $number => $chapter)
                @if ($chapter['title'] !== null)
                    <tr class="toc-chapter"><td colspan="2" @if ($chapter['color']) style="border-color: {{ $chapter['color'] }};" @endif><a href="#c{{ $number }}" @if ($chapter['color']) style="color: {{ $chapter['color'] }};" @endif>{{ $chapter['title'] }}</a></td><td class="toc-page" data-page-of="c{{ $number }}" @if ($chapter['color']) style="border-color: {{ $chapter['color'] }};" @endif></td></tr>
                @endif
                @foreach ($chapter['recipes'] as $recipe)
                    <tr><td><a href="#r{{ $recipe->id }}">{{ $recipe->title }}</a></td><td class="toc-meta">{{ $recipe->totalTime() ? $recipe->totalTime().' '.__('min') : '' }}</td><td class="toc-page" data-page-of="r{{ $recipe->id }}"></td></tr>
                @endforeach
            @endforeach
        </table>
    </div>

    @foreach ($chapters as $number => $chapter)
        @if ($chapter['title'] !== null && $dividers)
            <div class="page chapter" id="c{{ $number }}">
                <p class="chapter-title" @if ($chapter['color']) style="color: {{ $chapter['color'] }};" @endif>{{ $chapter['title'] }}</p>
                <p class="chapter-mark">{{ trans_choice(':count recipe|:count recipes', $chapter['recipes']->count()) }}</p>
            </div>
        @endif
        @foreach ($chapter['recipes'] as $recipe)
            <div class="page" id="r{{ $recipe->id }}">
                @if ($loop->first && $chapter['title'] !== null && ! $dividers)<div id="c{{ $number }}"></div>@endif
                @include('recipes.partials.pdf-recipe', $page($recipe))
            </div>
        @endforeach
    @endforeach

    @if ($index)
        <div class="page">
            <h2>{{ __('Recipes from A to Z') }}</h2>
            <table class="toc">
                @foreach ($index as $recipe)
                    <tr><td><a href="#r{{ $recipe->id }}">{{ $recipe->title }}</a></td><td class="toc-page" data-page-of="r{{ $recipe->id }}"></td></tr>
                @endforeach
            </table>
        </div>
    @endif
</body>
</html>
