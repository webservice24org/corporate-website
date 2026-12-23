@extends('buyer.layout')
@section('content')
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<div class="pc-tools"><div><h1>My certificates</h1><p class="pc-muted">Certificates confirmed by Super Admin for your approved businesses.</p></div><a class="pc-button secondary" href="{{ route('buyer.dashboard') }}">Dashboard</a></div>
<section class="scroll">@include('partner-certificates.table',['admin'=>false]){{ $rows->links() }}</section>
@endsection
