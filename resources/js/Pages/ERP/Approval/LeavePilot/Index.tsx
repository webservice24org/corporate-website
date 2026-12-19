import { Head, Link, router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import ERPLayout from '@/Layouts/erp-layout';
import Activation from './Activation';

type Company = { id: number; code: string; name: string };
type Pilot = { id: number; version_id: number; state: 'prepared' | 'withdrawn'; revision: number; history_verified: boolean; prepared_by: number; binding_hash: string };
type Preview = { version_id: number; hash: string; step_count: number; reviewer_count: number; from: string; until: string | null };
type Props = {
    companies: Company[];
    company: Company | null;
    versions: { id: number; number: number; definition_id: number; from: string; until: string | null }[];
    selectedVersionId: number | null;
    pilot: Pilot | null;
    preview: Preview | null;
    problem: string | null;
    history: { revision: number; action: string; actor_id: number; reason: string; occurred_at: string }[];
    status: 'not_prepared' | 'prepared_current' | 'stale' | 'withdrawn' | 'evidence_invalid';
    canManage: boolean;
    activationAvailable: boolean;
    activation: { state: 'enabled' | 'disabled'; revision: number } | null;
    activationProblem: string | null;
    canPublish: boolean;
    independentActivator: boolean;
};

const base = '/erp/approval-leave-pilot';
const panel = 'rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900';
const input = 'mt-2 block w-full rounded-lg border-slate-300 bg-transparent dark:border-slate-600';
const button = 'rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50';
const labels: Record<Props['status'], string> = {
    not_prepared: 'Preparation not started',
    prepared_current: 'Prepared evidence matches current bindings',
    stale: 'Preparation requires a fresh review',
    withdrawn: 'Preparation withdrawn',
    evidence_invalid: 'Stored evidence requires investigation',
};

export default function Index(props: Props) {
    const { company, pilot, preview } = props;

    return (
        <ERPLayout>
            <Head title="Leave approval pilot preparation" />
            <div className="mx-auto max-w-6xl space-y-6">
                <header>
                    <p className="text-sm font-medium text-indigo-600">Approval integration · 7.6B2</p>
                    <h1 className="mt-1 text-2xl font-semibold">Leave approval pilot preparation</h1>
                    <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">Capture a published workflow and its reviewer bindings before the native adapter is connected.</p>
                </header>

                <section role="status" className="rounded-xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-950">
                    <h2 className="font-semibold">Preparation and live activation are separate decisions</h2>
                    <p className="mt-1">Preparing bindings does not change native leave processing. A separate independent activation enables shared review for newly created leave requests. Current activation is shown below.</p>
                </section>

                <section className={`${panel} grid gap-5 md:grid-cols-2`}>
                    <label className="text-sm font-medium">
                        Company
                        <select className={input} value={company?.id ?? ''} onChange={event => router.get(base, event.target.value ? { company_id: event.target.value } : {})}>
                            <option value="">Select company</option>
                            {props.companies.map(row => <option key={row.id} value={row.id}>{row.code} — {row.name}</option>)}
                        </select>
                    </label>
                    <label className="text-sm font-medium">
                        Published workflow version
                        <select className={input} disabled={!company} value={props.selectedVersionId ?? ''} onChange={event => company && router.get(base, { company_id: company.id, ...(event.target.value ? { version_id: event.target.value } : {}) })}>
                            <option value="">Select a published version</option>
                            {props.selectedVersionId && !props.versions.some(row => row.id === props.selectedVersionId) && <option value={props.selectedVersionId}>Stored version #{props.selectedVersionId} · currently unavailable</option>}
                            {props.versions.map(row => <option key={row.id} value={row.id}>Definition #{row.definition_id} · v{row.number} · {row.from} to {row.until ?? 'open ended'}</option>)}
                        </select>
                    </label>
                    {company && props.versions.length === 0 && <p className="text-sm text-slate-600 md:col-span-2 dark:text-slate-300">No published versions from enabled leave workflows are available. Publish and enable a workflow in administration first.</p>}
                </section>

                {company && <section className={panel}>
                    <h2 className="font-semibold">{labels[props.status]}</h2>
                    <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">{pilot ? `Stored version #${pilot.version_id} · revision ${pilot.revision}.` : 'No pilot evidence has been saved for this company.'} Current bindings are checked again whenever you prepare.</p>
                    {props.problem && <p role="alert" className="mt-3 text-sm text-red-700 dark:text-red-300">{props.problem}</p>}
                </section>}

                {company && preview && <section className={panel}>
                    <h2 className="font-semibold">Current preview · version #{preview.version_id}</h2>
                    <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                        <div><dt className="text-slate-500">Sequential steps</dt><dd className="mt-1 font-semibold">{preview.step_count}</dd></div>
                        <div><dt className="text-slate-500">Eligible configured reviewers</dt><dd className="mt-1 font-semibold">{preview.reviewer_count}</dd></div>
                        <div><dt className="text-slate-500">Business-date window</dt><dd className="mt-1">{preview.from} to {preview.until ?? 'open ended'}</dd></div>
                    </dl>
                    <p className="mt-4 text-sm text-slate-600 dark:text-slate-300">Employee, maker and editor exclusions will still be evaluated separately for each actual leave request. This preview does not prove that every request can resolve a reviewer.</p>
                </section>}

                {company && <Activation
                    key={`${company.id}:${props.activation?.revision ?? 0}:${pilot?.revision ?? 0}:${props.status}`}
                    companyId={company.id}
                    activation={props.activation}
                    problem={props.activationProblem}
                    pilotRevision={pilot?.revision ?? 0}
                    bindingHash={pilot?.binding_hash ?? ''}
                    current={props.status === 'prepared_current'}
                    canPublish={props.canPublish}
                    independent={props.independentActivator}
                />}

                {company && props.canManage && <Actions key={`${company.id}:${pilot?.revision ?? 0}:${preview?.hash ?? ''}`} companyId={company.id} pilot={pilot} preview={preview} />}

                {props.history.length > 0 && <section className={`${panel} overflow-x-auto`}>
                    <h2 className="font-semibold">Recent preparation history</h2>
                    <p className="mt-1 text-sm text-slate-500">Latest 20 events. Earlier events remain stored and are included in integrity checks.</p>
                    <table className="mt-4 w-full text-left text-sm">
                        <caption className="sr-only">Leave pilot preparation events</caption>
                        <thead><tr>{['Revision', 'Action', 'Actor', 'Reason', 'Recorded at'].map(label => <th scope="col" key={label} className="p-3">{label}</th>)}</tr></thead>
                        <tbody>{props.history.map(event => <tr key={event.revision} className="border-t border-slate-200 dark:border-slate-700">
                            <td className="p-3">{event.revision}</td><td className="p-3">{event.action}</td><td className="p-3">User #{event.actor_id}</td><td className="max-w-md break-words p-3">{event.reason}</td><td className="whitespace-nowrap p-3">{event.occurred_at}</td>
                        </tr>)}</tbody>
                    </table>
                </section>}

                <Link className="inline-block text-sm text-indigo-600 underline" href={company ? `/erp/approval-workflows?company_id=${company.id}` : '/erp/approval-workflows'}>Workflow administration</Link>
            </div>
        </ERPLayout>
    );
}

function Actions({ companyId, pilot, preview }: { companyId: number; pilot: Pilot | null; preview: Preview | null }) {
    const form = useForm({ company_id: companyId, version_id: preview?.version_id ?? 0, revision: pilot?.revision ?? 0, hash: preview?.hash ?? '', reason: '' });
    const withdrawal = useForm({ company_id: companyId, revision: pilot?.revision ?? 0, reason: '' });
    const historyValid = !pilot || pilot.history_verified;

    function prepare(event: FormEvent) {
        event.preventDefault();
        if (preview && historyValid) form.post(`${base}/prepare`, { preserveScroll: true });
    }

    function withdraw(event: FormEvent) {
        event.preventDefault();
        if (pilot?.state === 'prepared' && historyValid) withdrawal.post(`${base}/withdraw`, { preserveScroll: true });
    }

    return <div className="grid gap-5 lg:grid-cols-2">
        <form onSubmit={prepare} className={`${panel} space-y-4`}>
            <h2 className="font-semibold">Prepare reviewed bindings</h2>
            <label className="block text-sm">Preparation reason<textarea className={input} required maxLength={2000} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label>
            <button type="submit" className={button} disabled={!preview || !historyValid || form.processing}>Save preparation</button>
            {Object.values(form.errors).map((error, index) => <p role="alert" key={index} className="text-sm text-red-700 dark:text-red-300">{error}</p>)}
        </form>
        {pilot?.state === 'prepared' && <form onSubmit={withdraw} className={`${panel} space-y-4`}>
            <h2 className="font-semibold">Withdraw preparation</h2>
            <label className="block text-sm">Withdrawal reason<textarea className={input} required maxLength={2000} value={withdrawal.data.reason} onChange={event => withdrawal.setData('reason', event.target.value)} /></label>
            <button type="submit" className="rounded-lg border border-slate-300 px-4 py-2 text-sm disabled:opacity-50 dark:border-slate-600" disabled={!historyValid || withdrawal.processing}>Withdraw preparation</button>
            {Object.values(withdrawal.errors).map((error, index) => <p role="alert" key={index} className="text-sm text-red-700 dark:text-red-300">{error}</p>)}
        </form>}
    </div>;
}
