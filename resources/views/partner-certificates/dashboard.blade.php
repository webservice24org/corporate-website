@if($user->hasAnyRole(['depot','dealer']))
    @php($rows = app(\App\Services\Storefront\PartnerCertificates::class)->buyerQuery($user)->latest('id')->limit(5)->get())
    <link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
    <section id="certificates">
        <div class="pc-tools"><h2>My certificates</h2><a class="pc-button secondary" href="{{ route('buyer.partner-certificates.index') }}">All certificates</a></div>
        <p class="pc-muted">Your confirmed depot or dealer authorizations.</p>
        <div class="scroll">@include('partner-certificates.table',['admin'=>false])</div>
    </section>
@endif
