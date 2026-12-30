import {Head,Link,useForm} from '@inertiajs/react';
import ERPLayout from '@/Layouts/erp-layout';
import {BASE,ORDERS,Heading,Metric,Flash,Errors,panel,secondary,cell,head,qty} from './shared';
import type {Bom,Line,Perms} from './shared';
export default function Detail({bom:b,lines,orders,permissions}:{bom:Bom;lines:Line[];orders:{id:number;number:string;status:string;target_quantity:string}[];permissions:Perms}){
 const form=useForm({company_id:b.company_id});
 return <ERPLayout><Head title={b.title}/><div className="space-y-5"><Heading title={b.title} subtitle={b.number+' · '+b.status+' · '+b.product_name+(b.variant_name?' · '+b.variant_name:'')} company={b.company_id} permissions={permissions} back/><Flash/><Errors errors={form.errors}/>
 <div className="grid gap-3 sm:grid-cols-3"><Metric label="Estimated materials per unit" value={qty(b.estimated_material_unit)+' '+b.currency_code}/><Metric label="Estimated conversion per unit" value={qty(b.estimated_conversion_unit)+' '+b.currency_code}/><Metric label="Reference selling price" value={qty(b.reference_sale_unit)+' '+b.currency_code}/></div>
 <section className={panel}><h2 className="font-semibold">Raw materials per 1 {b.unit_name}</h2><div className="mt-3 overflow-x-auto"><table className="w-full min-w-[650px] text-left"><thead className={head}><tr>{['Material','Warehouse','Quantity','Estimated unit cost'].map(x=><th key={x} className={cell}>{x}</th>)}</tr></thead><tbody className="divide-y">{lines.map(l=><tr key={l.id}><td className={cell}>{l.product_name}{l.variant_name?' · '+l.variant_name:''}</td><td className={cell}>{l.warehouse_name}</td><td className={cell}>{qty(l.quantity_per_unit)} {l.unit_name}</td><td className={cell}>{qty(l.estimated_unit_cost)} {b.currency_code}</td></tr>)}</tbody></table></div></section>
 <section className={panel}><h2 className="font-semibold">Orders using this frozen version</h2><div className="mt-3 divide-y">{orders.map(o=><div key={o.id} className="flex flex-wrap justify-between gap-2 py-3"><Link className="font-medium text-indigo-700" href={ORDERS+'/'+o.id}>{o.number}</Link><span>{qty(o.target_quantity)} {b.unit_name} · {o.status}</span></div>)}{!orders.length&&<p className="text-sm text-slate-500">No orders have frozen this version yet.</p>}</div></section>
 {permissions.manage&&b.status==='active'&&<button className={secondary+' text-rose-700'} disabled={form.processing} onClick={()=>{if(window.confirm('Archive this BOM for new orders? Frozen orders are unaffected.'))form.post(BASE+'/'+b.id+'/archive');}}>Archive version</button>}
 </div></ERPLayout>;
}
