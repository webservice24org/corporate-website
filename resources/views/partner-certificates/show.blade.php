@extends('buyer.layout')
@section('content')
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<div class="pc-tools">
    <div><h1>{{ $certificate->number }} <span class="pc-status {{ $context['status'] }}">{{ ucfirst($context['status']) }}</span></h1><p class="pc-muted">{{ $certificate->recipient_name }} · {{ $certificate->company_name }}</p></div>
    <div class="pc-actions"><a class="pc-button secondary" href="{{ route('erp.partner-certificates.index') }}">All certificates</a>
        @if($certificate->status==='draft')<a class="pc-button secondary" href="{{ route('erp.partner-certificates.edit',$certificate->id) }}">Edit draft</a>@endif
        <a class="pc-button" href="{{ route('erp.partner-certificates.print',$certificate->id) }}">Print view</a>
    </div>
</div>
<section>@include('partner-certificates.sheet')</section>
@if($certificate->status==='draft')
<section>
    <h2>Confirm issue</h2>
    <p>Confirming publishes this exact certificate to the currently approved partner's dashboard. It cannot be edited afterward.</p>
    <form method="post" action="{{ route('erp.partner-certificates.confirm',$certificate->id) }}">
        @csrf<input type="hidden" name="revision" value="{{ $certificate->revision }}">
        <label class="pc-check"><input type="checkbox" name="confirm" value="1" required> I have reviewed the recipient, validity, wording, logo and authorized signatures.</label>
        <button class="pc-button">Confirm & issue certificate</button>
    </form>
</section>
@elseif($certificate->status==='confirmed')
<section>
    <div class="pc-tools"><h2>Issued certificate</h2><span class="pc-muted">Confirmed {{ $context['issued'] }}</span></div>
    <p>This certificate is available only to its authorized partner account. To correct an issued certificate, revoke it and issue a replacement.</p>
    <form method="post" action="{{ route('erp.partner-certificates.revoke',$certificate->id) }}" onsubmit="return confirm('Revoke this certificate? The partner will lose dashboard access to it.')">
        @csrf<input type="hidden" name="revision" value="{{ $certificate->revision }}">
        <label>Revocation reason<textarea name="reason" required maxlength="1000" rows="2"></textarea></label>
        <button class="pc-button danger">Revoke certificate</button>
    </form>
</section>
@else
<section><h2>Revoked</h2><p>{{ $certificate->revocation_reason }}</p><p class="pc-muted">Revocation recorded; the recipient can no longer open this certificate in the portal. Previously printed copies cannot be recalled.</p></section>
@endif
@endsection
