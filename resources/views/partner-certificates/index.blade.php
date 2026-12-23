@extends('buyer.layout')
@section('content')
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<div class="pc-tools">
    <div><h1>Partner certificates</h1><p class="pc-muted">Issue and manage official certificates for approved depots and dealers.</p></div>
    <div class="pc-actions"><a class="pc-button secondary" href="{{ route('erp.partner-certificates.template') }}">Certificate templates</a><a class="pc-button" href="{{ route('erp.partner-certificates.create') }}">New certificate</a></div>
</div>
<section>
    <form class="pc-form-grid" method="get">
        <label><span>Search</span><input name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Business, company or certificate no."></label>
        <label><span>Partner type</span><select name="type"><option value="">All types</option>@foreach(['depot','dealer'] as $type)<option value="{{ $type }}" @selected(($filters['type']??'')===$type)>{{ ucfirst($type) }}</option>@endforeach</select></label>
        <label><span>Status</span><select name="status"><option value="">All statuses</option>@foreach(['draft','confirmed','revoked'] as $status)<option value="{{ $status }}" @selected(($filters['status']??'')===$status)>{{ ucfirst($status) }}</option>@endforeach</select></label>
        <button>Apply filters</button>
    </form>
</section>
<section class="scroll">
    @include('partner-certificates.table', ['admin'=>true])
    {{ $rows->links() }}
</section>
@endsection
