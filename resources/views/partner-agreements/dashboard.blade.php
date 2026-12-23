@if($user->hasAnyRole(['depot','dealer']))
    @php($agreements = app(\App\Services\Storefront\PartnerAgreements::class)->buyerQuery($user)->latest('id')->limit(5)->get())
    <section id="agreements">
        <div class="document-heading"><h2>My agreements</h2><a href="{{ route('buyer.partner-agreements.index') }}">All agreements</a></div>
        <p class="muted">Agreements approved for your businesses. View, print or download the published document as PDF.</p>
        @include('partner-agreements.table',['rows'=>$agreements])
    </section>
@endif
