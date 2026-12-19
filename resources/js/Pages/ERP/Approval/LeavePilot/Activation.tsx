import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Props = {
    companyId: number;
    activation: { state: 'enabled' | 'disabled'; revision: number } | null;
    problem: string | null;
    pilotRevision: number;
    bindingHash: string;
    current: boolean;
    canPublish: boolean;
    independent: boolean;
};

export default function Activation(props: Props) {
    const activate = useForm({ company_id: props.companyId, revision: props.activation?.revision ?? 0, pilot_revision: props.pilotRevision, hash: props.bindingHash, reason: '' });
    const pause = useForm({ company_id: props.companyId, revision: props.activation?.revision ?? 0, reason: '' });
    const enabled = props.activation?.state === 'enabled';
    const canActivate = Boolean(props.activation && !enabled && props.current && props.independent && props.canPublish);

    function submit(event: FormEvent) {
        event.preventDefault();
        if (canActivate) activate.post('/erp/approval-leave-pilot/activate', { preserveScroll: true });
    }

    function stop(event: FormEvent) {
        event.preventDefault();
        if (enabled && props.canPublish) pause.post('/erp/approval-leave-pilot/pause', { preserveScroll: true });
    }

    return <section className="space-y-4 rounded-xl border border-indigo-200 bg-indigo-50 p-5 text-slate-950 dark:border-indigo-800 dark:bg-slate-900 dark:text-slate-100">
        <h2 className="font-semibold">Live leave integration · {props.problem ? 'evidence blocked' : enabled ? 'active for new requests' : 'off for new requests'}</h2>
        <p className="text-sm">Activation requires a different user from the preparer, workflow publication permission and current bindings. Resolve pending unmanaged leave first. Activated requests use shared approval permanently, including after enrollment is paused.</p>
        <p className="text-sm">This pilot supports submission, sequential approval, rejection and cancellation while pending. Cancellation after final shared approval and return/amendment remain guarded until their dedicated workflow is implemented.</p>
        {props.problem && <p role="alert" className="text-sm text-red-700 dark:text-red-300">{props.problem}</p>}
        {!enabled && props.canPublish && !props.independent && <p className="text-sm">Sign in as a different eligible configuration publisher to activate this preparation.</p>}
        {canActivate && <form onSubmit={submit} className="space-y-3">
            <label className="block text-sm">Independent activation reason<textarea required maxLength={2000} className="mt-1 block w-full rounded-lg border-slate-300 bg-transparent" value={activate.data.reason} onChange={event => activate.setData('reason', event.target.value)} /></label>
            {Object.values(activate.errors).map((error, index) => <p key={index} role="alert" className="text-sm text-red-700 dark:text-red-300">{error}</p>)}
            <button disabled={activate.processing} className="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Activate for new leave requests</button>
        </form>}
        {enabled && props.canPublish && <form onSubmit={stop} className="space-y-3">
            <label className="block text-sm">Pause reason<textarea required maxLength={2000} className="mt-1 block w-full rounded-lg border-slate-300 bg-transparent" value={pause.data.reason} onChange={event => pause.setData('reason', event.target.value)} /></label>
            {Object.values(pause.errors).map((error, index) => <p key={index} role="alert" className="text-sm text-red-700 dark:text-red-300">{error}</p>)}
            <button disabled={pause.processing} className="rounded-lg border border-indigo-400 px-4 py-2 text-sm font-semibold disabled:opacity-50">Pause new enrollment</button>
        </form>}
    </section>;
}
