import { Link, router } from "@inertiajs/react";
import { ClipboardList, Search } from "lucide-react";
import { useEffect, useState } from "react";
import WorkListDisplay from "./WorkListDisplay";
import { type WorkItem } from "./work-list";

export type WorkHistory = {
    data: {id: number; date: string; time: string; timezone: string; status: string; review_decision: string | null; work_items: WorkItem[]}[];
    current_page: number; last_page: number; total: number;
    prev_page_url: string | null; next_page_url: string | null;
};

export default function DailyWorkHistory({history, workMonth}: {history: WorkHistory; workMonth: string}) {
    const [month, setMonth] = useState(workMonth);
    useEffect(() => setMonth(workMonth), [workMonth]);
    return <div className="mt-4 space-y-4">
        <form onSubmit={e => {e.preventDefault(); if(month) router.get("/employee/attendance", {work_month:month, work_page:1}, {preserveScroll:true, preserveState:true, replace:true});}} className="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
            <label className="flex-1 space-y-1 text-sm font-medium">Work month<input type="month" required value={month} onChange={e => setMonth(e.target.value)} className="block w-full min-w-[140px] rounded-lg border-slate-200 text-sm"/></label>
            <button type="submit" className="flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white"><Search size={16}/> Show</button>
        </form>
        {!history.data.length && <div className="rounded-xl border border-dashed border-slate-200 p-8 text-center text-slate-500"><ClipboardList size={28} className="mx-auto mb-2 text-slate-400"/><p>No checkout work history for this month.</p></div>}
        {history.data.map(row => <article key={row.id} className="rounded-xl border border-slate-200 p-4">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div><h4 className="font-semibold text-slate-900">{row.date}</h4><p className="mt-1 text-xs text-slate-500">Checked out {row.time} · {row.timezone}</p></div>
                <span className="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">{row.review_decision?.replaceAll("_"," ") ?? "Pending review"}</span>
            </div>
            {row.work_items.length ? <WorkListDisplay items={row.work_items}/> : <p className="rounded-lg bg-slate-50 p-3 text-sm text-slate-500">{row.status === "phase4_work_trial" ? "Work list missing. Contact HR to review this punch." : "No work list was required when this earlier trial checkout was saved."}</p>}
        </article>)}
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm text-slate-500"><span>{history.total} checkout records · Page {history.current_page} of {history.last_page}</span><div className="flex gap-2">{history.prev_page_url && <Link preserveState preserveScroll href={history.prev_page_url} className="rounded-lg border border-slate-200 px-3 py-2">Previous</Link>}{history.next_page_url && <Link preserveState preserveScroll href={history.next_page_url} className="rounded-lg border border-slate-200 px-3 py-2">Next</Link>}</div></div>
    </div>;
}
