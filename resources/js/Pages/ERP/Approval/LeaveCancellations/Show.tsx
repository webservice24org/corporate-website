import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { button, Errors, Frame, input, panel, stateLabel } from './Shared';
import type { Context } from './Shared';

type Cancellation = { id: number; leave_request_id: number; state: string; revision: number; maker_id: number; reviewer_id: number; reason: string; total_days: string };
type Props = Context & {
    cancellation: Cancellation;
    events: { revision: number; actor_id: number; action: string; reason: string | null; occurred_at: string }[];
    sourceIssue: string | null;
    reviewerIssue: string | null;
    canSubmit: boolean;
    canWithdraw: boolean;
    canApprove: boolean;
    canReject: boolean;
    canPost: boolean;
    application: { receipt_id: number; native_event_id: number; released_days: string; attendance_reversed: number; attendance_preserved: number; posted_by: number; posted_at: string } | null;
};

export default function Show(props: Props) {
    const row = props.cancellation;
    const active = ['draft', 'pending', 'approved'].includes(row.state);
    const blocked = Boolean(props.sourceIssue || props.reviewerIssue);
    const actions = [props.canSubmit, props.canApprove, props.canReject, props.canPost, props.canWithdraw];
    const actionKey = actions.map(allowed => allowed ? '1' : '0').join('');

    return <Frame context={props} title={`Cancellation proposal #${row.id}`}>
        <section className={`${panel} space-y-4`}>
            <div className="grid gap-4 text-sm sm:grid-cols-3"><div><p className="text-slate-500">Review state</p><p className="mt-1 font-semibold">{stateLabel(row.state)}</p></div><div><p className="text-slate-500">Bound source</p><p className="mt-1">Leave #{row.leave_request_id} · {row.total_days} day(s)</p></div><div><p className="text-slate-500">Evidence revision</p><p className="mt-1">{row.revision}</p></div></div>
            <p className="text-sm">Requester: user #{row.maker_id} · Selected reviewer: user #{row.reviewer_id}</p>
            <div><h2 className="text-sm font-semibold">Original cancellation justification</h2><p className="mt-2 whitespace-pre-wrap break-words text-sm">{row.reason}</p></div>
            <Link className="inline-block text-sm font-medium text-indigo-700 underline dark:text-indigo-300" href={`/erp/leave/requests/${row.leave_request_id}`}>Inspect native leave and authorized attachment</Link>
        </section>
        {active && blocked && <aside role="alert" className="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
            <h2 className="font-semibold">This proposal cannot progress</h2>
            {props.sourceIssue && <p>{props.sourceIssue}</p>}
            {props.reviewerIssue && <p>{props.reviewerIssue}</p>}
            <p>The requester can withdraw it with a reason if they still have permission. This closes the proposal and leaves the original leave, balance and attendance intact.</p>
            {props.canReject && <p>You can reject this pending proposal without changing the original leave.</p>}
        </aside>}
        {active && !blocked && <p className="text-sm text-slate-600 dark:text-slate-300">The approved leave and selected reviewer match the captured evidence. Both are checked again before submitting, approving or applying this proposal.</p>}
        {actions.some(Boolean) && <Decision key={`${row.id}:${row.revision}:${actionKey}`} {...props} />}
        {row.state === 'approved' && <p className={`${panel} text-sm`}>Independent cancellation review is approved. Original leave, used balance and attendance remain unchanged until an authorized participant explicitly applies this approved proposal.</p>}
        {props.application && <section className={`${panel} space-y-3`}>
            <h2 className="font-semibold">Cancellation application verified</h2>
            <p className="text-sm">Receipt #{props.application.receipt_id} · native cancellation event #{props.application.native_event_id}</p>
            <p className="text-sm">At application: {props.application.released_days} used day(s) released; {props.application.attendance_reversed} eligible attendance row(s) reversed; {props.application.attendance_preserved} protected or unrelated row(s) preserved.</p>
            <p className="text-sm">Applied by user #{props.application.posted_by} · <time>{props.application.posted_at}</time></p>
            <p className="text-sm text-slate-500">These are recorded application results. Later leave, punches or manual corrections can change current balances and attendance.</p>
        </section>}
        <section className={panel}><h2 className="font-semibold">Review history</h2><ol className="mt-4 space-y-4">{props.events.map(event => <li key={event.revision} className="border-l-2 border-indigo-200 pl-4 text-sm"><strong>{event.revision}. {event.action} · User #{event.actor_id}</strong><p className="mt-1 text-slate-500"><time>{event.occurred_at}</time></p>{event.reason && <p className="mt-1 whitespace-pre-wrap break-words">{event.reason}</p>}</li>)}</ol></section>
    </Frame>;
}

function Decision(props: Props) {
    const options = [
        ...(props.canSubmit ? [{ value: 'submit', label: 'Submit for independent review' }] : []),
        ...(props.canApprove ? [{ value: 'approve', label: 'Approve cancellation proposal' }] : []),
        ...(props.canReject ? [{ value: 'reject', label: 'Reject cancellation proposal' }] : []),
        ...(props.canPost ? [{ value: 'post', label: 'Apply approved cancellation' }] : []),
        ...(props.canWithdraw ? [{ value: 'withdraw', label: 'Withdraw my proposal' }] : []),
    ];
    const form = useForm({ company_id: props.company?.id ?? 0, revision: props.cancellation.revision, action: options[0]?.value ?? '', key: crypto.randomUUID(), reason: '' });
    const reasonRequired = ['reject', 'withdraw'].includes(form.data.action);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(`/erp/leave-cancellations/${props.cancellation.id}`, { preserveScroll: true });
    }

    return <form onSubmit={submit} className={`${panel} space-y-4`}>
        <h2 className="font-semibold">Record review action</h2>
        <Errors errors={form.errors} />
        <label className="block text-sm">Action<select className={input} value={form.data.action} onChange={event => form.setData('action', event.target.value)}>{options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}</select></label>
        <label className="block text-sm">{form.data.action === 'post' ? 'Application note' : 'Decision reason'} {reasonRequired ? '(required)' : '(optional)'}<textarea className={input} maxLength={2000} required={reasonRequired} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label>
        {form.data.action === 'post' && <p className="text-sm text-amber-800 dark:text-amber-300">This applies the independently approved justification above. It releases used leave and reverses eligible attendance in one transaction. Keep this page open to retry the same command safely.</p>}
        <button className={button} disabled={form.processing}>Record review action</button>
    </form>;
}
