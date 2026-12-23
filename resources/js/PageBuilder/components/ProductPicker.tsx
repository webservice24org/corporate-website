import { useState } from "react";
import { usePage } from "@inertiajs/react";
import { ArrowDown, ArrowUp, Check, Plus, Search, X } from "lucide-react";
import { emptySource, sourceFrom, useCatalog, type Option, type ProductSource } from "../sections/Products/catalog";

const control = "mt-1.5 h-10 w-full rounded-lg border border-input bg-background px-3 text-sm font-normal focus:border-ring focus:outline-none focus:ring-2 focus:ring-ring/20";
const action = "inline-flex size-7 shrink-0 items-center justify-center rounded-md hover:bg-muted disabled:opacity-30";
const note = "text-xs leading-5 text-muted-foreground";
type Change = (patch: Partial<ProductSource>) => void;

function Status({ result }: { result: ReturnType<typeof useCatalog<Option>> }) {
    if (result.error) return <p role="alert" className="p-2 text-xs text-red-700">
        {result.error} <button type="button" className="underline" onClick={result.reload}>Retry</button>
    </p>;
    if (result.loading) return <p role="status" className="p-2 text-xs">Loading…</p>;
    return null;
}

function Categories({ source, change }: { source: ProductSource; change: Change }) {
    const [term, setTerm] = useState("");
    const result = useCatalog<Option>({ company: source.company, action: "categories" }, 0);
    const ids = source.categories;
    const items = result.items.filter(item => item.name.toLowerCase().includes(term.trim().toLowerCase()));
    const remove = (id: number) => change({ categories: ids.filter(value => value !== id) });
    return <div className="space-y-2">
        <label className="block text-sm font-medium">Categories ({ids.length}/24)
            <input type="search" className={control} placeholder="Find a category" value={term}
                onChange={event => setTerm(event.target.value)} />
        </label>
        <div className="max-h-48 overflow-y-auto rounded-lg border bg-background">
            <Status result={result} />
            {!result.loading && !result.error && !items.length && <p className="p-3 text-xs">No matching categories.</p>}
            {items.map(item => <label key={item.id} className="flex cursor-pointer items-center gap-2 px-3 py-2 text-sm hover:bg-muted">
                <input type="checkbox" checked={ids.includes(item.id)}
                    disabled={ids.length >= 24 && !ids.includes(item.id)}
                    onChange={event => event.target.checked ? change({ categories: [...ids, item.id] }) : remove(item.id)} />
                <span className="break-words">{item.name}</span>
            </label>)}
        </div>
        {!result.loading && !result.error && ids.filter(id => !result.items.some(item => item.id === id)).map(id =>
            <button type="button" key={id} className="block text-xs text-red-700 underline" onClick={() => remove(id)}>
                Remove unavailable category #{id}
            </button>)}
        <p className={note}>Includes active products directly in any checked category. New matches appear automatically.</p>
    </div>;
}

