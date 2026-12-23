<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
@if($pdfMode ?? false)
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
@endif
<title>{{ $context['agreement_no'] }} – {{ $context['partner'] }}</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef1f5;color:#111;font:15px system-ui,sans-serif}
.toolbar{max-width:1000px;margin:18px auto;padding:16px;display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#fff;border:1px solid #dce3eb;border-radius:12px}
.toolbar a,.toolbar button{border:1px solid #cbd5e1;border-radius:8px;background:#fff;padding:10px 14px;color:#1e293b;text-decoration:none;font:inherit;cursor:pointer}
.toolbar button{background:#4f46e5;color:white;border-color:#4f46e5}
.toolbar span{flex:1;color:#475569;font-size:13px;min-width:190px}
.toolbar p{flex-basis:100%;font-size:13px;margin:0;color:#475569}
.paper{width:min({{ (int)$content['width_mm'] }}mm,100%);min-height:{{ (int)$content['height_mm'] }}mm;margin:20px auto;background:#fff;padding:{{ (int)$content['first_top_mm'] }}mm {{ (int)$content['right_mm'] }}mm {{ (int)$content['bottom_mm'] }}mm {{ (int)$content['left_mm'] }}mm;box-shadow:0 4px 18px #0002}
.document{font:{{ (int)$content['font_pt'] }}pt/1.55 Georgia,"Noto Serif Bengali","Times New Roman",serif;overflow-wrap:anywhere}
.doc-head{text-align:center;margin-bottom:7mm;break-after:avoid}
h1{font-size:1.3em;margin:0 0 2mm;line-height:1.3}
.number{font-size:.85em}
.draft-note{font:bold 11pt system-ui;text-align:center;color:#9b1c1c;margin:0 0 4mm}
.wording{white-space:pre-wrap;orphans:3;widows:3}
.agreement-rich-wording{overflow-wrap:anywhere;line-height:1.55;white-space:normal}
.agreement-rich-wording p,.agreement-rich-wording div{margin:0 0 .6em;min-height:1em}
.agreement-rich-wording ul,.agreement-rich-wording ol{margin:.5em 0 .8em;padding-inline-start:1.8em}
.agreement-rich-wording ul{list-style:disc}.agreement-rich-wording ol{list-style:decimal}
.agreement-rich-wording li p{margin:0}.agreement-rich-wording blockquote{border-inline-start:2px solid #aaa;padding-inline-start:1em;margin:.6em 0}
.agreement-rich-wording h1,.agreement-rich-wording h2,.agreement-rich-wording h3,.agreement-rich-wording h4,.agreement-rich-wording h5,.agreement-rich-wording h6{font-weight:700;margin:.9em 0 .4em}
.agreement-rich-wording h1{font-size:1.5em}.agreement-rich-wording h2{font-size:1.3em}.agreement-rich-wording h3{font-size:1.15em}
.agreement-rich-wording a{color:#4338ca;text-decoration:underline}
.agreement-rich-wording pre{white-space:pre-wrap}.agreement-rich-wording hr{border:0;border-top:1px solid #aaa;margin:1em 0}
.agreement-rich-wording .agreement-page-break{min-height:0;border-top:1px dashed #94a3b8;margin:1.2em 0;text-align:center;color:#64748b;font:11px system-ui,sans-serif}
.agreement-rich-wording .agreement-page-break::before{content:"Page break";position:relative;top:-.7em;background:white;padding:0 .5em}

.signatures{display:grid;grid-template-columns:1fr 1fr;gap:12mm;margin-top:15mm;break-inside:avoid;page-break-inside:avoid}
.signer{border-top:.3mm solid #111;padding-top:2mm;min-width:0;overflow-wrap:anywhere;font-size:.9em}
.witnesses{margin-top:12mm;break-inside:avoid;page-break-inside:avoid}
@page {size:{{ (int)$content['width_mm'] }}mm {{ (int)$content['height_mm'] }}mm;margin:{{ (int)$content['top_mm'] }}mm {{ (int)$content['right_mm'] }}mm {{ (int)$content['bottom_mm'] }}mm {{ (int)$content['left_mm'] }}mm}
@page :first {margin-top:{{ (int)$content['first_top_mm'] }}mm}
@media print {
    html,body{margin:0!important;padding:0!important;background:#fff}
    .toolbar{display:none!important}
    .paper{width:auto;min-height:0;margin:0;padding:0;box-shadow:none;background:#fff}
    .document{color:#000;print-color-adjust:exact;-webkit-print-color-adjust:exact}
    .agreement-rich-wording .agreement-page-break{break-before:page;page-break-before:always;min-height:0;height:0;border:0;margin:0;padding:0}
    .agreement-rich-wording .agreement-page-break::before{content:none}
}
@media screen and (max-width:640px){.paper{min-height:0;padding:12vw 6vw}.toolbar{margin:10px}}
</style>
</head>
<body>
@unless($pdfMode ?? false)
<div class="toolbar">
    <a href="{{ $back }}">Back</a><span>{{ $context['agreement_no'] }} · {{ ucfirst($context['status']) }} · {{ (int)$content['width_mm'] }} × {{ (int)$content['height_mm'] }} mm</span>
    <button type="button" onclick="window.print()">Print / Save PDF</button>
    @if(!empty($downloadUrl))
        <a href="{{ $downloadUrl }}">Download PDF</a>
    @endif
    <p>The browser print preview shows the page count. Use the matching physical paper size, actual size/100% scale and disable browser headers and footers. The first page reserves {{ (int)$content['first_top_mm'] }} mm at the top; later pages use {{ (int)$content['top_mm'] }} mm. Test on plain paper before using a preprinted stamp sheet. Printer settings may override page size or margins.</p>
</div>
@endunless
<main class="paper"><article class="document">
    @if($context['status'] !== 'published')
        <p class="draft-note">{{ strtoupper($context['status']) }} — NOT PUBLISHED</p>
    @endif
    <header class="doc-head"><h1>{{ $content['title'] }}</h1><div class="number">{{ $context['agreement_no'] }}</div></header>
    @if(($content['body_format'] ?? 'plain') === 'html')
        {{-- Only AgreementWording's allowlisted, token-escaped output reaches this branch. --}}
        <div class="agreement-rich-wording">{!! $content['body'] !!}</div>
    @else
        <div class="wording">{{ $content['body'] }}</div>
    @endif
    <div class="signatures">
        <div class="signer"><strong>{{ $content['company_signer'] ?: 'Signature' }}</strong><div>{{ $content['company_designation'] }}</div><div>{{ $context['company'] }}</div></div>
        <div class="signer"><strong>{{ $content['partner_signer'] ?: 'Signature' }}</strong><div>{{ $content['partner_designation'] }}</div><div>{{ $context['partner'] }}</div></div>
    </div>
    @if($content['witness1'] || $content['witness2'])
    <div class="signatures witnesses">
        @foreach([$content['witness1'],$content['witness2']] as $witness)
            @if($witness)<div class="signer">{{ $witness }}</div>@else<div></div>@endif
        @endforeach
    </div>
    @endif
</article></main>
@if($autoPreview ?? false)
<script>
window.addEventListener('load', async () => {
    if (document.fonts) await document.fonts.ready;
    window.print();
});
</script>
@endif
</body></html>
