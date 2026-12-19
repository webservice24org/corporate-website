import { Head, Link, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import ERPLayout from '@/Layouts/erp-layout';
import type { PageProps } from '@/types';
import type { Context, Pagination } from './types';

export function Frame({ context, title, children }: { context: Context; title: string; children: ReactNode }) {
    const user = usePage<PageProps>().props.auth.user;
    const can = (permission: string) => Boolean(user?.is_super_admin || user?.permissions.includes(permission));
    const suffix = context.company ? `?company_id=${context.company.id}` : '';
    return (
        <ERPLayout>
            <Head title={title} />
            <div className="mx-auto max-w-7xl space-y-6">
                <header className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p className="text-xs font-semibold uppercase tracking-widest text-indigo-600">Approval workspace</p>
                    <h1 className="mt-2 text-2xl font-semibold">{title}</h1>
                    <nav aria-label="Approval navigation" className="mt-4 flex flex-wrap gap-4 text-sm font-medium">
                        {can('erp.approval-workflows.view') && <Link className="text-indigo-700 underline" href={`/erp/approval-workflows${suffix}`}>Workflow administration</Link>}
                        {can('erp.approval-inbox.view') && <Link className="text-indigo-700 underline" href={`/erp/approvals${suffix}`}>My approval inbox</Link>}
                    </nav>
                </header>
                <label className="block rounded-xl border bg-white p-4 text-sm font-medium">
                    Company
                    <select className="mt-2 block w-full rounded-lg border-slate-300" value={context.company?.id ?? ''} onChange={event => router.get(window.location.pathname.startsWith('/erp/approvals') ? '/erp/approvals' : '/erp/approval-workflows', event.target.value ? { company_id: Number(event.target.value) } : {})}>
                        <option value="">Select company</option>
                        {context.companies.map(company => <option key={company.id} value={company.id}>{company.code} — {company.name}</option>)}
                    </select>
                </label>
                {children}
            </div>
        </ERPLayout>
    );
}

export function Errors({ errors }: { errors: object }) {
    const entries = Object.entries(errors).filter((entry): entry is [string, string] => typeof entry[1] === 'string');
    return entries.length > 0 ? <ul role="alert" className="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-800">{entries.map(([field, message]) => <li key={field}>{message}</li>)}</ul> : null;
}

export function Pages({ pagination }: { pagination: Pagination }) {
    return pagination ? <nav aria-label="Result pages" className="flex items-center justify-between gap-4 text-sm"><span>Page {pagination.page}</span><div className="flex gap-4">{pagination.previous && <Link className="underline" href={pagination.previous}>Previous</Link>}{pagination.next && <Link className="underline" href={pagination.next}>Next</Link>}</div></nav> : null;
}
