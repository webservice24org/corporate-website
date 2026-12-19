import { Head, Link, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import ERPLayout from '@/Layouts/erp-layout';

export type Context = { companies: { id: number; code: string; name: string }[]; company: { id: number; code: string; name: string } | null };
export const base = '/erp/leave-cancellations';
export const panel = 'rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900';
export const input = 'mt-2 block w-full rounded-lg border-slate-300 bg-transparent dark:border-slate-600';
export const button = 'rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50';

export function stateLabel(state: string): string {
    return state === 'posted' ? 'Cancellation applied' : state === 'approved' ? 'Approved for cancellation · awaiting application' : state.replaceAll('_', ' ');
}

export function Frame({ context, title, children }: { context: Context; title: string; children: ReactNode }) {
    return <ERPLayout>
        <Head title={title} />
        <div className="mx-auto max-w-6xl space-y-6">
            <header>
                <p className="text-xs font-semibold uppercase tracking-widest text-indigo-600">Leave approval · cancellation review</p>
                <h1 className="mt-2 text-2xl font-semibold">{title}</h1>
                <nav aria-label="Cancellation navigation" className="mt-3 flex flex-wrap gap-4 text-sm">
                    <Link className="text-indigo-700 underline dark:text-indigo-300" href={context.company ? `${base}?company_id=${context.company.id}` : base}>My cancellation requests</Link>
                    <Link className="text-indigo-700 underline dark:text-indigo-300" href={context.company ? `/erp/leave/requests?company_id=${context.company.id}` : '/erp/leave/requests'}>Native leave register</Link>
                </nav>
            </header>
            <aside role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                <strong>Review and application are separate steps</strong>
                <p className="mt-1">Approving a proposal leaves native leave unchanged. Applying an approved proposal releases its used balance and reverses eligible attendance atomically. Original approval history is retained.</p>
            </aside>
            <label className={`${panel} block text-sm font-medium`}>Company
                <select className={input} value={context.company?.id ?? ''} onChange={event => router.get(base, event.target.value ? { company_id: event.target.value } : {})}>
                    <option value="">Select company</option>
                    {context.companies.map(company => <option key={company.id} value={company.id}>{company.code} — {company.name}</option>)}
                </select>
            </label>
            {children}
        </div>
    </ERPLayout>;
}

export function Errors({ errors }: { errors: object }) {
    const values = Object.values(errors).filter((value): value is string => typeof value === 'string');

    return values.length > 0 ? <ul role="alert" className="space-y-1 rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800">{values.map((value, index) => <li key={index}>{value}</li>)}</ul> : null;
}
