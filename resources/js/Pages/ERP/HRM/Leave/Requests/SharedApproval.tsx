import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export type LeaveIntegration = { required: boolean; state: string; request_url: string | null; can_submit: boolean; cancellation_url?: string | null; native_state?: string };

export default function SharedApproval({ leaveId, contentRevision, integration }: { leaveId: number; contentRevision: number; integration: LeaveIntegration }) {
    const form = useForm({ content_revision: contentRevision, key: crypto.randomUUID() });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`/erp/leave/requests/${leaveId}/submit-shared`, { preserveScroll: true });
    }

    if (!integration.required) return null;

    return <section className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50 p-5 text-sm text-indigo-950 dark:border-indigo-800 dark:bg-slate-900 dark:text-indigo-100">
        <h2 className="font-semibold">Shared leave approval · {integration.state.replaceAll('_', ' ')}</h2>
        <p>Leave remains pending and reserved until the final review step. Reviewers decide through their approval inbox.</p>
        {integration.state === 'approved' && <p>{integration.native_state === 'cancelled' ? 'Native leave is cancelled. The original approval remains historical; cancellation evidence is available to its authorized participants.' : 'An independently approved cancellation proposal can be explicitly applied from its cancellation workspace.'}</p>}
        {integration.cancellation_url && <Link className="inline-block font-medium underline" href={integration.cancellation_url}>Request or open cancellation review</Link>}
        {integration.can_submit && <form onSubmit={submit}>
            <button disabled={form.processing} className="rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white disabled:opacity-50">Submit to shared review</button>
            <p className="mt-2">Keep this page open to retry the same submission safely.</p>
            {Object.values(form.errors).map((error, index) => <p className="mt-2 text-red-700 dark:text-red-300" role="alert" key={index}>{error}</p>)}
        </form>}
        {integration.request_url && <Link className="inline-block font-medium underline" href={integration.request_url}>Open shared review and decision history</Link>}
    </section>;
}
