<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $subtitle }}</title>
    <style>
        @page { margin: 16mm 15mm 18mm; }
        body { font-size: 9pt; }
    </style>
    @include('finance.reports.styles')
</head>
<body>
    @include('finance.reports.body')
    <p class="fr-muted" style="margin-top: 18pt; color: #9ca3af; font-size: 7.5pt">{{ __('Created with :app on :date from your own entries and bank data. No financial or tax advice.', ['app' => config('app.name'), 'date' => now()->format('d.m.Y')]) }}</p>
</body>
</html>
