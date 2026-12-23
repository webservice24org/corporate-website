<div class="scroll"><table>
    <thead><tr><th>Agreement / recipient</th><th>Company</th><th>Effective period</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($rows as $agreement)
        <tr>
            <td><strong>{{ $agreement->recipient_name }}</strong><div class="muted">{{ $agreement->number }} · {{ ucfirst($agreement->partner_type) }}</div></td>
            <td>{{ $agreement->company_name }}</td>
            <td>{{ $agreement->effective_from->format('d M Y') }} – {{ $agreement->effective_until?->format('d M Y') ?? 'As agreed' }}</td>
            <td><div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <a href="{{ route('buyer.partner-agreements.print',$agreement->id) }}">View / print</a>
                <a href="{{ route('buyer.partner-agreements.download',$agreement->id) }}" class="button" style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:7px;background:#4f46e5;color:#fff;text-decoration:none;white-space:nowrap">
                    <span aria-hidden="true">↓</span> Download PDF
                </a>
            </div></td>
        </tr>
    @empty
        <tr><td colspan="4">No published agreements found.</td></tr>
    @endforelse
    </tbody>
</table></div>
