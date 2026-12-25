{{-- Styles of the recipe PDF (single recipe and cookbook); accent, font size and spacing from the PDF editor. --}}
@php
    $accent = $theme['accent'];
    $small = $layout['paper'] === 'A5';
@endphp
@page { margin: {{ $small ? '12mm 12mm 16mm' : '16mm 16mm 20mm' }}; }
body { font-size: {{ $small ? '9.5pt' : '10.5pt' }}; color: #1d1d1f; line-height: 1.5; }
.photo { width: 100%; border-radius: 10pt; margin-bottom: {{ $small ? '10pt' : '16pt' }}; }
.photo-small { width: {{ $small ? '34mm' : '46mm' }}; border-radius: 8pt; }
.eyebrow { font-size: 7.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: 1.2pt; color: {{ $accent }}; margin: 0 0 4pt; }
h1 { font-size: {{ $small ? '19pt' : '26pt' }}; line-height: 1.1; letter-spacing: -0.4pt; margin: 0; font-weight: bold; }
.lead { font-size: {{ $small ? '9.5pt' : '11pt' }}; color: #3a3a3c; margin: 8pt 0 0; }
.facts { width: 100%; border-collapse: collapse; margin: {{ $small ? '10pt' : '16pt' }} 0 {{ $small ? '12pt' : '20pt' }}; }
.facts td { padding: 6pt 4pt; text-align: center; border-top: 0.6pt solid #d2d2d7; border-bottom: 0.6pt solid #d2d2d7; vertical-align: top; }
.fact-label { display: block; font-size: 6.5pt; text-transform: uppercase; letter-spacing: 0.8pt; color: #86868b; }
.fact-value { display: block; font-size: {{ $small ? '9.5pt' : '11pt' }}; font-weight: bold; }
h2 { font-size: 8pt; text-transform: uppercase; letter-spacing: 1.2pt; color: #86868b; margin: 0 0 8pt; font-weight: bold; }
.layout { width: 100%; border-collapse: collapse; }
.layout td { vertical-align: top; }
.columns { position: relative; }
.aside { position: absolute; left: 0; top: 0; width: {{ $small ? '39%' : '35%' }}; }
.beside { margin-left: {{ $small ? '43%' : '39%' }}; }
.keep { page-break-inside: avoid; }
.card { background: #f5f5f7; border-radius: 10pt; padding: {{ $small ? '9pt 10pt' : '12pt 14pt' }}; }
.ingredients { width: 100%; border-collapse: collapse; }
.ingredients td { padding: 3.5pt 0; border-bottom: 0.5pt solid #e5e5ea; vertical-align: top; }
.ingredients tr.last td { border-bottom: none; }
.amount { width: 34%; padding-right: 8pt !important; font-weight: bold; white-space: nowrap; }
.group { font-size: 7pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8pt; color: {{ $accent }}; padding-top: 8pt !important; border-bottom: none !important; }
.pairs .amount { width: 15%; }
.pairs .name { width: 35%; padding-right: 10pt; }
.pairs .empty { border-bottom: none; }
.step { width: 100%; border-collapse: collapse; margin-bottom: {{ $small ? '7pt' : '10pt' }}; page-break-inside: avoid; }
.step td { vertical-align: top; padding: 0; }
.step-number { width: {{ $small ? '18pt' : '22pt' }}; }
.badge { display: block; width: {{ $small ? '13pt' : '16pt' }}; height: {{ $small ? '13pt' : '16pt' }}; }
.joined { margin-bottom: 0; }
.below { margin-top: 0; }
.below td { border-top: none; }
.facts .facts-note { padding: 3pt 0 0; border: none; font-size: 6.5pt; color: #86868b; text-align: right; }
.section { margin-top: {{ $small ? '14pt' : '20pt' }}; }
.notes-line { border-bottom: 0.6pt solid #d2d2d7; height: {{ $small ? '16pt' : '20pt' }}; }
.meta { margin-top: {{ $small ? '14pt' : '20pt' }}; font-size: 7.5pt; color: #86868b; }
.tag { color: {{ $accent }}; }
