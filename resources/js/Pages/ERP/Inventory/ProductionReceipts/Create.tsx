import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import ERPLayout from '@/Layouts/erp-layout';
import { BASE, Back, Heading, Errors, input, panel, primary, secondary } from './shared';
import type { Company } from './shared';
type Product={id:number;name:string;product_code:string|null;cost_price:string|null;has_variants:boolean;unit:{short_name:string;decimal_places:number}|null;variants:{id:number;name:string;cost_price:string|null}[]};
export default function Create({companies,companyId,search,products,warehouses}:{companies:Company[];companyId:number|null;search:string;products:Product[];warehouses:{id:number;name:string;code:string}[]}){
    const [query,setQuery]=useState(search);
    const form=useForm({company_id:companyId?String(companyId):'',warehouse_id:'',product_id:'',product_variant_id:'',batch_number:'',quantity:'',notes:''});
    const product=products.find(p=>String(p.id)===form.data.product_id);
    const variant=product?.variants.find(v=>String(v.id)===form.data.product_variant_id);
    const cost=variant?.cost_price??product?.cost_price;
    const company=companies.find(c=>c.id===companyId);
    const valid=companyId&&product?.unit&&(!product.has_variants||variant)&&Number(cost)>0&&Number(form.data.quantity)>0&&form.data.warehouse_id&&form.data.batch_number.trim();
    return <ERPLayout><Head title="New production receipt"/><div className="space-y-5">
        <Heading title="New production receipt" subtitle="Create a draft for one finished product and batch."><Back/></Heading>
        <div className={panel+' grid gap-4 md:grid-cols-3'}>
            <label className="text-sm font-medium">Issuing company<select className={input} value={companyId??''} onChange={e=>router.get(BASE+'/create',{company_id:e.target.value||undefined},{preserveState:false})}><option value="">Select company</option>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
            <label className="text-sm font-medium">Find product<input className={input} disabled={!companyId} value={query} onChange={e=>setQuery(e.target.value)} placeholder="Name or product code"/></label><button type="button" className={secondary+' self-end'} disabled={!companyId} onClick={()=>router.get(BASE+'/create',{company_id:companyId,search:query},{preserveState:false})}>Find products</button>
        </div>
        {companyId&&<form onSubmit={e=>{e.preventDefault();form.post(BASE,{preserveScroll:true});}} className="grid items-start gap-5 xl:grid-cols-[1.3fr_1fr]">
            <section className={panel+' space-y-4'}><h2 className="text-lg font-semibold">Batch and finished goods</h2><Errors errors={form.errors}/>
                <label className="block text-sm font-medium">Production batch reference<input required maxLength={100} className={input} value={form.data.batch_number} onChange={e=>form.setData('batch_number',e.target.value)} placeholder="e.g. MFG-2026-001"/></label>
                <label className="block text-sm font-medium">Receiving warehouse<select required className={input} value={form.data.warehouse_id} onChange={e=>form.setData('warehouse_id',e.target.value)}><option value="">Select warehouse</option>{warehouses.map(w=><option key={w.id} value={w.id}>{w.name} ({w.code})</option>)}</select></label>
                <label className="block text-sm font-medium">Finished product<select required className={input} value={form.data.product_id} onChange={e=>form.setData({...form.data,product_id:e.target.value,product_variant_id:''})}><option value="">Select product</option>{products.map(p=><option key={p.id} value={p.id}>{p.name}{p.product_code?' — '+p.product_code:''}</option>)}</select><span className="text-xs text-slate-500">Up to 200 products; use the search to find others.</span></label>
                {product?.has_variants&&<label className="block text-sm font-medium">Variant<select required className={input} value={form.data.product_variant_id} onChange={e=>form.setData('product_variant_id',e.target.value)}><option value="">Select variant</option>{product.variants.map(v=><option key={v.id} value={v.id}>{v.name}</option>)}</select></label>}
                <label className="block text-sm font-medium">Accepted finished quantity {product?.unit?.short_name&&`(${product.unit.short_name})`}<input required inputMode="decimal" pattern="[0-9]+([.][0-9]{1,4})?" className={input} value={form.data.quantity} onChange={e=>form.setData('quantity',e.target.value)} placeholder="0.0000"/></label>
                <label className="block text-sm font-medium">Production notes<textarea className={input} rows={4} maxLength={2000} value={form.data.notes} onChange={e=>form.setData('notes',e.target.value)} placeholder="Batch details, production line or quality notes"/></label>
                <button className={primary} disabled={!valid||form.processing}>Create draft & review</button>
            </section>
            <aside className={panel+' space-y-4'}><h2 className="text-lg font-semibold">Production valuation</h2>
                <div className="rounded-xl bg-slate-50 p-4"><p className="text-sm text-slate-500">Making cost per base unit</p><p className="mt-1 text-2xl font-bold">{cost==null?'Not configured':`${company?.currency_code??''} ${Number(cost).toFixed(2)}`}</p><p className="text-sm text-slate-500">{variant?.cost_price!=null?'Variant making cost':'Product making cost'}</p></div>
                <div className="rounded-xl bg-indigo-50 p-4"><p className="text-sm text-indigo-700">Estimated receipt value</p><p className="mt-1 text-3xl font-bold text-indigo-900">{company?.currency_code} {Number.isFinite(Number(cost)*Number(form.data.quantity))?(Number(cost)*Number(form.data.quantity)).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}):'—'}</p></div>
                <div className="space-y-2 text-sm text-slate-600"><p>Drafts do not affect stock or accounts.</p><p>Posting debits finished-goods inventory and credits the accumulated production WIP balance. The server validates exact decimals and snapshots the cost.</p>{product&&!(Number(cost)>0)&&<p className="font-semibold text-amber-800">Set a positive making cost in the product or variant before continuing.</p>}</div>
            </aside>
        </form>}
    </div></ERPLayout>;
}
