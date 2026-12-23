@extends('buyer.layout')
@section('content')
<link rel="stylesheet" href="{{ asset('css/partner-certificates.css') }}">
<div class="pc-tools"><div><h1>New certificate</h1><p class="pc-muted">Choose the approved CRM business that should receive it.</p></div><a class="pc-button secondary" href="{{ route('erp.partner-certificates.index') }}">All certificates</a></div>
<section>
    @include('partner-certificates.selector', ['action'=>route('erp.partner-certificates.create'),'search'=>true])
</section>
@if($company)
<section>
    <div class="pc-tools"><h2>{{ ucfirst($type) }} recipient</h2><a href="{{ route('erp.partner-certificates.template',['company_id'=>$company->id,'type'=>$type]) }}">{{ $template ? 'Edit reusable template' : 'Set up reusable template' }}</a></div>
    @if(!$template)<p class="pc-muted">No saved template yet. A draft will start with the default design; add the logo and signature before confirmation.</p>@endif
    @if($more)<p class="pc-muted">Showing the first 150 results. Narrow your search to find another business.</p>@endif
    <form action="{{ route('erp.partner-certificates.store') }}" method="post">
        @csrf
        <input type="hidden" name="company_id" value="{{ $company->id }}"><input type="hidden" name="type" value="{{ $type }}">
        <label>Approved {{ $type }}<select name="partner_id" required>
            <option value="">Select business by name or code</option>
            @foreach($partners as $p)
                <option value="{{ $p->id }}" @selected((string)old('partner_id')===(string)$p->id)>{{ $type==='depot'?$p->name:$p->business_name }} · {{ $p->{$type.'_code'} ?: '#'.$p->id }}</option>
            @endforeach
        </select></label>
        @if($partners->isEmpty())<p class="pc-muted">No active approved {{ $type }} with a linked login matches this search.</p>@endif
        <div class="pc-form-grid">
            <label><span>Valid from</span><input type="date" name="valid_from" value="{{ old('valid_from',now($company->timezone ?: config('app.timezone'))->toDateString()) }}" required></label>
            <label><span>Valid until</span><input type="date" name="valid_until" value="{{ old('valid_until',now($company->timezone ?: config('app.timezone'))->addYear()->toDateString()) }}" required></label>
        </div>
        <p class="pc-muted">The recipient's official CRM name is used automatically. The draft is private until confirmed.</p>
        <button @disabled($partners->isEmpty())>Create draft & preview</button>
    </form>
</section>
@else<section>No active company is available.</section>@endif
@endsection
