import { Link } from '@inertiajs/react';
import { Frame, Pages } from '../Shared';
import type { Context, Definition, Pagination } from '../types';

export default function Index(props: Context & { rows: Definition[]; pagination: Pagination; canManage: boolean }) {
    return (
        <Frame context={props} title="Approval workflows">
            <p className="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-950">Define and publish review policies here. Publishing a workflow does not switch a live module to the shared approval engine.</p>
            {props.company && props.canManage && <Link className="inline-flex rounded-lg bg-indigo-700 px-4 py-2 text-sm font-medium text-white" href={`/erp/approval-workflows/create?company_id=${props.company.id}`}>Create workflow</Link>}
            <div className="overflow-x-auto rounded-xl border bg-white shadow-sm">
                <table className="w-full text-left text-sm">
                    <caption className="sr-only">Company approval workflow definitions</caption>
                    <thead className="bg-slate-50"><tr>{['Workflow', 'Code', 'Availability', 'Revision', ''].map(label => <th scope="col" className="p-4" key={label}>{label}</th>)}</tr></thead>
                    <tbody>{props.rows.map(row => <tr key={row.id} className="border-t"><td className="p-4 font-medium">{row.name}</td><td className="p-4 font-mono">{row.code}</td><td className="p-4">{row.enabled ? 'Enabled' : 'Disabled'}</td><td className="p-4">{row.revision}</td><td className="p-4"><Link className="text-indigo-700 underline" href={`/erp/approval-workflows/${row.id}?company_id=${props.company?.id}`}>Review</Link></td></tr>)}{props.rows.length === 0 && <tr><td colSpan={5} className="p-8 text-center text-slate-500">{props.company ? 'No workflows configured for this company.' : 'Select a company to begin.'}</td></tr>}</tbody>
                </table>
            </div>
            <Pages pagination={props.pagination} />
        </Frame>
    );
}
