import { Head, Link } from '@inertiajs/react';
import ERPLayout from '@/Layouts/erp-layout';

type Event = { id: number; company_id: number; target_type: string; target_id: number; operation: string; actor_id: number; actor_name: string; reason: string; snapshot: string; created_at: string };
type Props = { events: { data: Event[]; links: { url: string | null; label: string; active: boolean }[] } };

export default function CleanupHistory({ events }: Props) {
    return <ERPLayout><Head title="Inventory cleanup history" />
        <main className="space-y-5 p-4">
            <h1 className="text-2xl font-bold">Inventory cleanup history</h1>
            <p className="text-sm text-slate-500">Read-only audit trail of permanent cleanup and archive actions.</p>
            <div className="overflow-x-auto rounded-xl border bg-background">
                <table className="w-full text-left text-sm"><thead><tr className="border-b">{['Date', 'Company', 'Record', 'Action', 'Super Admin', 'Reason', 'Before snapshot'].map(h => <th className="p-3" key={h}>{h}</th>)}</tr></thead>
                    <tbody>{events.data.map(e => <tr className="border-b" key={e.id}><td className="p-3">{e.created_at}</td><td className="p-3">{e.company_id}</td><td className="p-3">{e.target_type} #{e.target_id}</td><td className="p-3">{e.operation}</td><td className="p-3">{e.actor_name} (#{e.actor_id})</td><td className="p-3 whitespace-pre-wrap">{e.reason}</td><td className="p-3"><details><summary className="cursor-pointer">View</summary><pre className="max-h-80 max-w-sm overflow-auto text-xs">{e.snapshot}</pre></details></td></tr>)}
                    {!events.data.length && <tr><td colSpan={7} className="p-6 text-center text-slate-500">No cleanup actions yet.</td></tr>}</tbody>
                </table>
            </div>
            <nav className="flex flex-wrap gap-2">{events.links.map((l,i) => l.url ? <Link key={i} href={l.url} className={`rounded-md border px-3 py-2 text-sm ${l.active ? 'font-bold' : ''}`}>{l.label.replace('&laquo;', '«').replace('&raquo;', '»')}</Link> : <span key={i} className="px-3 py-2 text-sm text-slate-400">{l.label.replace('&laquo;', '«').replace('&raquo;', '»')}</span>)}</nav>
        </main>
    </ERPLayout>;
}
