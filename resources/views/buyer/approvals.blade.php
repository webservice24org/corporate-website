@extends('buyer.layout')

@section('content')
<a href="/erp/dashboard">ERP dashboard</a>
<h1>Buyer approvals</h1>
@if(isset($filter['type'], $filter['target_id']))
    <p><a href="/erp/crm/{{ $filter['type'] }}s/{{ $filter['target_id'] }}">Back to {{ ucfirst($filter['type']) }} #{{ $filter['target_id'] }}</a></p>
@endif

@forelse($rows as $row)
    <section>
        <h2>#{{ $row->id }} · {{ ucfirst($row->type) }} #{{ $row->target_id }} · {{ ucfirst($row->status) }}</h2>
        @if(!empty($row->profile_changes['after']))
            <div class="scroll">
                <table>
                    <tr><th>Field</th><th>Current at submission</th><th>Requested</th></tr>
                    @foreach($row->profile_changes['after'] as $field => $value)
                        <tr><td>{{ ucfirst(str_replace('_',' ',$field)) }}</td><td>{{ $row->profile_changes['before'][$field] ?? '' }}</td><td>{{ $value }}</td></tr>
                    @endforeach
                </table>
            </div>
        @endif
        @if($row->requested_document)
            <div class="document-group">
                <h3>{{ \App\Http\Controllers\Frontend\BuyerPortalController::DOCUMENT_TYPES[$row->requested_document['document_type'] ?? 'other'] ?? 'Other' }}</h3>
                <p>{{ $row->requested_document['title'] ?? 'Uploaded document' }}</p>
                <p>{{ $row->requested_document['original_name'] }}</p>
                <p style="white-space:pre-wrap">{{ $row->requested_document['notes'] ?? '' }}</p>
                <a href="/erp/buyer-approvals/{{ $row->id }}/document">Download submitted document</a>
            </div>
        @endif
        @if($row->status === 'pending')
            <form method="post" action="/erp/buyer-approvals/{{ $row->id }}">
                @csrf
                <label>Review note<textarea required name="note" maxlength="1000"></textarea></label>
                <button name="decision" value="approved">Approve</button>
                <button class="secondary" name="decision" value="rejected">Reject</button>
            </form>
        @else
            <p>{{ $row->review_note }}</p>
        @endif
    </section>
@empty
    <section>No change requests found.</section>
@endforelse
{{ $rows->links() }}
<h2>Invoice notification history (all buyers)</h2>
@forelse($notices as $n)
    <section>
        <strong>Invoice #{{ $n->invoice_id }}</strong>
        <p style="white-space:pre-wrap">{{ $n->note }}</p>
        <p>Email: {{ $n->email_status }} · SMS: {{ $n->sms_status }}</p>
    </section>
@empty
    <p>No invoice notifications recorded.</p>
@endforelse
{{ $notices->links() }}
@endsection
