import { Link, router } from '@inertiajs/react';
import { base, Frame, input, panel, stateLabel } from './Shared';
import type { Context } from './Shared';

type Props = Context & {
    rows: { id: number; leave_request_id: number; state: string; revision: number; maker_id: number; reviewer_id: number }[];
    state: string | null;
    pagination: { previous: string | null; next: string | null; page: number } | null;
};

export default function Index(props: Props) {
    return <Frame context={props} title="My leave cancellation requests">
        <p className="text-sm text-slate-600 dark:text-slate-300">Only proposals you requested or were selected to review appear here. To start a proposal, open an approved shared leave request and choose Request cancellation review.</p>
        {props.company && <label className={`${panel} block text-sm`}>Review state
            <select className={input} value={props.state ?? ''} onChange={event => router.get(base, { company_id: props.company?.id, ...(event.target.value ? { state: event.target.value } : {}) })}>
                <option value="">All states</option>
                {['draft', 'pending', 'approved', 'rejected', 'withdrawn', 'posted'].map(state => <option key={state} value={state}>{stateLabel(state)}</option>)}
            </select>
        </label>}
        <section className={`${panel} overflow-x-auto`}>
            <table className="w-full text-left text-sm">
                <caption className="sr-only">Leave cancellation review requests</caption>
                <thead><tr>{['Request', 'Leave', 'Review state', 'Requester', 'Selected reviewer', ''].map((label, index) => <th className="p-3" scope="col" key={index}>{label || 'Open'}</th>)}</tr></thead>
                <tbody>{props.rows.map(row => <tr key={row.id} className="border-t border-slate-200 dark:border-slate-700">
                    <td className="p-3">#{row.id} · revision {row.revision}</td><td className="p-3">#{row.leave_request_id}</td><td className="p-3">{stateLabel(row.state)}</td><td className="p-3">User #{row.maker_id}</td><td className="p-3">User #{row.reviewer_id}</td>
                    <td className="p-3"><Link className="font-medium text-indigo-700 underline dark:text-indigo-300" href={`${base}/${row.id}?company_id=${props.company?.id}`}>Open</Link></td>
                </tr>)}</tbody>
            </table>
            {props.rows.length === 0 && <p className="p-3 text-sm text-slate-500">{props.company ? 'No matching cancellation proposals.' : 'Select a company to view your requests.'}</p>}
        </section>
        {props.pagination && <nav aria-label="Cancellation pages" className="flex justify-between text-sm"><span>Page {props.pagination.page}</span><div className="flex gap-4">{props.pagination.previous && <Link className="underline" href={props.pagination.previous}>Previous</Link>}{props.pagination.next && <Link className="underline" href={props.pagination.next}>Next</Link>}</div></nav>}
    </Frame>;
}
