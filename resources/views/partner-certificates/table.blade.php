@php($certService = app(\App\Services\Storefront\PartnerCertificates::class))
<table>
    <thead><tr><th>Certificate / recipient</th><th>Company</th><th>Valid from – until</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        @php($status = $certService->status($row))
        <tr>
            <td><strong>{{ $row->recipient_name }}</strong><div class="pc-muted">{{ $row->number }} · {{ ucfirst($row->partner_type) }}</div></td>
            <td>{{ $row->company_name }}</td>
            <td>{{ $row->valid_from->format('d M Y') }} – {{ $row->valid_until->format('d M Y') }}</td>
            <td><span class="pc-status {{ $status }}">{{ ucfirst($status) }}</span></td>
            <td class="pc-table-actions"><a href="{{ $admin ? route('erp.partner-certificates.show',$row->id) : route('buyer.partner-certificates.print',$row->id) }}">{{ $admin ? 'View' : 'View / print' }}</a></td>
        </tr>
    @empty
        <tr><td colspan="5">No certificates found.</td></tr>
    @endforelse
    </tbody>
</table>
