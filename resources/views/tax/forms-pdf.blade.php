<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Einkommensteuererklärung</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #000; }
        .page { position: relative; width: 595pt; height: 841pt; page-break-after: always; overflow: hidden; }
        .page.last { page-break-after: auto; }
        .page img { position: absolute; left: 0; top: 0; width: 595.28pt; height: 841.89pt; }
        .text { position: absolute; white-space: nowrap; overflow: hidden; }
    </style>
</head>
<body>
@foreach ($pages as $page)
    <div class="page {{ $loop->last ? 'last' : '' }}"><img src="{{ $page['image'] }}" alt="">@foreach ($page['texts'] as $text)<div class="text" style="left: {{ $text['x'] + 2 }}pt; top: {{ round($text['y'] + max(0, ($text['h'] - $text['size'] * 1.2) / 2), 1) }}pt; width: {{ $text['w'] - 4 }}pt; font-size: {{ $text['size'] }}pt; line-height: {{ round($text['size'] * 1.2, 1) }}pt; text-align: {{ $text['align'] }};">{{ $text['text'] }}</div>@endforeach</div>
@endforeach
</body>
</html>
