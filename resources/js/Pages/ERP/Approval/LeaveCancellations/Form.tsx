import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { base, button, Errors, Frame, input, panel } from './Shared';
import type { Context } from './Shared';

type Props = Context & { source: { id: number; native_revision: number; start_date: string; end_date: string; total_days: string }; reviewers: { id: number; name: string }[] };

export default function Form(props: Props) {
    const form = useForm({ company_id: props.company?.id ?? 0, leave_id: props.source.id, native_revision: props.source.native_revision, reviewer_id: '', reason: '', key: crypto.randomUUID() });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(base, { preserveScroll: true });
    }

    return <Frame context={props} title={`Request cancellation review · leave #${props.source.id}`}>
        <section className={panel}><h2 className="font-semibold">Approved source leave</h2><p className="mt-2 text-sm">{props.source.start_date} to {props.source.end_date} · {props.source.total_days} day(s) · native revision {props.source.native_revision}</p><p className="mt-2 text-sm text-slate-500">Original approval and native evidence are checked again before the proposal is recorded.</p></section>
        <form onSubmit={submit} className={`${panel} space-y-5`}>
            <Errors errors={form.errors} />
            <label className="block text-sm font-medium">Independent reviewer
                <select className={input} required value={form.data.reviewer_id} onChange={event => form.setData('reviewer_id', event.target.value)}>
                    <option value="">Select reviewer</option>
                    {props.reviewers.map(user => <option key={user.id} value={user.id}>{user.name} · #{user.id}</option>)}
                </select>
            </label>
            <p className="text-sm text-slate-500">The requester, original leave maker/editor and employee are excluded. Up to 200 active company users are considered for this picker. Server checks also apply when saving.</p>
            {props.reviewers.length === 0 && <p role="alert" className="text-sm text-amber-800 dark:text-amber-300">No eligible independent reviewer is available. Grant the required permissions to an active company employee before continuing.</p>}
            <label className="block text-sm font-medium">Cancellation justification<textarea className={input} required maxLength={2000} rows={4} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label>
            <p className="text-sm text-slate-500">The source, reviewer and justification become immutable. Withdraw and create a new proposal if they need to change. Keep this page open to retry the same command safely.</p>
            <button className={button} disabled={form.processing || props.reviewers.length === 0}>Create draft proposal</button>
        </form>
    </Frame>;
}
