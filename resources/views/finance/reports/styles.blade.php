{{-- Look of a finance report, shared by the PDF and the preview in the app (everything below .fr). --}}
<style>
    .fr { color: #1f2937; line-height: 1.4; }
    .fr h1 { font-size: 1.9em; line-height: 1.2; font-weight: bold; margin: 0; }
    .fr h2 { font-size: 1.2em; font-weight: bold; margin: 1.7em 0 .6em; padding-bottom: .3em; border-bottom: 1px solid #e5e7eb; page-break-after: avoid; }
    .fr .fr-meta { color: #6b7280; font-size: .95em; margin-top: .2em; }
    .fr .fr-intro { margin-top: 1em; white-space: pre-line; }
    .fr table { width: 100%; border-collapse: collapse; }
    .fr .fr-kpis { table-layout: fixed; margin-bottom: .8em; }
    .fr .fr-kpis td { padding: .6em .8em; background: #f3f4f6; border: 3px solid #fff; vertical-align: top; }
    .fr .fr-label { font-size: .85em; color: #6b7280; }
    .fr .fr-value { font-size: 1.35em; font-weight: bold; white-space: nowrap; }
    .fr .fr-muted { color: #6b7280; font-size: .85em; }
    .fr .fr-caption { font-weight: bold; margin: .9em 0 .3em; }
    .fr .fr-table { margin-bottom: .8em; }
    .fr .fr-table th { text-align: left; font-size: .85em; font-weight: bold; color: #6b7280; padding: .3em .4em; border-bottom: 1px solid #d1d5db; vertical-align: bottom; }
    .fr .fr-table td { padding: .32em .4em; border-bottom: 1px solid #f0f1f3; vertical-align: top; }
    .fr .fr-table tr { page-break-inside: avoid; }
    .fr .fr-table .fr-num { text-align: right; white-space: nowrap; }
    .fr .fr-table .fr-strong td { font-weight: bold; }
    .fr .fr-table .fr-indent td:first-child { padding-left: 1.4em; }
    .fr .fr-table .fr-total td { font-weight: bold; border-top: 1px solid #9ca3af; border-bottom: 0; }
    .fr .fr-bars td { padding: .32em .4em; border-bottom: 1px solid #f0f1f3; vertical-align: middle; }
    .fr .fr-track { background: #f0f1f3; height: .7em; }
    .fr .fr-bar { background: #2a78d6; height: .7em; }
    .fr .fr-bar-b { background: #eb6834; }
    .fr .fr-swatch { display: inline-block; width: .7em; height: .7em; background: #2a78d6; }
    .fr .fr-swatch-b { background: #eb6834; }
    .fr .fr-table th.fr-num { white-space: normal; }
    .fr .fr-tip { padding: .6em .8em; margin-bottom: .5em; background: #f0fdf4; border-left: 3px solid #1baf7a; page-break-inside: avoid; }
    .fr .fr-line { width: 100%; }
    .fr .fr-right { text-align: right; }
</style>
