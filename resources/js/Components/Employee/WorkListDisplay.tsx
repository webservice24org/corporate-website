import { Check, Clock3 } from "lucide-react";
import { type WorkItem, workCounts } from "./work-list";

export default function WorkListDisplay({items}: {items: WorkItem[]}) {
    const counts = workCounts(items);
    if (!items.length) return null;
    return <div className="space-y-3">
        <div className="flex flex-wrap items-center gap-2 text-xs font-medium">
            <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-800">{counts.completed} completed</span>
            <span className="rounded-full bg-amber-50 px-2.5 py-1 text-amber-800">{counts.pending} pending</span>
        </div>
        <ol className="divide-y divide-slate-100">
            {items.map(item => <li key={item.position} className="flex min-w-0 items-start gap-2 py-2.5">
                {item.status === "completed" ? <Check size={17} className="mt-0.5 shrink-0 text-emerald-700"/> : <Clock3 size={17} className="mt-0.5 shrink-0 text-amber-700"/>}
                <div className="min-w-0 flex-1">
                    <p className="whitespace-pre-wrap break-words text-sm text-slate-800">{item.description}</p>
                    <p className={`mt-1 text-xs font-medium ${item.status === "completed" ? "text-emerald-700" : "text-amber-700"}`}>{item.status === "completed" ? "Completed" : "Pending"}</p>
                </div>
            </li>)}
        </ol>
    </div>;
}
