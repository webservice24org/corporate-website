import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Errors, Frame } from '../Shared';
import type { Choice, Context, Definition, Step, Version } from '../types';

const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm';
const panel = 'rounded-xl border bg-white p-5 shadow-sm';

export default function Form(props: Context & { definition: Definition | null; version: Version | null; reviewers: Choice[]; departments: Choice[] }) {
    const form = useForm({
        company_id: props.company?.id ?? 0, code: props.definition?.code ?? '', name: props.definition?.name ?? '', enabled: props.definition?.enabled ?? false,
        revision: props.definition?.revision ?? null, version_id: props.version?.id ?? null,
        effective_from: props.version?.effective_from ?? '', effective_until: props.version?.effective_until ?? '',
        min_days: props.version?.conditions.min_days ?? '0.00', max_days: props.version?.conditions.max_days ?? '9999.99',
        department_ids: props.version?.conditions.department_ids ?? [], steps: props.version?.steps ?? [{ name: 'Independent review', user_ids: [] as number[] }], reason: '',
    });
    function submit(event: FormEvent) {
        event.preventDefault();
        if (props.definition) form.put(`/erp/approval-workflows/${props.definition.id}`);
        else form.post('/erp/approval-workflows');
    }
    function changeStep(index: number, change: Partial<Step>) {
        form.setData('steps', form.data.steps.map((step, position) => position === index ? { ...step, ...change } : step));
    }
    function move(index: number, direction: number) {
        const steps = [...form.data.steps];
        [steps[index], steps[index + direction]] = [steps[index + direction], steps[index]];
        form.setData('steps', steps);
    }
    return (
        <Frame context={props} title={props.version ? 'Edit workflow draft' : props.definition ? 'Create a new version' : 'Create approval workflow'}>
            <form onSubmit={submit} className="space-y-5">
                <Errors errors={form.errors} />
                <section className={`${panel} grid gap-4 sm:grid-cols-2`}>
                    <label className="text-sm font-medium">Code<input className={input} required maxLength={64} readOnly={Boolean(props.definition)} value={form.data.code} onChange={event => form.setData('code', event.target.value)} /></label>
                    <label className="text-sm font-medium">Name<input className={input} required maxLength={160} value={form.data.name} onChange={event => form.setData('name', event.target.value)} /></label>
                    <label className="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" checked={form.data.enabled} onChange={event => form.setData('enabled', event.target.checked)} />Enable for new resolutions after publication</label>
                    <p className="text-sm text-slate-500 sm:col-span-2">Source: employee leave. Sequential review always excludes the employee, maker and last content editor.</p>
                </section>
                <section className={`${panel} grid gap-4 sm:grid-cols-2`}>
                    <label className="text-sm font-medium">Effective from<input type="date" className={input} required value={form.data.effective_from} onChange={event => form.setData('effective_from', event.target.value)} /></label>
                    <label className="text-sm font-medium">Effective until (optional)<input type="date" min={form.data.effective_from || undefined} className={input} value={form.data.effective_until} onChange={event => form.setData('effective_until', event.target.value)} /></label>
                    <label className="text-sm font-medium">Minimum leave days<input inputMode="decimal" className={input} required value={form.data.min_days} onChange={event => form.setData('min_days', event.target.value)} /></label>
                    <label className="text-sm font-medium">Maximum leave days<input inputMode="decimal" className={input} required value={form.data.max_days} onChange={event => form.setData('max_days', event.target.value)} /></label>
                    <p className="text-sm text-amber-800 sm:col-span-2">Date and day limits are inclusive. Published versions are immutable; an open-ended version reserves its matching future period.</p>
                    <fieldset className="sm:col-span-2"><legend className="text-sm font-medium">Departments (none selected means any department)</legend><div className="mt-2 flex flex-wrap gap-4">{props.departments.map(department => <label key={department.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.department_ids.includes(department.id)} onChange={event => form.setData('department_ids', event.target.checked ? [...form.data.department_ids, department.id] : form.data.department_ids.filter(id => id !== department.id))} />{department.name}</label>)}</div></fieldset>
                </section>
                <section className={`${panel} space-y-4`}>
                    <h2 className="font-semibold">Ordered review steps</h2>
                    {form.data.steps.map((step, index) => <fieldset key={index} className="rounded-xl border p-4"><legend className="px-2 text-sm font-semibold">Step {index + 1}</legend><label className="block text-sm">Step name<input required maxLength={160} className={input} value={step.name} onChange={event => changeStep(index, { name: event.target.value })} /></label><div className="mt-3 grid gap-2 sm:grid-cols-2">{props.reviewers.map(user => <label key={user.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={step.user_ids.includes(user.id)} onChange={event => changeStep(index, { user_ids: event.target.checked ? [...step.user_ids, user.id] : step.user_ids.filter(id => id !== user.id) })} />{user.name}</label>)}</div>{step.user_ids.filter(id => !props.reviewers.some(user => user.id === id)).map(id => <label key={id} className="mt-2 flex items-center gap-2 text-sm text-amber-800"><input type="checkbox" checked onChange={() => changeStep(index, { user_ids: step.user_ids.filter(value => value !== id) })} />Unavailable reviewer #{id} — remove or restore eligibility</label>)}<div className="mt-4 flex flex-wrap gap-4 text-sm"><button type="button" className="underline disabled:opacity-40" disabled={index === 0} onClick={() => move(index, -1)}>Move up</button><button type="button" className="underline disabled:opacity-40" disabled={index === form.data.steps.length - 1} onClick={() => move(index, 1)}>Move down</button><button type="button" className="text-red-700 underline disabled:opacity-40" disabled={form.data.steps.length === 1} onClick={() => form.setData('steps', form.data.steps.filter((_, position) => position !== index))}>Remove step</button></div></fieldset>)}
                    {props.reviewers.length === 0 && <p role="status" className="text-sm text-amber-800">No active company employees currently have leave approval permission. Configure reviewer access first.</p>}
                    <button type="button" disabled={form.data.steps.length >= 10} className="rounded-lg border px-4 py-2 text-sm disabled:opacity-40" onClick={() => form.setData('steps', [...form.data.steps, { name: 'Independent review', user_ids: [] }])}>Add step</button>
                </section>
                <label className={`${panel} block text-sm font-medium`}>Change reason<textarea className={input} required maxLength={2000} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} /></label>
                <div className="flex gap-4"><button className="rounded-lg bg-indigo-700 px-5 py-2 font-medium text-white disabled:opacity-50" disabled={form.processing}>Save draft</button><Link className="self-center text-sm underline" href={`/erp/approval-workflows?company_id=${props.company?.id}`}>Cancel</Link></div>
            </form>
        </Frame>
    );
}
