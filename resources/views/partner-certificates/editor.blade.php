@extends('buyer.layout')
@section('content')
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<div class="pc-tools">
    <div><h1>{{ $certificate ? 'Edit certificate draft' : 'Certificate template editor' }}</h1><p class="pc-muted">{{ $company?->name }} · {{ ucfirst($type) }}</p></div>
    <a class="pc-button secondary" href="{{ $certificate ? route('erp.partner-certificates.show',$certificate->id) : route('erp.partner-certificates.index') }}">Back</a>
</div>
@if(!$certificate)
<section>@include('partner-certificates.selector',['action'=>route('erp.partner-certificates.template'),'search'=>false])</section>
@endif
@if($company)
@php($rendered = app(\App\Services\Storefront\PartnerCertificates::class)->renderData($design,$context))
<div class="pc-editor-grid">
    <section>
        <form id="certificate-editor" class="pc-editor" method="post" enctype="multipart/form-data" action="{{ $certificate ? route('erp.partner-certificates.update',$certificate->id) : route('erp.partner-certificates.template.save') }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $certificate?->revision ?? $template?->revision ?? 0 }}">
            @if(!$certificate)
                <input type="hidden" name="company_id" value="{{ $company->id }}"><input type="hidden" name="type" value="{{ $type }}">
            @else
                <div class="pc-form-grid">
                    <label><span>Valid from</span><input type="date" name="valid_from" required value="{{ old('valid_from',$certificate->valid_from->toDateString()) }}"></label>
                    <label><span>Valid until</span><input type="date" name="valid_until" required value="{{ old('valid_until',$certificate->valid_until->toDateString()) }}"></label>
                </div>
            @endif
            <label><span>Design</span><select name="theme"><option value="ivory" @selected(old('theme',$design['theme'])==='ivory')>Ivory & gold</option><option value="midnight" @selected(old('theme',$design['theme'])==='midnight')>Midnight & gold</option></select></label>
            <h2>Wording</h2>
            <label><span>Certificate title</span><input name="title" required maxlength="75" value="{{ old('title',$design['title']) }}"></label>
            <label><span>Introduction</span><input name="intro" required maxlength="100" value="{{ old('intro',$design['intro']) }}"></label>
            <label><span>Authorization details</span><textarea name="body" required maxlength="420" rows="4">{{ old('body',$design['body']) }}</textarea></label>
            <label><span>Closing text</span><textarea name="footer" maxlength="100" rows="2">{{ old('footer',$design['footer']) }}</textarea></label>
            <p class="pc-muted">Optional dynamic text: <code>{company}</code>, <code>{type}</code>, <code>{recipient}</code>, <code>{valid_from}</code>, <code>{valid_until}</code>, <code>{certificate_no}</code>. The actual CRM recipient name is always shown.</p>
            <h2>Company logo</h2>
            @include('partner-certificates.image-input',['key'=>'logo','label'=>'Logo'])
            <h2>First authorized signature</h2>
            <label><span>Name</span><input name="signer1_name" maxlength="65" value="{{ old('signer1_name',$design['signer1_name']) }}"></label>
            <label><span>Designation</span><input name="signer1_title" maxlength="80" value="{{ old('signer1_title',$design['signer1_title']) }}"></label>
            @include('partner-certificates.image-input',['key'=>'signature1','label'=>'First signature'])
            <h2>Second signature (optional)</h2>
            <label><span>Name</span><input name="signer2_name" maxlength="65" value="{{ old('signer2_name',$design['signer2_name']) }}"></label>
            <label><span>Designation</span><input name="signer2_title" maxlength="80" value="{{ old('signer2_title',$design['signer2_title']) }}"></label>
            @include('partner-certificates.image-input',['key'=>'signature2','label'=>'Second signature'])
            <p class="pc-muted">Use authorized signature images only; transparent PNG works well. Images are private, maximum 1 MB and 1800 × 1800 pixels.</p>
            <button class="pc-button">{{ $certificate?'Save draft':'Save template' }}</button>
            <p class="pc-muted">{{ $certificate ? 'Saving the draft does not publish it.' : 'Changes apply to new drafts only. Issued certificates retain their original design.' }}</p>
        </form>
    </section>
    <section class="pc-preview" aria-label="Live certificate preview">
        <h2 class="pc-stage-note">Live preview</h2>
        @include('partner-certificates.sheet',$rendered)
    </section>
</div>
<script>
(() => {
    const form = document.getElementById('certificate-editor');
    const sheet = document.querySelector('.pc-preview .cert-sheet');
    const context = {{ \Illuminate\Support\Js::from($context) }};
    const assets = ['logo','signature1','signature2'];
    const saved = {};
    const urls = {};
    for (const key of assets) saved[key] = sheet.querySelector('[data-cert-img="'+key+'"]').getAttribute('src') || '';
    const field = name => form.elements.namedItem(name);
    const formatDate = raw => raw ? new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(raw+'T00:00:00Z')) : '—';
    function update() {
        const from = field('valid_from') ? formatDate(field('valid_from').value) : context.from;
        const until = field('valid_until') ? formatDate(field('valid_until').value) : context.until;
        sheet.dataset.theme = field('theme').value;
        const tokens = {recipient:context.recipient,company:context.company,type:context.type[0].toUpperCase()+context.type.slice(1),valid_from:from,valid_until:until,certificate_no:context.number};
        sheet.querySelectorAll('[data-cert-text]').forEach(node => {
            const key = node.dataset.certText;
            let text = field(key).value;
            if (['title','intro','body','footer'].includes(key)) text = text.replace(/\{(recipient|company|type|valid_from|valid_until|certificate_no)\}/g, (_,token)=>tokens[token]);
            node.textContent = text || (key.startsWith('signer') && key.endsWith('_name') ? 'Authorized signatory' : '');
        });
        sheet.querySelector('[data-cert-from]').textContent = from;
        sheet.querySelector('[data-cert-until]').textContent = until;
        for (const key of assets) {
            const image = sheet.querySelector('[data-cert-img="'+key+'"]');
            const placeholder = sheet.querySelector('[data-cert-placeholder="'+key+'"]');
            const file = field(key+'_file').files[0];
            const removed = field('remove_'+key).checked;
            if (urls[key]?.file !== file) {
                if (urls[key]) URL.revokeObjectURL(urls[key].url);
                delete urls[key];
                if (file && ['image/jpeg','image/png','image/webp'].includes(file.type) && file.size<=1048576) urls[key]={file,url:URL.createObjectURL(file)};
            }
            const source = urls[key]?.url || (removed ? '' : saved[key]);
            if (source) image.src = source; else image.removeAttribute('src');
            image.hidden = !source;
            if (placeholder) placeholder.hidden = !!source;
        }
        sheet.querySelector('[data-cert-slot="2"]').hidden = !field('signer2_name').value && !field('signer2_title').value && sheet.querySelector('[data-cert-img="signature2"]').hidden;
    }
    form.addEventListener('input', update); form.addEventListener('change',update); update();
})();
</script>
@else<section>No active company is available.</section>@endif
@endsection
