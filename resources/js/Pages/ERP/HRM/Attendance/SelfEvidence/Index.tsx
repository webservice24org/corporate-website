import ERPLayout from "@/Layouts/erp-layout";
import { Head, Link, router } from "@inertiajs/react";
import { Camera, MapPin, Search, ClipboardList } from "lucide-react";
import { useState } from "react";
import WorkListDisplay from "@/Components/Employee/WorkListDisplay";
import { type WorkItem, workCounts } from "@/Components/Employee/work-list";

type Row = {
    id: number; date: string; employee_number: string; employee_name: string; company: string;
    direction: string; time: string; timezone: string; status: string;
    latitude: string | number | null; longitude: string | number | null; accuracy_m: string | number | null;
    review_decision: string | null; selfie_bytes: number | null; selfie_status: string; selfie_url: string | null; work_items: WorkItem[];
};
type Filters = { company_id: string | number; month: string; employee_number: string; record_filter: "all" | "with_work" | "checkout_without_work" | "pending_review" | "reviewed" };
type Props = {
    punches: {data: Row[]; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null; total: number};
    companies: {id: number; name: string}[];
    filters: Filters;
};

export default function Index({ punches, companies, filters }: Props) {
    const [form, setForm] = useState(filters);
    const input = "w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm";
    return <ERPLayout>
        <Head title="Self attendance & daily work"/>
        <div className="space-y-5">
            <div className="flex flex-wrap items-start justify-between gap-3"><div><h1 className="text-2xl font-bold text-slate-900">Self attendance &amp; daily work</h1><p className="mt-1 text-sm text-slate-500">Review captured selfies, reported GPS coordinates and employee work lists. Approve a complete checkout to create an official record, or retain existing attendance without changes.</p></div><Link href="/erp/attendance/self-monthly" className="rounded-xl border border-indigo-200 bg-white px-4 py-3 text-sm font-semibold text-indigo-700">Monthly reports &amp; cleanup</Link></div>
            <form onSubmit={e => {e.preventDefault(); router.get("/erp/attendance/self-evidence", form, {preserveState: true, replace: true});}} className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-2 xl:grid-cols-5">
                <label className="space-y-1 text-sm font-medium">Company<select className={input} value={form.company_id} onChange={e => setForm({...form,company_id:e.target.value})}><option value="">All companies</option>{companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
                <label className="space-y-1 text-sm font-medium">Attendance month<input type="month" required value={form.month} onChange={e => setForm({...form,month:e.target.value})} className={input}/></label>
                <label className="space-y-1 text-sm font-medium">Employee number<input type="text" maxLength={50} value={form.employee_number} onChange={e => setForm({...form,employee_number:e.target.value})} className={input} placeholder="e.g. EMP-001"/></label>
                <label className="space-y-1 text-sm font-medium">Record type<select className={input} value={form.record_filter} onChange={e => setForm({...form,record_filter:e.target.value as Filters["record_filter"]})}><option value="all">All punches</option><option value="pending_review">Pending review</option><option value="reviewed">Reviewed checkouts</option><option value="with_work">Checkouts with work lists</option><option value="checkout_without_work">Checkouts without work lists</option></select></label>
                <button className="flex items-center justify-center gap-2 self-end rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white"><Search size={17}/> Apply filters</button>
            </form>
            <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b bg-slate-50 text-xs uppercase text-slate-500"><tr>{["Employee / Company","Date & time","Action","GPS location","Selfie","Daily work list","Status"].map(h => <th className="whitespace-nowrap px-4 py-3" key={h}>{h}</th>)}</tr></thead>
                        <tbody className="divide-y divide-slate-100">
                            {punches.data.map(row => <tr key={row.id}>
                                <td className="min-w-[180px] p-4"><p className="font-semibold">{row.employee_name}</p><p className="text-xs text-slate-500">{row.employee_number} · {row.company}</p></td>
                                <td className="whitespace-nowrap p-4">{row.time}<div className="text-xs text-slate-500">{row.timezone} · Work date {row.date}</div></td>
                                <td className="whitespace-nowrap p-4"><span className={`rounded-full px-2 py-1 text-xs font-semibold ${row.direction === "check_in" ? "bg-emerald-50 text-emerald-700" : "bg-indigo-50 text-indigo-700"}`}>{row.direction === "check_in" ? "Check in" : "Check out"}</span></td>
                                <td className="whitespace-nowrap p-4">{row.latitude !== null && row.longitude !== null ? <><div className="font-mono text-xs">{Number(row.latitude).toFixed(6)}, {Number(row.longitude).toFixed(6)}</div><p className="mt-1 text-xs text-slate-500">Reported ±{Math.round(Number(row.accuracy_m))} m</p><a className="mt-2 inline-flex items-center gap-1 text-xs font-medium text-indigo-700 hover:underline" href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(String(row.latitude)+","+String(row.longitude))}`} target="_blank" rel="noopener noreferrer" title="Opens Google Maps and shares these coordinates with that service"><MapPin size={14}/> Open external map</a></> : <span className="text-slate-400">No location</span>}</td>
                                <td className="p-4">{row.selfie_url ? <><a href={row.selfie_url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-2 font-medium text-indigo-700 hover:underline"><Camera size={17}/> View selfie</a><p className="mt-1 text-xs text-slate-500">{((row.selfie_bytes ?? 0)/1024).toFixed(1)} KiB</p></> : <span className="text-slate-500">{row.selfie_status === "deleted" ? "Removed after monthly report" : row.selfie_status === "missing" ? "File missing — inspect" : "None"}</span>}</td>
                                <td className="min-w-[240px] max-w-[360px] p-4">{row.direction !== "check_out" ? <span className="text-xs text-slate-400">Required at checkout</span> : row.work_items.length ?
                                    <details className="rounded-lg border border-slate-200 bg-white p-3"><summary className="cursor-pointer text-sm font-semibold text-indigo-700"><span className="ml-1 inline-flex items-center gap-1.5"><ClipboardList size={16}/> {row.work_items.length} tasks</span></summary><p className="my-2 text-xs text-slate-500">{workCounts(row.work_items).completed} completed · {workCounts(row.work_items).pending} pending</p><WorkListDisplay items={row.work_items}/></details>
                                    : <span className="text-xs text-slate-500">{row.status === "phase4_work_trial" ? "Missing work list — review" : "Earlier checkout · no list"}</span>}</td>
                                <td className="p-4"><div className="space-y-2"><span className={`inline-block rounded-full px-2 py-1 text-xs font-semibold ${row.review_decision === "approved" ? "bg-emerald-50 text-emerald-800" : row.review_decision === "rejected" ? "bg-red-50 text-red-800" : "bg-amber-50 text-amber-800"}`}>{row.review_decision ? row.review_decision.replaceAll("_"," ") : row.direction === "check_out" ? "Pending review" : "Check-in evidence"}</span>{row.direction === "check_out" && <Link className="block rounded-lg border border-indigo-200 px-3 py-2 text-center text-sm font-semibold text-indigo-700" href={`/erp/attendance/self-evidence/${row.id}/review`}>{row.review_decision ? "View review" : "Review checkout"}</Link>}</div></td>
                            </tr>)}
                            {!punches.data.length && <tr><td colSpan={7} className="py-12 text-center text-slate-500">No self attendance records for these filters.</td></tr>}
                        </tbody>
                    </table>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3 border-t p-4 text-sm text-slate-500"><span>{punches.total} records · Page {punches.current_page} of {punches.last_page}</span><div className="flex gap-2">{punches.prev_page_url && <Link href={punches.prev_page_url} className="rounded-lg border px-3 py-2">Previous</Link>}{punches.next_page_url && <Link href={punches.next_page_url} className="rounded-lg border px-3 py-2">Next</Link>}</div></div>
            </div>
        </div>
    </ERPLayout>;
}
