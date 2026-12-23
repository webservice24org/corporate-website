import ERPLayout from "@/Layouts/erp-layout";
import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowLeft, ShieldCheck, MapPin } from "lucide-react";
import WorkListDisplay from "@/Components/Employee/WorkListDisplay";
import { type WorkItem } from "@/Components/Employee/work-list";

type Punch = { id: number; direction: string; time: string; timezone: string; latitude: string | number | null; longitude: string | number | null; accuracy_m: string | number | null; selfie_status: string; selfie_url: string | null };
type Decision = "approved" | "rejected" | "existing_retained";
type Props = {
    checkout: Punch; checkin: Punch | null; employee: {name: string; number: string; company: string}; date: string;
    work_items: WorkItem[]; shift: {name: string; start: string | null; end: string | null; timezone: string} | null;
    official: {id: number; status: string; source: string; worked_minutes: number; check_in: string | null; check_out: string | null} | null;
    raw_count: number; locked: boolean; reasons: string[]; can_retain: boolean; token: string;
    review: {decision: Decision; note: string; time: string; official_id: number | null} | null;
};
const card = "rounded-2xl border border-slate-200 bg-white p-5";
const labels: Record<Decision,string> = {approved:"Approved as official attendance",rejected:"Rejected",existing_retained:"Existing attendance retained"};
function Evidence({punch, label}: {punch: Punch | null; label: string}) {
    return <div className={card}>
        <h2 className="font-semibold text-slate-900">{label}</h2>
        {punch ? <div className="mt-3 space-y-3">
            {punch.selfie_url ? <a href={punch.selfie_url} target="_blank" rel="noopener noreferrer" className="block"><img src={punch.selfie_url} alt={label + " selfie"} className="max-h-64 w-full rounded-xl bg-slate-100 object-contain"/></a> : <p className="rounded-lg bg-slate-100 p-5 text-sm text-slate-500">{punch.selfie_status === "deleted" ? "Selfie removed after monthly report. Evidence metadata retained." : punch.selfie_status === "missing" ? "Selfie file missing — inspect cleanup audit." : "No selfie saved."}</p>}
            <div><div className="font-semibold">{punch.time}</div><div className="text-xs text-slate-500">{punch.timezone}</div></div>
            {punch.latitude !== null && punch.longitude !== null ? <div className="text-sm"><p>Reported GPS: {Number(punch.latitude).toFixed(6)}, {Number(punch.longitude).toFixed(6)}</p><p className="text-xs text-slate-500">Accuracy ±{Math.round(Number(punch.accuracy_m))} m</p><a href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(String(punch.latitude)+","+String(punch.longitude))}`} target="_blank" rel="noopener noreferrer" title="Shares these coordinates with Google Maps" className="mt-2 inline-flex items-center gap-1 text-sm text-indigo-700"><MapPin size={16}/> Open external map</a></div> : <p className="text-sm text-slate-500">No location saved.</p>}
        </div> : <p className="mt-3 text-sm text-red-700">No matching punch was found.</p>}
    </div>;
}
export default function Review({checkout,checkin,employee,date,work_items,shift,official,raw_count,locked,reasons,can_retain,token,review}: Props) {
    const form = useForm<{decision: Decision | ""; note: string; token: string}>({decision:"",note:"",token});
    const allowed = (form.data.decision === "approved" && !reasons.length) || (form.data.decision === "existing_retained" && can_retain) || form.data.decision === "rejected";
    return <ERPLayout>
        <Head title="Review self attendance"/>
        <div className="mx-auto max-w-6xl space-y-5">
            <Link href={`/erp/attendance/self-evidence?month=${date.slice(0,7)}&record_filter=pending_review`} className="inline-flex items-center gap-2 text-sm text-slate-600"><ArrowLeft size={17}/> Back to review queue</Link>
            <div><h1 className="text-2xl font-bold">Review self attendance</h1><p className="mt-1 text-sm text-slate-500">{employee.name} · {employee.number} · {employee.company} · {date}</p></div>
            {review ? <section className={card}><div className="flex items-center gap-2 font-semibold"><ShieldCheck size={20}/>{labels[review.decision]}</div><p className="mt-2 whitespace-pre-wrap break-words text-sm">{review.note}</p><p className="mt-2 text-xs text-slate-500">Reviewed at {review.time}</p>{review.official_id && <Link href={`/erp/attendance/records/${review.official_id}`} className="mt-3 inline-block font-medium text-indigo-700">Open official attendance record</Link>}</section> : <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-900">Check both selfies, reported GPS and the work list before deciding. Only approval of eligible evidence changes official attendance. GPS/selfies are supporting evidence, not certified identity or presence.</div>}
            <div className="grid gap-4 md:grid-cols-2"><Evidence label="Check-in" punch={checkin}/><Evidence label="Check-out" punch={checkout}/></div>
            <section className={card}><h2 className="mb-3 font-semibold">Daily working list</h2>{work_items.length ? <WorkListDisplay items={work_items}/> : <p className="text-sm text-slate-500">No work list saved for this checkout.</p>}</section>
            <div className="grid gap-4 md:grid-cols-2">
                <section className={card}><h2 className="font-semibold">Current shift rules</h2>{shift ? <div className="mt-3 space-y-2 text-sm"><p>{shift.name} · {shift.timezone}</p><p>{shift.start ?? "—"} to {shift.end ?? "—"}</p><p className="text-slate-500">Approval uses the currently assigned shift and existing attendance rules, including configured breaks, late/early and overtime thresholds. Earlier test punches did not snapshot shift rules.</p></div> : <p className="mt-2 text-sm text-red-700">No valid shift found.</p>}</section>
                <section className={card}><h2 className="font-semibold">Existing attendance &amp; payroll</h2><div className="mt-3 space-y-2 text-sm"><p>{locked ? "Payroll period protected" : "No locked/processing/closed payroll period found"}</p><p>{raw_count} non-self raw punches in the shift window.</p>{official ? <><p>Official: <span className="font-medium capitalize">{official.status.replaceAll("_"," ")} · {official.source.replaceAll("_"," ")}</span></p><p>{official.check_in ?? "—"} → {official.check_out ?? "—"} · {official.worked_minutes} min</p><Link href={`/erp/attendance/records/${official.id}`} className="text-indigo-700">Open record</Link></> : <p>No official record yet.</p>}{review?.decision === "approved" && raw_count > 0 && <p className="rounded-lg bg-amber-50 p-3 text-amber-900">Later device logs are retained and excluded from automatic processing in this approved shift window. Review the original device logs in ERP before further correction.</p>}<Link href="/erp/attendance/raw-punches" className="block text-indigo-700">Open raw punch logs</Link></div></section>
            </div>
            {!review && <section className={card}>
                <h2 className="font-semibold">Super Admin decision</h2>
                {!!reasons.length && <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><p className="font-semibold">Approval blocked</p><ul className="mt-2 list-disc space-y-1 pl-5">{reasons.map(reason=><li key={reason}>{reason}</li>)}</ul></div>}
                <form className="mt-4 space-y-4" onSubmit={e=>{e.preventDefault(); if(!allowed || !form.data.note.trim()) return; if(window.confirm("Save this final review decision? It cannot be edited or deleted from this screen.")) form.post(`/erp/attendance/self-evidence/${checkout.id}/review`, {preserveScroll:true});}}>
                    <label className="block text-sm font-medium">Decision<select required value={form.data.decision} onChange={e=>form.setData("decision",e.target.value as Decision | "")} className="mt-1 block w-full rounded-lg border-slate-200"><option value="">Choose decision</option><option value="approved" disabled={!!reasons.length}>Approve as official attendance</option><option value="existing_retained" disabled={!can_retain}>Keep existing official attendance</option><option value="rejected">Reject self attendance</option></select></label>
                    <label className="block text-sm font-medium">Review note *<textarea rows={3} required maxLength={1000} value={form.data.note} onChange={e=>form.setData("note",e.target.value)} placeholder="Record the reason for your decision..." className="mt-1 block w-full rounded-lg border-slate-200"/></label>
                    {Object.values(form.errors).map((error,i)=><p key={i} className="text-sm text-red-700">{error}</p>)}
                    <button type="submit" disabled={!allowed || !form.data.note.trim() || form.processing} className="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white disabled:opacity-40">{form.processing ? "Saving..." : "Save final decision"}</button>
                </form>
            </section>}
        </div>
    </ERPLayout>;
}
