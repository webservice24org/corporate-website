import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Errors, Frame, Pages } from '../Shared';
import type { Context, Definition, Event, Pagination, Version } from '../types';

export default function Show(props: Context & { definition: Definition; versions: Version[]; events: Event[]; historyPagination: Pagination; problem: string | null; canManage: boolean; canPublish: boolean }) {
    return (
        <Frame context={props} title={props.definition.name}>
            <section className="space-y-3 rounded-xl border bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-center justify-between gap-3"><p className="text-sm text-slate-600">{props.definition.code} · Revision {props.definition.revision} · {props.definition.enabled ? 'Enabled' : 'Disabled'}</p>{props.canManage && <Link className="rounded-lg bg-indigo-700 px-4 py-2 text-sm text-white" href={`/erp/approval-workflows/${props.definition.id}/edit?company_id=${props.company?.id}`}>Create new version</Link>}</div>
                <p className="text-sm text-slate-500">Published policies stay unchanged. Disabling a definition stops new resolutions; existing requests retain their captured policy.</p>
                {props.problem && <p role="alert" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Changes blocked: {props.problem}</p>}
                {props.canManage && <Availability key={props.definition.revision} context={props} definition={props.definition} />}
            </section>
            <section className="space-y-4" aria-label="Workflow versions">
                {props.versions.map(version => <article key={`${version.id}:${props.definition.revision}`} className="space-y-4 rounded-xl border bg-white p-5 shadow-sm"><div className="flex flex-wrap justify-between gap-3"><h2 className="font-semibold">Version {version.version_number} · {version.state}</h2>{props.canManage && version.state === 'draft' && <Link className="text-sm text-indigo-700 underline" href={`/erp/approval-workflows/${props.definition.id}/edit?company_id=${props.company?.id}&version_id=${version.id}`}>Edit draft</Link>}</div><dl className="grid gap-3 text-sm sm:grid-cols-2"><div><dt className="text-slate-500">Effective dates</dt><dd>{version.effective_from} through {version.effective_until ?? 'open-ended'}</dd></div><div><dt className="text-slate-500">Leave-day range</dt><dd>{version.conditions.min_days ?? '0.00'} – {version.conditions.max_days ?? '9999.99'} inclusive</dd></div><div><dt className="text-slate-500">Department scope</dt><dd>{version.conditions.department_ids?.length ? version.conditions.department_ids.map(id => `#${id}`).join(', ') : 'Any department'}</dd></div></dl><ol className="space-y-2">{version.steps.map((step, index) => <li key={index} className="rounded-lg bg-slate-50 p-3 text-sm"><strong>Step {index + 1}: {step.name}</strong><p className="mt-1 text-slate-600">Configured reviewers: {step.user_ids.map(id => `User #${id}`).join(', ') || 'None'}</p></li>)}</ol><p className="break-all font-mono text-xs text-slate-500">Content fingerprint: {version.hash}</p>{props.canPublish && version.state === 'draft' && <Publish context={props} definition={props.definition} version={version} />}</article>)}
            </section>
            <section className="rounded-xl border bg-white p-5"><h2 className="font-semibold">Configuration history</h2><ol className="mt-4 space-y-3">{props.events.map(event => <li key={event.revision} className="border-l-2 border-indigo-200 pl-4 text-sm"><strong>Revision {event.revision} · {event.action.replaceAll('_', ' ')}</strong><p>User #{event.actor_id} · <time>{event.occurred_at}</time></p><p className="mt-1 whitespace-pre-wrap text-slate-600">{event.reason}</p></li>)}</ol><div className="mt-4"><Pages pagination={props.historyPagination} /></div></section>
        </Frame>
    );
}

function Publish({ context, definition, version }: { context: Context; definition: Definition; version: Version }) {
    const form = useForm({ company_id: context.company?.id ?? 0, version_id: version.id, revision: definition.revision, hash: version.hash, reason: '' });
    function submit(event: FormEvent) { event.preventDefault(); form.post(`/erp/approval-workflows/${definition.id}/publish`, { preserveScroll: true }); }
    return <form onSubmit={submit} className="space-y-3 border-t pt-4"><Errors errors={form.errors} /><p className="text-sm text-amber-800">Review dates, conditions and every step before publishing. Reviewers must currently be eligible; publication does not activate a live source.</p><label className="block text-sm font-medium">Publication reason<textarea required maxLength={2000} className="mt-1 block w-full rounded-lg border-slate-300" value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label><button disabled={form.processing} className="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">Publish reviewed version</button></form>;
}

function Availability({ context, definition }: { context: Context; definition: Definition }) {
    const form = useForm({ company_id: context.company?.id ?? 0, revision: definition.revision, enabled: !definition.enabled, reason: '' });
    function submit(event: FormEvent) { event.preventDefault(); form.post(`/erp/approval-workflows/${definition.id}/enabled`, { preserveScroll: true }); }
    return <form onSubmit={submit} className="space-y-3 border-t pt-4"><Errors errors={form.errors} /><label className="block text-sm font-medium">Reason to {definition.enabled ? 'disable' : 'enable'} this definition<input required maxLength={2000} className="mt-1 block w-full rounded-lg border-slate-300" value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label><button disabled={form.processing} className="rounded-lg border border-slate-300 px-4 py-2 text-sm disabled:opacity-50">{definition.enabled ? 'Disable new resolutions' : 'Enable new resolutions'}</button></form>;
}
