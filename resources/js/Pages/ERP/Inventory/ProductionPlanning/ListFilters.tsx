import { Link, useForm } from '@inertiajs/react';
import { Filter } from 'lucide-react';
import { PLANS, ORDERS, Field, Errors, input, primary, secondary, panel, statusLabels } from './shared';
import type { Company, Filters } from './shared';
export default function ListFilters({companies,filters,orders=false}:{companies:Company[];filters:Filters;orders?:boolean}){
    const form=useForm({company_id:String(filters.company_id??''),status:filters.status??'',search:filters.search??'',from:filters.from??'',to:filters.to??'',priority:filters.priority??'',plan_id:String(filters.plan_id??'')});
    const url=orders?ORDERS:PLANS;
    return <form className={panel+' space-y-4'} onSubmit={e=>{e.preventDefault();form.get(url,{preserveState:true});}}>
        <Errors errors={form.errors}/><div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <Field label="Company"><select className={input} value={form.data.company_id} onChange={e=>form.setData('company_id',e.target.value)}><option value="">All companies</option>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
        <Field label={orders?'Order / product / work centre':'Plan title or number'}><input className={input} value={form.data.search} onChange={e=>form.setData('search',e.target.value)} placeholder="Search"/></Field>
        <Field label="Status"><select className={input} value={form.data.status} onChange={e=>form.setData('status',e.target.value)}><option value="">All statuses</option>{(orders?['draft','released','in_progress','completed','closed_short','cancelled']:['draft','released','completed','closed_short','cancelled']).map(s=><option key={s} value={s}>{statusLabels[s]}</option>)}</select></Field>
        <Field label="Schedule from"><input className={input} type="date" value={form.data.from} onChange={e=>form.setData('from',e.target.value)}/></Field>
        <Field label="Schedule to"><input className={input} type="date" value={form.data.to} onChange={e=>form.setData('to',e.target.value)}/></Field>
        {orders&&<Field label="Priority"><select className={input} value={form.data.priority} onChange={e=>form.setData('priority',e.target.value)}><option value="">All priorities</option>{['low','normal','high','urgent'].map(s=><option key={s} value={s}>{s}</option>)}</select></Field>}
        </div><div className="flex flex-wrap items-center gap-2"><button className={primary} disabled={form.processing}><Filter size={16}/> Apply filters</button><Link href={url} className={secondary}>Reset</Link>{orders&&form.data.plan_id&&<Link href={PLANS+'/'+form.data.plan_id} className={secondary}>View selected plan</Link>}</div>
    </form>
}
