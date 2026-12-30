import { Head, Link, useForm } from '@inertiajs/react';
import ERPLayout from '@/Layouts/erp-layout';
import { BASE, Heading, Flash, Status, input, panel, primary, secondary, money } from './shared';
import type { Company, Receipt } from './shared';
type Page = {data:Receipt[]; current_page:number; last_page:number; total:number; next_page_url:string|null; prev_page_url:string|null};
export default function Index({companies,filters,receipts,canCreate,totals}:{companies:Company[];filters:{company_id?:number;status?:string;search?:string;month?:string};receipts:Page;canCreate:boolean;totals:{currency_code:string;batches:number;total:string}[]}){
    const form=useForm({company_id:filters.company_id?String(filters.company_id):'',status:filters.status??'',search:filters.search??'',month:filters.month??''});
    return <ERPLayout><Head title="Manufacturing & production stock receipts"/><div className="space-y-5">
        <Heading title="Production stock receipts" subtitle="Record finished goods by manufacturing batch, at the configured making cost.">{canCreate&&<Link className={primary} href={BASE+'/create'}>+ New production receipt</Link>}</Heading><Flash/>
        <form className={panel+' grid gap-4 md:grid-cols-5'} onSubmit={e=>{e.preventDefault();form.get(BASE,{preserveState:true});}}>
            <label className="text-sm font-medium">Company<select className={input} value={form.data.company_id} onChange={e=>form.setData('company_id',e.target.value)}><option value="">All companies</option>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
            <label className="text-sm font-medium">Batch / product<input className={input} value={form.data.search} onChange={e=>form.setData('search',e.target.value)} placeholder="Search receipts"/></label>
            <label className="text-sm font-medium">Status<select className={input} value={form.data.status} onChange={e=>form.setData('status',e.target.value)}><option value="">All statuses</option><option value="draft">Draft</option><option value="posted">Posted</option><option value="cancelled">Cancelled</option></select></label>
            <label className="text-sm font-medium">Production month<input type="month" className={input} value={form.data.month} onChange={e=>form.setData('month',e.target.value)}/></label>
            <button className={primary+' self-end'} disabled={form.processing}>Apply filters</button>
        </form>
        {totals.length>0&&<div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{totals.map(t=><div key={t.currency_code} className={panel}><p className="text-sm text-slate-500">Posted production value · {t.batches} batches</p><p className="mt-1 text-2xl font-bold text-slate-900">{money(String(t.total),t.currency_code)}</p></div>)}</div>}
        <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white"><table className="w-full text-left text-sm"><thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr>{['Receipt / batch','Finished product','Warehouse','Quantity','Production value','Status','Date',''].map((h,i)=><th className="p-4" key={i}>{h}</th>)}</tr></thead><tbody className="divide-y divide-slate-100">
            {receipts.data.map(r=><tr key={r.id}><td className="p-4"><Link className="font-semibold text-indigo-700" href={BASE+'/'+r.id}>{r.batch_number}</Link><p className="text-xs text-slate-500">{r.number}</p></td><td className="p-4">{r.product?.name??'Product'}{r.variant&&<p className="text-xs text-slate-500">{r.variant.name}</p>}<p className="text-xs text-slate-500">{r.company?.name}</p></td><td className="p-4">{r.warehouse?.name}</td><td className="p-4 tabular-nums">{r.quantity} {r.unit?.short_name}</td><td className="p-4 font-semibold tabular-nums">{money(r.gl_amount,r.currency_code)}</td><td className="p-4"><Status value={r.status}/></td><td className="p-4 whitespace-nowrap">{r.document_date?.slice(0,10)}</td><td className="p-4"><Link className={secondary} href={BASE+'/'+r.id}>View</Link></td></tr>)}
            {!receipts.data.length&&<tr><td colSpan={8} className="p-12 text-center text-slate-500">No production receipts match these filters.</td></tr>}</tbody></table>
            <footer className="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-sm text-slate-500"><p>{receipts.total} receipts · Page {receipts.current_page} of {receipts.last_page}</p><div className="flex gap-2">{receipts.prev_page_url&&<Link className={secondary} href={receipts.prev_page_url}>Previous</Link>}{receipts.next_page_url&&<Link className={secondary} href={receipts.next_page_url}>Next</Link>}</div></footer>
        </div>
    </div></ERPLayout>;
}
