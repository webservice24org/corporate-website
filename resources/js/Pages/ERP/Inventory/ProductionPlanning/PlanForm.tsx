import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Plus, Trash2, Search, ArrowLeft } from 'lucide-react';
import ERPLayout from '@/Layouts/erp-layout';
import { Header, Field, Errors, Flash, PLANS, input, panel, primary, secondary } from './shared';
import type { Company, Plan } from './shared';

type Product={id:number;name:string;product_code:string|null;has_variants:boolean;unit:{id:number;short_name:string;decimal_places:number};variants:{id:number;name:string}[]};
type Warehouse={id:number;name:string;code:string};
type DraftLine={warehouse_id:string;product_id:string;product_variant_id:string;target_quantity:string};
type StoredLine={warehouse_id:number;product_id:number;product_variant_id:number|null;target_quantity:string};
type Body={company_id:string;revision:number|null;title:string;starts_on:string;ends_on:string;notes:string;lines:DraftLine[]};
const empty=():DraftLine=>({warehouse_id:'',product_id:'',product_variant_id:'',target_quantity:''});

export default function PlanForm({plan,lines,companyId,companies,products,warehouses,search,today,truncated}:{plan:Plan|null;lines:StoredLine[];companyId:number|null;companies:Company[];products:Product[];warehouses:Warehouse[];search:string;today:string|null;truncated:boolean}){
    const url=plan?PLANS+'/'+plan.id+'/edit':PLANS+'/create';
    const form=useForm<Body>({company_id:String(companyId??''),revision:plan?.revision??null,title:plan?.title??'',starts_on:plan?.starts_on??today??'',ends_on:plan?.ends_on??today??'',notes:plan?.notes??'',lines:lines.length?lines.map(l=>({warehouse_id:String(l.warehouse_id),product_id:String(l.product_id),product_variant_id:String(l.product_variant_id??''),target_quantity:String(l.target_quantity)})):[empty()]});
    const [query,setQuery]=useState(search);
    const [cached,setCached]=useState<Product[]>(products);
    useEffect(()=>{setCached(previous=>Array.from(new Map([...previous,...products].map(p=>[p.id,p])).values()));},[products]);
    const available=Array.from(new Map([...products,...cached.filter(p=>form.data.lines.some(l=>l.product_id===String(p.id)))].map(p=>[p.id,p])).values());
    const update=(i:number,patch:Partial<DraftLine>)=>form.setData('lines',form.data.lines.map((l,j)=>j===i?{...l,...patch}:l));
    function chooseCompany(id:string){if(form.isDirty&&!window.confirm('Change company and discard the unsaved plan?'))return;router.get(url,{...(id?{company_id:id}:{})},{preserveState:false,replace:true});}
    return <ERPLayout><Head title={plan?'Edit production plan':'Create production plan'}/><div className="space-y-5">
        <Header title={plan?'Edit production plan':'Create production plan'} subtitle="Define a planning window and the quantities to manufacture in each destination warehouse."><Link href={plan?PLANS+'/'+plan.id:PLANS} className={secondary}><ArrowLeft size={16}/> Back</Link></Header><Flash/>
        <form className="space-y-5" onSubmit={e=>{e.preventDefault();if(plan)form.put(PLANS+'/'+plan.id);else form.post(PLANS);}}>
            <Errors errors={form.errors as Record<string,string|undefined>}/>
            <section className={panel+' space-y-4'}><h2 className="text-lg font-semibold">Plan details</h2><div className="grid gap-4 lg:grid-cols-2">
            <Field label="Company"><select className={input} value={String(companyId??'')} disabled={!!plan} required onChange={e=>chooseCompany(e.target.value)}><option value="">Select company</option>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
            <Field label="Plan title"><input required maxLength={180} className={input} value={form.data.title} onChange={e=>form.setData('title',e.target.value)} placeholder="e.g. January block and chemical production"/></Field>
            <Field label="Planning start"><input required type="date" className={input} value={form.data.starts_on} onChange={e=>form.setData('starts_on',e.target.value)}/></Field>
            <Field label="Planning end"><input required type="date" min={form.data.starts_on||undefined} className={input} value={form.data.ends_on} onChange={e=>form.setData('ends_on',e.target.value)}/></Field>
            </div><Field label="Notes"><textarea className={input} rows={3} maxLength={3000} value={form.data.notes} onChange={e=>form.setData('notes',e.target.value)}/></Field></section>
            <section className={panel+' space-y-4'}><div className="flex flex-wrap items-center justify-between gap-3"><div><h2 className="text-lg font-semibold">Finished-product targets</h2><p className="text-xs text-slate-500">One target per product, variant and warehouse. Quantities are in the product base unit.</p></div><button type="button" className={secondary} disabled={!companyId||form.data.lines.length>=50} onClick={()=>form.setData('lines',[...form.data.lines,empty()])}><Plus size={16}/> Add target</button></div>
            {companyId?<><div className="flex items-end gap-2 rounded-xl bg-slate-50 p-3"><div className="flex-1"><Field label="Find catalog products"><input className={input} value={query} onChange={e=>setQuery(e.target.value)} placeholder="Product name or code"/></Field></div><button type="button" className={secondary} onClick={()=>router.get(url,{company_id:companyId,search:query},{preserveState:true,preserveScroll:true,replace:true})}><Search size={16}/> Find</button></div>{truncated&&<p className="text-sm text-amber-800">First 250 matching products shown. Search by name/code for more.</p>}
            {form.data.lines.map((line,i)=>{
                const p=available.find(x=>String(x.id)===line.product_id);
                return <div className="grid gap-3 rounded-xl border p-4 md:grid-cols-2 xl:grid-cols-[minmax(180px,1.4fr)_minmax(130px,1fr)_minmax(160px,1fr)_minmax(115px,0.7fr)_auto] xl:items-end" key={i}>
                    <Field label="Finished product"><select className={input} required value={line.product_id} onChange={e=>update(i,{product_id:e.target.value,product_variant_id:'',target_quantity:''})}><option value="">Select product</option>{line.product_id&&!p&&<option value={line.product_id}>Unavailable product — replace</option>}{available.map(p=><option key={p.id} value={p.id}>{p.name}{p.product_code?' · '+p.product_code:''}</option>)}</select></Field>
                    <Field label="Variant"><select className={input} required={!!p?.has_variants} disabled={!p?.has_variants} value={line.product_variant_id} onChange={e=>update(i,{product_variant_id:e.target.value})}><option value="">{p?.has_variants?'Select variant':'Not required'}</option>{p?.variants.map(v=><option key={v.id} value={v.id}>{v.name}</option>)}{line.product_variant_id&&!p?.variants.some(v=>String(v.id)===line.product_variant_id)&&<option value={line.product_variant_id}>Unavailable variant</option>}</select></Field>
                    <Field label="Destination warehouse"><select required className={input} value={line.warehouse_id} onChange={e=>update(i,{warehouse_id:e.target.value})}><option value="">Select warehouse</option>{warehouses.map(w=><option key={w.id} value={w.id}>{w.name}</option>)}{line.warehouse_id&&!warehouses.some(w=>String(w.id)===line.warehouse_id)&&<option value={line.warehouse_id}>Unavailable warehouse</option>}</select></Field>
                    <Field label={'Target quantity'+(p?.unit?' ('+p.unit.short_name+')':'')}><input required inputMode="decimal" className={input} value={line.target_quantity} onChange={e=>update(i,{target_quantity:e.target.value})} placeholder="0"/></Field>
                    <button type="button" aria-label={'Remove target '+(i+1)} className={secondary+' text-rose-700'} disabled={form.data.lines.length===1} onClick={()=>form.setData('lines',form.data.lines.filter((_,j)=>i!==j))}><Trash2 size={17}/></button>
                </div>
            })}</>:<p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">Choose an active company to load its product catalog and warehouses.</p>}
            </section><div className="flex flex-wrap gap-2"><button className={primary} disabled={form.processing||!companyId}>Save draft plan</button><Link href={plan?PLANS+'/'+plan.id:PLANS} className={secondary}>Cancel</Link></div>
        </form>
    </div></ERPLayout>;
}
