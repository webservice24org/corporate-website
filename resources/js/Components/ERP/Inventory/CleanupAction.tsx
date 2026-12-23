import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { createPortal } from 'react-dom';
import { useAuthorization } from '@/hooks/useAuthorization';

type Target = 'balance' | 'movement' | 'opening' | 'transfer' | 'reorder';
type Operation = 'delete' | 'archive' | 'restore' | 'delete_test';
const descriptions = {
    delete_test: 'Permanently removes an eligible test posting and restores previous stock quantities and weighted-average costs. The audit snapshot is retained. Purchase, sale, reservations, accounting links and later movements are protected.',
    delete: 'The eligible unused record will be permanently deleted. An audit snapshot and your reason will be retained.',
    archive: 'The record will be marked archived for list filtering only. It remains in the stock ledger, accounting, reports and linked documents.',
    restore: 'The record will return to the current list. Stock and accounting will not change.',
};

export function CleanupAction({ type, id, operation, locked, archived, testReference }: {
    type: Target; id: number; operation: Operation; locked?: string; archived?: boolean; testReference?: string;
}) {
    const { isSuperAdmin } = useAuthorization();
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const isTest = operation === 'delete_test';
    const label = isTest ? 'Delete test data' : operation === 'delete' ? (type === 'reorder' ? 'Reset override' : 'Delete') : operation === 'archive' ? 'Archive' : 'Restore';
    if (!isSuperAdmin) return archived ? <span className="text-xs text-slate-500">Archived</span> : null;
    if (locked) return <span className="text-xs text-slate-500" title={locked}>Protected</span>;

    function submit() {
        if (busy || reason.trim().length < 3 || (isTest && confirmation !== 'DELETE TEST DATA')) return;
        setBusy(true); setError('');
        router.post(`/erp/inventory/cleanup/${type}/${id}`, { operation, reason: reason.trim(), ...(isTest ? { confirmation } : {}) }, {
            preserveScroll: true,
            onSuccess: () => { setOpen(false); setReason(''); },
            onError: errors => setError(Object.values(errors).join(' ') || 'Cleanup blocked.'),
            onFinish: () => setBusy(false),
        });
    }
    return <>
        {archived && <span className="mr-2 text-xs text-slate-500">Archived</span>}
        <button type="button" className={`rounded-md border px-3 py-1.5 text-xs font-medium ${(operation === 'delete' || isTest) ? 'text-red-700 dark:text-red-400' : 'text-slate-700 dark:text-slate-200'}`} onClick={() => { setReason(''); setConfirmation(''); setError(''); setOpen(true); }}>{label}</button>
        {open && createPortal(
            <div className="fixed inset-0 z-[120] flex items-center justify-center bg-black/50 p-4" onKeyDown={event => { if (event.key === 'Escape' && !busy) setOpen(false); }}>
                <section role="dialog" aria-modal="true" aria-label={label + ' inventory record'} className="max-h-[90vh] w-full max-w-md space-y-4 overflow-y-auto rounded-xl border bg-white p-5 shadow-xl dark:bg-slate-950">
                    <h2 className="text-lg font-semibold">{label} inventory record #{id}?</h2>
                    <p className="text-sm text-slate-600 dark:text-slate-300">{type === 'reorder' ? 'Delete this warehouse-specific threshold override and return to product defaults. The live report is recalculated; stock and accounting are unchanged.' : descriptions[operation]}</p>
                    {isTest && <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                        <strong>Permanent test deletion.</strong> {testReference ? `This removes the entire posted document ${testReference}, its items and all related IN/OUT movements, not just this row.` : 'This removes the selected unlinked manual adjustment.'} Only use this for data that you personally verified was created for testing. Delete the newest eligible posting first.
                    </p>}
                    <label className="block text-sm font-medium">Reason (required)
                        <textarea autoFocus value={reason} onChange={event => setReason(event.target.value)} disabled={busy} maxLength={1000} rows={3} className="mt-2 w-full rounded-md border bg-transparent p-2" />
                    </label>
                    {isTest && <label className="block text-sm font-medium">Type DELETE TEST DATA to confirm
                        <input value={confirmation} onChange={event => setConfirmation(event.target.value)} disabled={busy} autoComplete="off" className="mt-2 w-full rounded-md border bg-transparent p-2 font-mono" />
                    </label>}
                    {error && <p role="alert" className="rounded-md bg-red-50 p-2 text-sm text-red-700">{error}</p>}
                    <div className="flex justify-end gap-2">
                        <button type="button" disabled={busy} className="rounded-md border px-4 py-2 text-sm" onClick={() => setOpen(false)}>Cancel</button>
                        <button type="button" disabled={busy || reason.trim().length < 3 || (isTest && confirmation !== 'DELETE TEST DATA')} className={`rounded-md ${isTest ? "bg-red-700" : "bg-slate-900"} px-4 py-2 text-sm text-white disabled:opacity-50`} onClick={submit}>{busy ? 'Processing…' : label}</button>
                    </div>
                </section>
            </div>, document.body
        )}
    </>;
}

export function ArchiveFilter() {
    const { url } = usePage();
    const { isSuperAdmin } = useAuthorization();
    const current = new URL(url, 'http://local.invalid');
    const value = current.searchParams.get('cleanup_view') ?? 'all';
    return <div className="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm">
        <label className="flex items-center gap-2">Records
            <select className="rounded-md border bg-transparent p-2" value={value} onChange={event => {
                const query = new URLSearchParams(current.search);
                query.delete('page');
                query.set('cleanup_view', event.target.value);
                router.get(current.pathname + '?' + query.toString(), {}, { preserveScroll: true, replace: true });
            }}>
                <option value="all">All (including archived)</option>
                <option value="current">Current list</option>
                <option value="archived">Archived only</option>
            </select>
        </label>
        <span className="text-slate-500">Archived records remain in accounting and stock history.</span>
        {isSuperAdmin && <Link className="ml-auto underline" href="/erp/inventory/cleanup-history">Cleanup history</Link>}
    </div>;
}

export function CleanupHistoryLink() {
    const { isSuperAdmin } = useAuthorization();
    return isSuperAdmin ? <Link className="text-sm underline" href="/erp/inventory/cleanup-history">Inventory cleanup history</Link> : null;
}
