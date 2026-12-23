@extends('buyer.layout')

@section('content')
<h1>Welcome, {{ $user->name }}</h1>
<div class="grid">
    <section>Orders<h2>{{ $orders->total() }}</h2></section>
    <section>Issued invoices<h2>{{ $invoices->total() }}</h2></section>
    <section>Change requests<h2>{{ $requests->total() }}</h2></section>
</div>
@if($user->hasRole('general-customer') && !$user->hasAnyRole(['depot','dealer']))
    <section id="profile">
        <h2>My profile</h2>
        <form method="post" action="/account/dashboard/profile">
            @csrf
            <label>Name<input name="name" required value="{{ $user->name }}"></label>
            <label>Email (login)<input disabled value="{{ $user->email }}"></label>
            <label>Phone<input name="phone" value="{{ $user->profile?->phone }}"></label>
            <label>Address<textarea name="address">{{ $user->profile?->address }}</textarea></label>
            <button>Save profile</button>
        </form>
    </section>
@endif
@include('partner-certificates.dashboard')
@include('partner-agreements.dashboard')
<div id="partners"></div>
@foreach($partners as [$type,$partner])
    <section id="partner-{{ $type }}-{{ $partner->id }}">
        <h2>{{ ucfirst($type) }} · {{ $partner->name ?? $partner->business_name }}</h2>
        <p>Profile changes require Super Admin approval.</p>
        <form method="post" action="/account/dashboard/partner/{{ $type }}/{{ $partner->id }}">
            @csrf
            <div class="grid">
                @foreach(\App\Http\Controllers\Frontend\BuyerPortalController::editableFields($type) as $field => $rule)
                    <label>{{ ucfirst(str_replace('_',' ',$field)) }}
                        <input name="{{ $field }}" value="{{ $partner->$field }}" {{ str_starts_with($rule,'required') ? 'required' : '' }}>
                    </label>
                @endforeach
            </div>
            <button>Submit profile changes</button>
        </form>
    </section>

    <section id="documents-{{ $type }}-{{ $partner->id }}">
        <div class="document-heading">
            <h2>{{ ucfirst($type) }} documents</h2>
            <button type="button" onclick="document.getElementById('upload-{{ $type }}-{{ $partner->id }}').showModal()">Upload / Replace Document</button>
        </div>
        <p>New uploads require approval. Previous versions remain in history.</p>
        @foreach(\App\Http\Controllers\Frontend\BuyerPortalController::DOCUMENT_TYPES as $key => $label)
            <div class="document-group">
                <h3>{{ $label }}</h3>
                @forelse($partner->documents->where('document_type',$key)->sortByDesc('version') as $doc)
                    <div class="document-row">
                        <div><strong>{{ $doc->title ?: $doc->original_name }}</strong>
                            <small>{{ $doc->original_name }} · Version {{ $doc->version }} · {{ $doc->is_current ? 'Current' : 'History' }}</small>
                        </div>
                        <a href="/account/dashboard/partner/{{ $type }}/{{ $partner->id }}/documents/{{ $doc->id }}">Download</a>
                    </div>
                @empty
                    <p class="muted">No approved document yet.</p>
                @endforelse
            </div>
        @endforeach
        @foreach($partner->documents->whereNotIn('document_type', array_keys(\App\Http\Controllers\Frontend\BuyerPortalController::DOCUMENT_TYPES)) as $doc)
            <div class="document-row">
                <div><strong>{{ $doc->title ?: $doc->original_name }}</strong><small>Legacy document · Version {{ $doc->version }}</small></div>
                <a href="/account/dashboard/partner/{{ $type }}/{{ $partner->id }}/documents/{{ $doc->id }}">Download</a>
            </div>
        @endforeach
        <dialog class="document-dialog" id="upload-{{ $type }}-{{ $partner->id }}">
            <h2>Upload / Replace {{ ucfirst($type) }} Document</h2>
            <p class="muted">The current version stays active until Super Admin approves this upload.</p>
            <form method="post" enctype="multipart/form-data" action="/account/dashboard/partner/{{ $type }}/{{ $partner->id }}/documents">
                @csrf
                <label>Document Type *
                    <select name="document_type" required>
                        <option value="">Select document type</option>
                        @foreach(\App\Http\Controllers\Frontend\BuyerPortalController::DOCUMENT_TYPES as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Display Title<input name="title" maxlength="255"></label>
                <label>File *
                    <span class="upload-box">Choose PDF or image<small>PDF, JPG, JPEG, PNG or WEBP. Maximum 5 MB.</small>
                        <input aria-label="Choose PDF or image" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                    </span>
                </label>
                <label>Notes<textarea name="notes" maxlength="5000" rows="4"></textarea></label>
                <div class="document-actions">
                    <button type="button" class="secondary" onclick="this.closest('dialog').close()">Cancel</button>
                    <button type="submit">Submit for approval</button>
                </div>
            </form>
        </dialog>
    </section>
@endforeach

<section id="orders">
    <h2>Order history and tracking</h2>
    <div class="scroll"><table>
        <tr><th>Reference</th><th>Product</th><th>Quantity</th><th>Tracking</th></tr>
        @forelse($orders as $order)
            <tr><td>{{ $order->reference }}</td><td>{{ $order->product_name }}</td><td>{{ $order->quantity }}</td><td><a href="/account/orders/{{ $order->reference }}">View status</a></td></tr>
        @empty
            <tr><td colspan="4">No orders yet.</td></tr>
        @endforelse
    </table></div>
    {{ $orders->links() }}
</section>
<section id="invoices">
    <h2>Invoices</h2>
    @forelse($invoices as $invoice)
        <p><a href="/account/invoices/{{ $invoice->id }}">{{ $invoice->number }}</a> · {{ $invoice->currency_code }} {{ $invoice->grand_total }}</p>
    @empty
        <p>No issued invoices yet.</p>
    @endforelse
    {{ $invoices->links() }}
</section>
<section id="requests">
    <h2>Change requests</h2>
    @forelse($requests as $row)
        <p>#{{ $row->id }} · {{ $row->type }} · {{ $row->document ? 'Document upload' : 'Profile change' }} · <strong>{{ ucfirst($row->status) }}</strong> · {{ $row->review_note }}</p>
    @empty
        <p>No requests yet.</p>
    @endforelse
    {{ $requests->links() }}
</section>
@endsection
