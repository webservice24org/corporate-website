@php
    $isDraft = $context['status'] === 'draft';
    $watermark = match ($context['status']) {
        'draft' => 'DRAFT', 'revoked' => 'REVOKED', 'expired' => 'EXPIRED',
        'inactive' => 'INACTIVE', 'deleted' => 'DELETED',
        'not yet valid' => 'NOT YET VALID', default => '',
    };
@endphp
<div class="cert-stage">
    <article class="cert-sheet" data-theme="{{ $design['theme'] ?? 'ivory' }}" aria-label="Certificate preview">
        <div class="cert-decoration nw"></div><div class="cert-decoration se"></div>
        <div class="cert-inner">
            <div class="cert-brand">
                <img class="cert-logo" data-cert-img="logo" @if(!empty($images['logo'])) src="{{ $images['logo'] }}" @endif alt="Company logo" @if(empty($images['logo'])) hidden @endif>
                @if($isDraft)<span class="cert-logo-placeholder" data-cert-placeholder="logo" @if(!empty($images['logo'])) hidden @endif>COMPANY LOGO</span>@endif
                <div class="cert-company {{ mb_strlen($context['company']) > 70 ? 'cert-long-company' : '' }}">{{ $context['company'] }}</div>
            </div>
            <div class="cert-crown"><span>◆</span></div>
            <div class="cert-title" data-cert-text="title">{{ $design['title'] }}</div>
            <div class="cert-intro" data-cert-text="intro">{{ $design['intro'] }}</div>
            <div class="cert-recipient {{ mb_strlen($context['recipient']) > 65 ? 'cert-long-recipient' : '' }}">{{ $context['recipient'] }}</div>
            <div class="cert-statement" data-cert-text="body">{{ $design['body'] }}</div>
            <div class="cert-validity"><span data-cert-from>{{ $context['from'] }}</span> &nbsp;—&nbsp; <span data-cert-until>{{ $context['until'] }}</span></div>
            <div class="cert-footer" data-cert-text="footer">{{ $design['footer'] }}</div>
            <div class="cert-signatures">
                @foreach([1,2] as $n)
                    @php($signature = 'signature'.$n)
                    @php($name = 'signer'.$n.'_name')
                    @php($title = 'signer'.$n.'_title')
                    <div class="cert-signature" data-cert-slot="{{ $n }}" @if($n===2 && empty($images[$signature]) && empty($design[$name]) && empty($design[$title])) hidden @endif>
                        <div class="cert-sign-image">
                            <img data-cert-img="{{ $signature }}" @if(!empty($images[$signature])) src="{{ $images[$signature] }}" @endif alt="Authorized signature" @if(empty($images[$signature])) hidden @endif>
                            @if($isDraft)<span class="cert-sign-placeholder" data-cert-placeholder="{{ $signature }}" @if(!empty($images[$signature])) hidden @endif>Signature</span>@endif
                        </div>
                        <div class="cert-sign-name" data-cert-text="{{ $name }}">{{ $design[$name] ?: ($isDraft ? 'Authorized signatory' : '') }}</div>
                        <div class="cert-sign-title" data-cert-text="{{ $title }}">{{ $design[$title] }}</div>
                    </div>
                @endforeach
            </div>
            <div class="cert-meta"><span>{{ $context['number'] }}</span><span>@if($context['issued']) Issued {{ $context['issued'] }} @else {{ ucfirst($context['type']) }} authorization @endif</span></div>
        </div>
        @if($watermark)<div class="cert-watermark">{{ $watermark }}</div>@endif
    </article>
</div>
