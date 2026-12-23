import TopbarProfile from "@/Components/Shared/TopbarProfile";
import NotificationBell from "@/Components/ERP/NotificationBell";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { CalendarDays, Clock3, LogIn, LogOut, RefreshCw, UserRound, ClipboardList, Building2, PanelLeft, ShieldCheck } from "lucide-react";
import { useEffect, useState } from "react";
import FlashMessages from "@/Components/FlashMessages";
import SelfAttendanceCapture, { type PunchIntent } from "@/Components/Employee/SelfAttendanceCapture";
import DailyWorkHistory, { type WorkHistory } from "@/Components/Employee/DailyWorkHistory";
import type { PageProps } from "@/types";

type Shift = {
    date: string; shift_id: number | null; shift_name: string | null;
    check_in: string | null; check_out: string | null; scheduled_start: string | null; scheduled_end: string | null;
    can_check_in: boolean; can_check_out: boolean; working_day: boolean;
    check_in_reason: string | null; check_out_reason: string | null;
    check_in_opens: string | null; check_in_closes: string | null;
    check_out_opens: string | null; check_out_closes: string | null;
};
type Props = {
    employee: {name: string; number: string; photo: string | null; company: string; designation: string | null; department: string | null; enabled: boolean};
    timezone: string; server_time: string; shift: Shift;
    policy: {mode:string; location:string; radius_m:number|null; effective_from:string|null; self_enabled:boolean};
    overview: {month:string; present:number; absent:number; half_day:number; incomplete:number; leave:number; late:number; worked_minutes:number; leave_balances:{id:number;name:string|null;available:number;pending:number}[];payroll_notice:string};
    official: {date: string; in: string | null; out: string | null; minutes: number; late_minutes: number; status: string; source: string}[];
    trials: {id: number; date: string; direction: string; time: string; timezone: string; status: string; review_decision: string | null; latitude: string | number | null; longitude: string | number | null; accuracy_m: string | number | null; selfie_bytes: number | null; selfie_status: string; selfie_url: string | null}[];
    work_month: string; work_history: WorkHistory;
    capture_settings: {max_accuracy_m: number; max_selfie_bytes: number; max_work_items: number; max_work_description: number};
};
const pretty = (value: string | null) => value ?? "—";
const card = "rounded-2xl border border-slate-200 bg-white p-5 shadow-sm";
const nav = "flex items-center gap-3 rounded-lg px-4 py-3 text-sm font-medium hover:bg-slate-800";
const attendanceProps = ["server_time", "shift", "employee", "official", "trials", "work_history", "work_month", "policy", "overview"];
const refreshAttendance = () => router.reload({only: attendanceProps});
const button = "inline-flex items-center justify-center gap-2 rounded-xl px-4 py-3 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-40";