function Manual({ source, change }: { source: ProductSource; change: Change }) {
    const [method, setMethod] = useState<"title" | "id">("title");
    const [term, setTerm] = useState("");
    const [page, setPage] = useState(1);
    const { company, ids } = source;
    const valid = method === "title" || /^[1-9]\d{0,15}$/.test(term.trim());
    const matches = useCatalog<Option>(valid ? { company, action: method, term: term.trim(), page } : null, 250);
    const selected = useCatalog<Option>(ids.length ? { company, action: "selected", ids } : null, 0);
    const move = (i: number, direction: number) => {
        const copy = [...ids];
        [copy[i], copy[i + direction]] = [copy[i + direction], copy[i]];
        change({ ids: copy });
    };
    return <div className="space-y-3">
        <div className="grid grid-cols-2 gap-1 rounded-lg bg-muted p-1">
            {(["title", "id"] as const).map(key => <button key={key} type="button" aria-pressed={key === method}
                onClick={() => { setMethod(key); setTerm(""); setPage(1); }}
                className={"rounded-md p-2 text-xs font-medium " + (key === method ? "bg-background shadow-sm" : "text-muted-foreground")}>
                {key === "title" ? "By title" : "By product ID"}
            </button>)}
        </div>
        <div className="relative">
            <Search className="absolute left-3 top-5 size-4 text-muted-foreground" />
            <input className={control + " pl-9"} type="search" maxLength={150}
                aria-label={method === "id" ? "Exact product ID" : "Search product titles"}
                inputMode={method === "id" ? "numeric" : "search"}
                value={term} placeholder={method === "id" ? "Enter a numeric ID" : "Search product titles"}
                onChange={event => { setTerm(event.target.value); setPage(1); }} />
        </div>
        {!valid && term && <p className={note}>Enter a positive numeric product ID.</p>}
        {valid && <div className="overflow-hidden rounded-lg border">
            <div className="max-h-52 divide-y overflow-y-auto bg-background">
                <Status result={matches} />
                {!matches.loading && !matches.error && !matches.items.length && <p className="p-3 text-xs">No active products found.</p>}
                {matches.items.map(item => {
                    const chosen = ids.includes(item.id);
                    return <button type="button" key={item.id} disabled={chosen || ids.length >= 24}
                        onClick={() => change({ ids: [...ids, item.id] })}
                        className="flex w-full items-center gap-2 p-2 text-left text-sm hover:bg-muted disabled:opacity-60">
                        <span className="min-w-0 flex-1 break-words">{item.name} <small className="text-muted-foreground">#{item.id}</small></span>
                        {chosen ? <Check className="size-4 text-emerald-600" /> : <Plus className="size-4" />}
                    </button>;
                })}
            </div>
            {(page > 1 || matches.more) && <div className="flex items-center justify-between border-t p-2 text-xs">
                <button type="button" disabled={page === 1} className="disabled:opacity-40" onClick={() => setPage(page - 1)}>Previous</button>
                <span>Page {page}</span>
                <button type="button" disabled={!matches.more} className="disabled:opacity-40" onClick={() => setPage(page + 1)}>Next</button>
            </div>}
        </div>}
        <p className="text-sm font-medium" aria-live="polite">Selected products ({ids.length}/24)</p>
        <Status result={selected} />
        <ol className="space-y-1">
            {ids.map((id, i) => {
                const name = selected.items.find(item => item.id === id)?.name ?? (selected.loading || selected.error ? "" : "Unavailable");
                return <li key={id} className="flex items-center gap-1 rounded-lg border bg-background p-1.5 text-xs">
                    <span className="min-w-0 flex-1 break-words">{name} #{id}</span>
                    <button type="button" className={action} disabled={!i} aria-label={"Move #" + id + " up"} onClick={() => move(i, -1)}><ArrowUp size={14} /></button>
                    <button type="button" className={action} disabled={i === ids.length - 1} aria-label={"Move #" + id + " down"} onClick={() => move(i, 1)}><ArrowDown size={14} /></button>
                    <button type="button" className={action} aria-label={"Remove #" + id} onClick={() => change({ ids: ids.filter(v => v !== id) })}><X size={14} /></button>
                </li>;
            })}
        </ol>
        <p className={note}>Pick by title or exact ID. Use the arrows to set the order. These products stay selected if their names change.</p>
    </div>;
}

export default function ProductPicker({ value, onChange }: { value: unknown; onChange: (value: unknown) => void }) {
    const companies = (usePage().props.productCompanies as Option[] | undefined) ?? [];
    const source = sourceFrom(value);
    const change: Change = patch => onChange({ ...source, ...patch });
    const available = companies.some(c => c.id === source.company);
    return <div className="space-y-4 rounded-xl border bg-muted/20 p-3">
        <label className="block text-sm font-medium">Inventory company
            <select className={control} value={available ? String(source.company) : ""}
                onChange={event => onChange({ ...emptySource, company: Number(event.target.value) || null })}>
                <option value="">Choose a company</option>
                {companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
        </label>
        {!companies.length && <p className={note}>No active company is available for your account. Check inventory permissions and your employee record.</p>}
        {source.company !== null && !available && <p className="text-xs text-red-700">Company unavailable. Choose another company.</p>}
        {available && <>
            <label className="block text-sm font-medium">Select products
                <select className={control} value={source.mode}
                    onChange={event => change({ mode: event.target.value as ProductSource["mode"] })}>
                    <option value="category">By category</option>
                    <option value="manual">Pick by ID or title</option>
                    <option value="title">Title contains</option>
                </select>
            </label>
            {source.mode === "category" && <Categories key={source.company} source={source} change={change} />}
            {source.mode === "manual" && <Manual key={source.company} source={source} change={change} />}
            {source.mode === "title" && <div>
                <label className="block text-sm font-medium">Title contains
                    <input type="text" maxLength={150} value={source.title} placeholder="e.g. Plastol" className={control}
                        onChange={event => change({ title: event.target.value })} />
                </label>
                <p className={note}>Automatically includes current and future active products with this text in their title.</p>
            </div>}
            {source.mode !== "manual" && <div className="grid grid-cols-2 gap-2">
                <label className="text-sm font-medium">Order
                    <select className={control} value={source.sort} onChange={event => change({ sort: event.target.value as ProductSource["sort"] })}>
                        <option value="newest">Newest</option><option value="az">A to Z</option><option value="za">Z to A</option>
                    </select>
                </label>
                <label className="text-sm font-medium">Maximum
                    <select className={control} value={source.limit} onChange={event => change({ limit: Number(event.target.value) })}>
                        {Array.from({ length: 24 }, (_, i) => <option key={i} value={i + 1}>{i + 1}</option>)}
                    </select>
                </label>
            </div>}
        </>}
    </div>;
}
