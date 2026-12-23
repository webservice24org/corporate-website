<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $context['number'] }} – {{ $context['recipient'] }}</title>
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<style>body{background:#eef1f5;margin:0;padding:24px;font:15px system-ui;color:#102235}.pc-print-toolbar{max-width:1120px;margin:0 auto 18px;display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}@media(max-width:600px){body{padding:10px}}@media print{body{padding:0}}</style></head>
<body>
    <div class="pc-print-toolbar"><a class="pc-button secondary" href="{{ $back }}">Back</a><span>A4 landscape · {{ ucfirst($context['status']) }}</span><button class="pc-button" type="button" onclick="window.print()">Print / Save PDF</button></div>
    @include('partner-certificates.sheet')
</body></html>