export default function Attendance({ employee, timezone, server_time, shift, official, trials, work_history, work_month, capture_settings, policy, overview }: Props) {
    const user = usePage<PageProps>().props.auth.user;
    const [intent, setIntent] = useState<PunchIntent | null>(null);
    const [now, setNow] = useState(() => Date.parse(server_time));
    const [tab, setTab] = useState<"official"|"trial"|"work">("official");
    const [menu, setMenu] = useState(false);
    useEffect(() => {
        const base = Date.parse(server_time);
        const started = performance.now();
        setNow(base);
        const interval = window.setInterval(() => setNow(base + performance.now() - started), 1000);
        return () => window.clearInterval(interval);
    }, [server_time]);
    useEffect(() => {
        if (intent) return;
        const reload = () => {
            if (document.visibilityState === "visible") refreshAttendance();
        };
        const interval = window.setInterval(reload, 60000);
        document.addEventListener("visibilitychange", reload);
        return () => {
            clearInterval(interval);
            document.removeEventListener("visibilitychange", reload);
        };
    }, [intent]);
    useEffect(() => {
        if (intent) return;
        // Refresh from the server at a window boundary instead of locally
        // unlocking a button. Checkout closes inclusively, hence +1 second.
        const timestamps = [
            shift.check_in_opens && Date.parse(shift.check_in_opens),
            shift.check_in_closes && Date.parse(shift.check_in_closes),
            shift.check_out_opens && Date.parse(shift.check_out_opens),
            shift.check_out_closes && Date.parse(shift.check_out_closes) + 1000,
        ].filter((value): value is number => typeof value === "number" && Number.isFinite(value) && value > now);
        if (!timestamps.length) return;
        const timer = window.setTimeout(() => {
            if (document.visibilityState === "visible") refreshAttendance();
        }, Math.min(...timestamps) - now + 300);
        return () => window.clearTimeout(timer);
        // now is the latest server-calibrated clock on each shift/capture update.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [server_time, shift.check_in_opens, shift.check_in_closes, shift.check_out_opens, shift.check_out_closes, intent]);
    const clock = new Intl.DateTimeFormat("en-GB", {timeZone: timezone, hour: "2-digit", minute: "2-digit", second: "2-digit"}).format(now);
    const punch = (direction: "check_in" | "check_out") => {
        if (intent || !shift.shift_id || (direction === "check_in" ? !shift.can_check_in : !shift.can_check_out)) return;
        setIntent({direction, attendance_date: shift.date, shift_id: shift.shift_id});
    };
    const formatBoundary = (iso: string | null) => {
        if (!iso) return null;
        const parsed = Date.parse(iso);
        if (!Number.isFinite(parsed)) return null;
        return new Intl.DateTimeFormat("en-GB", {timeZone: timezone, day: "numeric", month: "short", hour: "2-digit", minute: "2-digit", hourCycle: "h23"}).format(parsed);
    };
    const inMessage = intent ? "Finish or close the current capture first." : shift.can_check_in
        ? `Check-in is available until ${formatBoundary(shift.check_in_closes) ?? "the shift ends"}. Actual arrival time is recorded for review.`
        : shift.check_in_reason ?? "Check-in is not available. Refresh attendance.";
    const outMessage = intent ? "Finish or close the current capture first." : shift.can_check_out
        ? `Checkout is available through ${formatBoundary(shift.check_out_closes) ?? "the configured checkout window"}. Submit your daily work list.`
        : shift.check_out_reason ?? "Checkout is not available. Refresh attendance.";
    const reviewed = trials.find(row => row.date === shift.date && row.direction === "check_out")?.review_decision;
    const status = shift.check_out ? (reviewed === "approved" ? "Approved" : reviewed === "rejected" ? "Rejected" : reviewed === "existing_retained" ? "Existing record retained" : "Pending review") : shift.check_in ? "Checked in" : !employee.enabled ? "Disabled" : !shift.shift_id ? "No assigned shift" : !shift.working_day ? "Non-working day" : "Not checked in";
    const can = (permission: string) => user?.is_super_admin || user?.permissions?.includes(permission);

    return (
        <div className="min-h-screen bg-slate-100 text-slate-900">
            <Head title="My Attendance" />
            <FlashMessages />
            {intent && <SelfAttendanceCapture intent={intent} maxAccuracy={capture_settings.max_accuracy_m} maxBytes={capture_settings.max_selfie_bytes} maxWorkItems={capture_settings.max_work_items} maxWorkDescription={capture_settings.max_work_description} onClose={() => setIntent(null)} onSaved={() => {setTab(intent.direction === "check_out" ? "work" : "trial"); setIntent(null);}}/>}
            <div className="flex min-h-screen overflow-x-hidden">
                <aside className={`${menu ? "flex" : "hidden"} fixed inset-y-0 left-0 z-30 w-64 shrink-0 flex-col bg-slate-950 p-4 text-white lg:sticky lg:top-0 lg:flex lg:h-screen`}>
                    <div className="flex items-center gap-3 border-b border-slate-800 pb-5">
                        <div className="rounded-xl bg-indigo-600 p-3"><Building2 size={20}/></div>
                        <div><div className="font-semibold">Corporate ERP</div><div className="text-xs text-slate-400">Employee portal</div></div>
                        <button className="ml-auto lg:hidden text-slate-400" onClick={() => setMenu(false)} aria-label="Close menu">×</button>
                    </div>
                    <nav className="mt-6 space-y-2">
                        <Link href="/employee/attendance" className={nav + " bg-indigo-600 text-white"}><CalendarDays size={18}/> My attendance</Link>
                        <button onClick={() => {setTab("official"); setMenu(false); document.getElementById("attendance-history")?.scrollIntoView({behavior: "smooth"});}} className={nav + " w-full text-left text-slate-300"}><ClipboardList size={18}/> Attendance history</button>
                        <button onClick={() => {setTab("work"); setMenu(false); document.getElementById("attendance-history")?.scrollIntoView({behavior: "smooth"});}} className={nav + " w-full text-left text-slate-300"}><ClipboardList size={18}/> Daily work history</button>
                        <button onClick={() => {setMenu(false);document.getElementById("employee-overview")?.scrollIntoView({behavior:"smooth"});}} className={nav+" w-full text-left text-slate-300"}><CalendarDays size={18}/> Monthly overview</button>
                        <Link href="/profile?panel=employee" className={nav + " text-slate-300"}><UserRound size={18}/> My profile</Link>
                        {can("erp.dashboard.view") && <Link href="/erp/dashboard" className={nav + " text-slate-300"}><PanelLeft size={18}/> ERP dashboard</Link>}
                        {can("dashboard.view") && <Link href="/admin/dashboard" className={nav + " text-slate-300"}><PanelLeft size={18}/> CMS admin</Link>}
                    </nav>
                    <Link href="/logout" method="post" as="button" className={nav + " mt-auto text-slate-300"}><LogOut size={18}/> Sign out</Link>
                </aside>
                {menu && <button aria-label="Close menu" onClick={() => setMenu(false)} className="fixed inset-0 z-20 bg-slate-950/50 lg:hidden"/>}
                <div className="min-w-0 flex-1 overflow-x-hidden">
                    <header className="flex min-h-[76px] items-center justify-between gap-3 border-b border-slate-200 bg-white px-4 sm:px-8">
                        <div className="flex items-center gap-3">
                            <button className="rounded-lg border p-2 lg:hidden" onClick={() => setMenu(true)} aria-label="Open menu"><PanelLeft size={20}/></button>
                            <div><h1 className="font-semibold sm:text-lg">My attendance</h1><p className="text-xs text-slate-500">{employee.company}</p></div>
                        </div>
                        <div className="flex items-center gap-3">
                            {can("erp.attendance-records.view") && <NotificationBell />}
                            <TopbarProfile user={user} panel="employee" secondary={employee.number} photo={employee.photo}/>
                        </div>
                    </header>
                    <main className="mx-auto max-w-7xl space-y-5 p-4 sm:p-8">
                        <div className="flex items-start justify-between gap-3">
                            <div><h2 className="text-2xl font-bold">Welcome, {employee.name}</h2><p className="mt-1 text-sm text-slate-500">{[employee.designation, employee.department].filter(Boolean).join(" · ") || employee.company} · {employee.number}</p></div>
                            <button title="Refresh attendance" onClick={() => router.reload()} className="rounded-xl border bg-white p-3 text-slate-600"><RefreshCw size={18}/></button>
                        </div>
                        <div className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><ShieldCheck className="mt-0.5 shrink-0" size={19}/><div><strong>{policy.mode==="device_only"?"Device attendance":policy.mode==="self_only"?"Self attendance only":"Device and self attendance"}</strong><p className="mt-1">{policy.mode==="device_only"?"Use your designated attendance device. Your official records remain available below.":policy.location==="office"?`Office geofence: your reported GPS location and accuracy must be within the ${policy.radius_m} m radius. Selfie and checkout work list require Super Admin review.`:"Field / flexible GPS: every punch needs a selfie and current location; checkout needs a work list. Super Admin reviews submissions."}</p></div></div>
                        <div className="grid gap-4 md:grid-cols-3">
                            <div className={card}><div className="flex items-center gap-2 text-sm text-slate-500"><Clock3 size={16}/> Company time</div><div className="mt-3 text-3xl font-bold tabular-nums text-indigo-700">{clock}</div><p className="mt-1 text-xs text-slate-500">{timezone}</p></div>
                            <div className={card}><p className="text-sm text-slate-500">Assigned shift</p><div className="mt-3 text-xl font-semibold">{shift.shift_name ?? "Not assigned"}</div><p className="mt-1 text-xs text-slate-500">{shift.date}{shift.scheduled_start && ` · ${shift.scheduled_start.slice(11,16)} – ${shift.scheduled_end?.slice(11,16)}`}</p></div>
                            <div className={card}><p className="text-sm text-slate-500">Submission status</p><div className="mt-3 text-xl font-semibold">{status}</div><p className="mt-1 text-xs text-slate-500">{policy.self_enabled ? "Self attendance enabled" : policy.mode === "device_only" ? "Use your attendance device" : "Contact HR to enable self attendance"}</p></div>
                        </div>
                        <section className={card}>
                            <h3 className="text-lg font-semibold">Shift attendance</h3>
                            <div className="mt-4 grid gap-4 sm:grid-cols-2">
                                <div className="flex flex-col rounded-xl border border-emerald-100 bg-emerald-50 p-4">
                                    <p className="text-sm text-emerald-800">Check-in</p>
                                    <p className="my-3 text-xl font-semibold tabular-nums">{pretty(shift.check_in)}</p>
                                    <button className={button + " w-full bg-emerald-700 text-white hover:bg-emerald-800"} disabled={!shift.can_check_in || !!intent} aria-describedby="check-in-availability" onClick={() => punch("check_in")}><LogIn size={18}/> Check in with selfie</button>
                                    <p id="check-in-availability" aria-live="polite" className={`mt-3 flex items-start gap-2 text-sm leading-relaxed ${shift.can_check_in && !intent ? "text-emerald-900" : "text-slate-700"}`}><Clock3 size={16} className="mt-0.5 shrink-0"/><span>{inMessage}</span></p>
                                </div>
                                <div className="flex flex-col rounded-xl border border-indigo-100 bg-indigo-50 p-4">
                                    <p className="text-sm text-indigo-800">Check-out</p>
                                    <p className="my-3 text-xl font-semibold tabular-nums">{pretty(shift.check_out)}</p>
                                    <button className={button + " w-full bg-indigo-700 text-white hover:bg-indigo-800"} disabled={!shift.can_check_out || !!intent} aria-describedby="check-out-availability" onClick={() => punch("check_out")}><LogOut size={18}/> Check out &amp; submit work</button>
                                    <p id="check-out-availability" aria-live="polite" className={`mt-3 flex items-start gap-2 text-sm leading-relaxed ${shift.can_check_out && !intent ? "text-indigo-900" : "text-slate-700"}`}><Clock3 size={16} className="mt-0.5 shrink-0"/><span>{outMessage}</span></p>
                                </div>
                            </div>
                            {policy.self_enabled && <p className="mt-3 text-sm text-slate-500">Late arrivals can check in until the shift ends. Official attendance status and late minutes are calculated after review.</p>}
                        </section>
                        <section id="employee-overview" className={card}>
                            <h3 className="text-lg font-semibold">Monthly overview · {overview.month}</h3><p className="mt-1 text-sm text-slate-500">Official attendance records only. Missing dates are not automatically counted as absent.</p>
                            <div className="mt-4 grid gap-3 grid-cols-2 md:grid-cols-4">{[["Present",overview.present],["Absent",overview.absent],["Half day",overview.half_day],["Incomplete",overview.incomplete],["Leave",overview.leave],["Late days",overview.late],["Worked",`${Math.floor(overview.worked_minutes/60)}h ${overview.worked_minutes%60}m`]].map(([label,value])=><div key={label} className="rounded-xl border bg-slate-50 p-3"><p className="text-xs text-slate-500">{label}</p><strong className="mt-1 block text-xl">{value}</strong></div>)}</div>
                            <h4 className="mt-5 font-semibold">My leave balances</h4><div className="mt-2 grid gap-2 sm:grid-cols-2 md:grid-cols-3">{overview.leave_balances.map(b=><div key={b.id} className="rounded-lg border p-3 text-sm"><strong>{b.name??"Leave"}</strong><p className="mt-1">{b.available} available days · {b.pending} pending</p></div>)}{!overview.leave_balances.length&&<p className="text-sm text-slate-500">No leave balance recorded for this year.</p>}</div>
                            <h4 className="mt-5 font-semibold">Payslips</h4><p className="mt-1 text-sm text-slate-500">{overview.payroll_notice}</p>
                        </section>
                        <section id="attendance-history" className={card}>
                            <div className="flex flex-wrap items-center justify-between gap-3"><h3 className="text-lg font-semibold">Attendance history</h3><div className="flex flex-wrap gap-1 rounded-lg bg-slate-100 p-1">{(["official","trial","work"] as const).map(item => <button key={item} onClick={() => setTab(item)} className={`rounded-md px-3 py-2 text-sm ${tab === item ? "bg-white font-semibold shadow-sm" : "text-slate-500"}`}>{item === "official" ? "Official records" : item === "trial" ? "Self punches" : "Daily work"}</button>)}</div></div>
                            {tab === "work" ? <DailyWorkHistory history={work_history} workMonth={work_month}/> :
                            <div className="mt-4 overflow-x-auto"><table className="w-full text-left text-sm"><thead className="border-b bg-slate-50 text-xs uppercase text-slate-500"><tr>{(tab === "official" ? ["Date","Check-in","Check-out","Worked","Status"] : ["Work date","Action","Local timestamp","Location","Evidence / review"]).map(title => <th key={title} className="whitespace-nowrap px-3 py-3">{title}</th>)}</tr></thead><tbody className="divide-y divide-slate-100">
                                {tab === "official" ? official.map(row => <tr key={row.date}><td className="whitespace-nowrap p-3">{row.date}</td><td className="whitespace-nowrap p-3">{pretty(row.in)}</td><td className="whitespace-nowrap p-3">{pretty(row.out)}</td><td className="p-3">{Math.floor((row.minutes ?? 0)/60)}h {(row.minutes ?? 0)%60}m</td><td className="p-3 capitalize">{(row.status ?? "unknown").replaceAll("_"," ")}{row.late_minutes > 0 && <div className="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium normal-case text-amber-900">Late · {row.late_minutes} min</div>}<div className="mt-1 text-xs text-slate-500">{row.source?.replaceAll("_"," ")}</div></td></tr>) : trials.map(row => <tr key={row.id}><td className="p-3">{row.date}</td><td className="p-3">{row.direction === "check_in" ? "Check-in" : "Check-out"}</td><td className="whitespace-nowrap p-3">{row.time}<div className="text-xs text-slate-500">{row.timezone}</div></td><td className="whitespace-nowrap p-3">{row.latitude !== null && row.longitude !== null ? <><span className="font-mono text-xs">{Number(row.latitude).toFixed(6)}, {Number(row.longitude).toFixed(6)}</span><div className="text-xs text-slate-500">±{Math.round(Number(row.accuracy_m))} m</div></> : "Not captured"}</td><td className="p-3">{row.selfie_url ? <><a href={row.selfie_url} target="_blank" rel="noopener noreferrer" className="font-medium text-indigo-700 hover:underline">View selfie</a><div className="whitespace-nowrap text-xs text-slate-500">{((row.selfie_bytes ?? 0)/1024).toFixed(1)} KiB</div></> : <span className="text-slate-500">{row.selfie_status === "deleted" ? "Selfie removed after monthly report" : row.selfie_status === "missing" ? "Selfie file missing" : "No selfie"}</span>}<div className="mt-1 text-xs font-medium capitalize">{row.review_decision?.replaceAll("_"," ") ?? "Awaiting review"}</div></td></tr>)}
                                {(tab === "official" ? official : trials).length === 0 && <tr><td colSpan={5} className="p-8 text-center text-slate-500">No {tab === "official" ? "official attendance records" : "self punches"} yet.</td></tr>}
                            </tbody></table></div>}
                        </section>
                    </main>
                </div>
            </div>
        </div>
    );
}
