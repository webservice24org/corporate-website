@extends('buyer.layout')
@section('content')
<div class="document-heading"><div><h1>My agreements</h1><p class="muted">Published agreements for your approved businesses.</p></div><a href="{{ route('buyer.dashboard') }}">Dashboard</a></div>
<section>
    @include('partner-agreements.table',['rows'=>$rows])
    {{ $rows->links() }}
</section>
@endsection
