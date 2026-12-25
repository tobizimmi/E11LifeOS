<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Stempeluhr {{ $realEstate->name }}</title>
    <style>
        @include('real-estate.pdf.styles')
        body { text-align: center; }
        h1 { font-size: 40pt; margin: 30pt 0 6pt; }
        .place { font-size: 18pt; margin: 0 0 24pt; }
        .qr { width: 330pt; height: 330pt; }
        .steps { font-size: 16pt; line-height: 1.6; margin-top: 22pt; }
    </style>
</head>
<body>
    <h1>Stempeluhr</h1>
    <p class="place">{{ $realEstate->name }}</p>
    <img class="qr" src="{{ $qr }}" alt="">
    <p class="steps">1. Code mit der Handykamera scannen<br>2. Eigene PIN eingeben<br>3. Ein- oder ausstempeln</p>
    <p class="muted">Bitte nicht fotografieren und weitergeben.</p>
</body>
</html>
