import { Plus, Trash2, ClipboardList, ArrowRight } from "lucide-react";
import { useRef } from "react";
import { type WorkDraft, type WorkStatus } from "./work-list";

type Props = {
    items: WorkDraft[]; setItems: (items: WorkDraft[]) => void;
    maxItems: number; maxDescription: number; onContinue: () => void;
};
export default function WorkListEditor({items, setItems, maxItems, maxDescription, onContinue}: Props) {
    const nextKey = useRef(Math.max(0, ...items.map(item => item.key)) + 1);
    const update = (key: number, changes: Partial<WorkDraft>) => setItems(items.map(item => item.key === key ? {...item, ...changes} : item));
    return <div className="space-y-4">
        <div className="flex items-start gap-3 rounded-xl border border-indigo-100 bg-indigo-50 p-3 text-indigo-900">
            <ClipboardList size={22} className="mt-0.5 shrink-0"/>
            <div><p className="font-semibold">Today's working list</p><p className="mt-1 text-sm">Describe completed and pending tasks for this shift. All entries are saved together with your checkout.</p></div>
        </div>
        <div className="space-y-3">
            {items.map((item, i) => <div key={item.key} className="rounded-xl border border-slate-200 p-3 sm:p-4">
                <div className="mb-3 flex items-center justify-between gap-2">
                    <p className="text-sm font-semibold text-slate-900">Task {i + 1}</p>
                    {items.length > 1 && <button type="button" aria-label={`Remove task ${i+1}`} onClick={() => setItems(items.filter(row => row.key !== item.key))} className="rounded-lg p-2 text-slate-500 hover:bg-red-50 hover:text-red-600"><Trash2 size={17}/></button>}
                </div>
                <label className="block space-y-1.5 text-sm font-medium">
                    Work description <span className="text-red-600">*</span>
                    <textarea required rows={3} maxLength={maxDescription} value={item.description} onChange={e => update(item.key, {description: e.target.value})} placeholder="What did you work on?" className="block w-full resize-y rounded-lg border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500"/>
                </label>
                <div className="mt-1 text-right text-xs text-slate-500">{item.description.length}/{maxDescription}</div>
                <label className="mt-2 block space-y-1.5 text-sm font-medium">Status <span className="text-red-600">*</span>
                    <select required value={item.status} onChange={e => update(item.key,{status: e.target.value as WorkStatus | ""})} className="block w-full rounded-lg border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Choose task status</option><option value="completed">Completed</option><option value="pending">Pending</option>
                    </select>
                </label>
            </div>)}
        </div>
        <div className="flex flex-wrap items-center justify-between gap-2">
            <button type="button" disabled={items.length >= maxItems} onClick={() => setItems([...items,{key:nextKey.current++,description:"",status:""}])} className="flex items-center gap-2 rounded-lg border border-indigo-200 bg-white px-3 py-2.5 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-40"><Plus size={18}/> Add work entry</button>
            <span className="text-xs text-slate-500">{items.length} of {maxItems} tasks</span>
        </div>
        <button type="button" onClick={onContinue} className="flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white hover:bg-indigo-700">Continue to selfie &amp; location <ArrowRight size={18}/></button>
    </div>;
}
