import { Head, Link, router, useForm } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { ArrowLeft, Download, FileCheck2, FileText, Plus, Printer, Search, Settings2, EyeOff, Trash2 } from 'lucide-react';
import ERPLayout from '@/Layouts/erp-layout';
import RichTextEditor from '@/Components/Editor/RichTextEditor';
import AgreementRichPreview from './AgreementRichPreview';

const base='/erp/partner-agreements';
const field='mt-1.5 w-full min-w-0 rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-900 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-100';
const card='min-w-0 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6';
const primary='inline-flex items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50';
const secondary='inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';
const danger='inline-flex items-center justify-center gap-2 rounded-lg border border-red-200 bg-white px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50';
const muted='text-sm leading-6 text-slate-500';
type Kind='depot'|'dealer';
type State='draft'|'published'|'inactive'|'deleted';
type Action='publish'|'activate'|'deactivate'|'delete';
type Company={id:number;name:string};
type Partner={id:number;name:string;code:string|null;portal_ready:boolean};
type Agreement={id:number;number:string;company_name:string;recipient_name:string;partner_type:Kind;status:State;title:string;effective_from:string;effective_until:string|null;revision:number;published_at:string|null};
type Content={title:string;body:string;body_format?:'plain'|'html';company_signer:string;company_designation:string;partner_signer:string;partner_designation:string;witness1:string;witness2:string;width_mm:number;height_mm:number;first_top_mm:number;top_mm:number;bottom_mm:number;left_mm:number;right_mm:number;font_pt:number};
type Context={company:string;partner:string;company_address:string;partner_address:string;proprietor:string;type:string;effective_from:string;effective_until:string;agreement_no:string;status:State};
type Selection={companies:Company[];company:Company|null;type:Kind;q?:string};
type ListProps={screen:'index';rows:{data:Agreement[];total:number;current_page:number;last_page:number;prev_page_url:string|null;next_page_url:string|null};filters:{q?:string|null;type?:Kind|null;status?:State|null}};
type CreateProps=Selection&{screen:'create';partners:Partner[];more:boolean;hasTemplate:boolean;defaultFrom:string;defaultUntil:string};
type EditorProps={screen:'editor';companies?:Company[];company:Company|null;type:Kind;agreement:Agreement|null;template:{revision:number}|null;content:Content;context:Context};
type History={id:number;actor:string;from:string|null;to:string|null;reason:string|null;at:string|null};
type ShowProps={screen:'show';agreement:Agreement;context:Context;content:Content;history:History[];portalReady:boolean};
type Props=ListProps|CreateProps|EditorProps|ShowProps;
const cap=(s:string)=>s?s[0].toUpperCase()+s.slice(1):'';
const date=(s:string|null)=>s&&/^\d{4}-\d{2}-\d{2}$/.test(s)?new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(s+'T00:00:00Z')):'As agreed';

function Field({label,children,error}:{label:string;children:ReactNode;error?:string}) {
    return <label className="block text-sm font-medium text-slate-700">{label}{children}{error&&<span className="mt-1 block text-xs text-red-600">{error}</span>}</label>;
}
function Errors({errors}:{errors:Record<string,string|undefined>}) {
    const lines=Object.entries(errors).filter(([,v])=>v);
    return lines.length?<div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">{lines.map(([key,v])=><p key={key}>{v}</p>)}</div>:null;
}
function Header({title,subtitle,actions}:{title:string;subtitle?:string;actions?:ReactNode}) {
    return <div className="mb-6 flex flex-wrap items-start justify-between gap-4"><div>
        <div className="mb-2 flex items-center gap-2 text-sm font-medium text-indigo-600"><FileText className="size-4"/> CRM / Distribution</div>
        <h1 className="text-2xl font-bold text-slate-950 sm:text-3xl">{title}</h1>{subtitle&&<p className={'mt-2 '+muted}>{subtitle}</p>}</div>
        <div className="flex flex-wrap items-center gap-2">{actions}</div></div>;
}
function Back({href=base,label='All agreements'}:{href?:string;label?:string}) {
    return <Link href={href} className={secondary}><ArrowLeft className="size-4"/>{label}</Link>;
}
function Status({status}:{status:State}) {
    const tone=status==='published'?'bg-emerald-50 text-emerald-700':status==='deleted'?'bg-red-50 text-red-700':'bg-amber-50 text-amber-700';
    return <span className={'inline-flex rounded-full px-2.5 py-1 text-xs font-semibold '+tone}>{cap(status)}</span>;
}
function Actions({agreement:a,allowPublish=false}:{agreement:Agreement;allowPublish?:boolean}) {
    const [open,setOpen]=useState(false);
    const form=useForm({action:'delete' as Action,revision:a.revision,reason:'',reviewed:false});
    const begin=(action:Action)=>{form.setData({action,revision:a.revision,reason:'',reviewed:false});form.clearErrors();setOpen(true);};
    if(a.status==='deleted')return null;
    const action=form.data.action;
    return <>
        {a.status==='draft'&&allowPublish&&<button type="button" className={primary} onClick={()=>begin('publish')}><FileCheck2 className="size-4"/> Approve & publish</button>}
        {a.status==='published'&&<button type="button" className={secondary} onClick={()=>begin('deactivate')}><EyeOff className="size-4"/> Deactivate</button>}
        {a.status==='inactive'&&<button type="button" className={secondary} onClick={()=>begin('activate')}>Activate</button>}
        <button type="button" className={danger} onClick={()=>begin('delete')}><Trash2 className="size-4"/> Delete</button>
        <Dialog open={open} onClose={()=>{if(!form.processing)setOpen(false);}} className="relative z-[70]">
            <div className="fixed inset-0 bg-slate-950/50" aria-hidden="true"/>
            <div className="fixed inset-0 overflow-y-auto p-4"><div className="flex min-h-full items-center justify-center"><DialogPanel className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
                <DialogTitle className="text-lg font-bold">{action==='publish'?'Approve and publish':cap(action)} agreement?</DialogTitle>
                <p className="mt-2 text-sm font-semibold">{a.number} · {a.recipient_name}</p>
                <p className={'mt-2 '+muted}>{action==='delete'?'Remove from normal lists and partner access; the audit record will be retained.':action==='deactivate'?'Hide the agreement from the partner, including direct print links.':action==='publish'?'The reviewed document will become available to the matching linked partner. Published wording is locked. This does not record a signature or acceptance.':'Restore partner access to the original approved document without modifying its wording.'}</p>
                <form className="mt-4 space-y-4" onSubmit={e=>{e.preventDefault();form.post(base+'/'+a.id+'/lifecycle',{preserveScroll:true,onSuccess:()=>setOpen(false)});}}>
                    <Errors errors={form.errors}/>
                    <Field label="Reason"><textarea className={field} rows={3} required maxLength={1000} value={form.data.reason} onChange={e=>form.setData('reason',e.target.value)}/></Field>
                    <label className="flex items-start gap-2 text-sm"><input type="checkbox" required checked={form.data.reviewed} onChange={e=>form.setData('reviewed',e.target.checked)} className="mt-1"/>{action==='publish'?'I reviewed the final terms, parties and stamp-paper print preview.':'I confirm this change to agreement visibility.'}</label>
                    <div className="flex justify-end gap-2"><button type="button" className={secondary} disabled={form.processing} onClick={()=>setOpen(false)}>Cancel</button><button className={action==='delete'?danger:primary} disabled={form.processing||!form.data.reason.trim()||!form.data.reviewed}>{form.processing?'Saving…':action==='publish'?'Approve & publish':cap(action)}</button></div>
                </form>
            </DialogPanel></div></div>
        </Dialog>
    </>;
}

function DownloadPdf({id}:{id:number}) {
    return <a href={base+'/'+id+'/download'} className={secondary}><Download className="size-4"/> Download PDF</a>;
}

function Listing({rows,filters}:ListProps) {
    const [q,setQ]=useState(filters.q??'');const [type,setType]=useState<Kind|''>(filters.type??'');const [status,setStatus]=useState<State|''>(filters.status??'');
    const filter=(e:FormEvent)=>{e.preventDefault();router.get(base,{q,type,status},{preserveScroll:true});};
    return <>
        <Header title="Partner agreements" subtitle="Create, review and publish depot and dealer agreements." actions={<><Link href={base+'/template'} className={secondary}><Settings2 className="size-4"/> Agreement templates</Link><Link href={base+'/create'} className={primary}><Plus className="size-4"/> New agreement</Link></>}/>
        <form className={card+' mb-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4 xl:items-end'} onSubmit={filter}>
            <Field label="Search"><input className={field} value={q} onChange={e=>setQ(e.target.value)} placeholder="Number or business name"/></Field>
            <Field label="Partner type"><select className={field} value={type} onChange={e=>setType(e.target.value as Kind|'')}><option value="">All types</option><option value="depot">Depot</option><option value="dealer">Dealer</option></select></Field>
            <Field label="Status"><select className={field} value={status} onChange={e=>setStatus(e.target.value as State|'')}><option value="">All (excluding deleted)</option><option value="draft">Draft</option><option value="published">Published</option><option value="inactive">Inactive</option><option value="deleted">Deleted records</option></select></Field>
            <button className={primary}><Search className="size-4"/> Apply filters</button>
        </form>
        <div className="overflow-hidden rounded-xl border bg-white shadow-sm"><div className="overflow-x-auto"><table className="w-full text-left text-sm">
            <thead className="border-b bg-slate-50 text-xs uppercase text-slate-500"><tr>{['Agreement / partner','Company','Effective period','Status','Action'].map(v=><th key={v} className="px-5 py-4 whitespace-nowrap">{v}</th>)}</tr></thead>
            <tbody className="divide-y divide-slate-100">{rows.data.map(a=><tr key={a.id}><td className="px-5 py-4"><Link className="font-semibold text-indigo-700" href={base+'/'+a.id}>{a.number}</Link><p className="font-medium">{a.recipient_name}</p><span className="text-xs text-slate-500">{cap(a.partner_type)}</span></td>
                <td className="px-5 py-4">{a.company_name}</td><td className="whitespace-nowrap px-5 py-4">{date(a.effective_from)} – {date(a.effective_until)}</td><td className="px-5 py-4"><Status status={a.status}/></td><td className="px-5 py-4"><div className="flex min-w-[180px] flex-wrap gap-2"><Link href={base+'/'+a.id} className={secondary}>View</Link>{a.status!=='deleted'&&<DownloadPdf id={a.id}/>}<Actions key={a.id+':'+a.revision} agreement={a}/></div></td></tr>)}
                {!rows.data.length&&<tr><td colSpan={5} className="px-5 py-14 text-center text-slate-500">No agreements found.</td></tr>}</tbody>
        </table></div><div className="flex flex-wrap items-center justify-between gap-3 border-t px-5 py-4 text-sm text-slate-500"><span>{rows.total} agreements · Page {rows.current_page} of {rows.last_page}</span><div className="flex gap-2">{rows.prev_page_url&&<Link className={secondary} href={rows.prev_page_url}>Previous</Link>}{rows.next_page_url&&<Link className={secondary} href={rows.next_page_url}>Next</Link>}</div></div></div>
    </>;
}
function Selector({companies,company,type,q='',search,onLoading}:{companies:Company[];company:Company|null;type:Kind;q?:string;search:boolean;onLoading?:(v:boolean)=>void}) {
    const [selected,setSelected]=useState(String(company?.id??''));const [kind,setKind]=useState(type);const [keyword,setKeyword]=useState(q);const [loading,setLoading]=useState(false);
    const load=(id:string,t:Kind,k:string)=>{if(!id)return;router.get(base+(search?'/create':'/template'),{company_id:id,type:t,...(search?{q:k}:{})},{preserveScroll:true,preserveState:false,onStart:()=>{setLoading(true);onLoading?.(true);},onFinish:()=>{setLoading(false);onLoading?.(false);}});};
    return <form className={card+' mb-6 grid items-end gap-4 md:grid-cols-2 '+(search?'xl:grid-cols-4':'xl:grid-cols-3')} onSubmit={e=>{e.preventDefault();load(selected,kind,keyword);}}>
        <Field label="Issuing company"><select className={field} value={selected} disabled={loading} onChange={e=>{setSelected(e.target.value);setKeyword('');load(e.target.value,kind,'');}}>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
        <Field label="Partner type"><select className={field} value={kind} disabled={loading} onChange={e=>{const t=e.target.value as Kind;setKind(t);setKeyword('');load(selected,t,'');}}><option value="depot">Depot</option><option value="dealer">Dealer</option></select></Field>
        {search&&<Field label="Business name or code"><input className={field} disabled={loading} value={keyword} onChange={e=>setKeyword(e.target.value)} placeholder="Search CRM businesses"/></Field>}
        <button className={primary} disabled={loading||!selected}><Search className="size-4"/>{loading?'Loading…':search?'Find partners':'Open template'}</button>
    </form>;
}
function Create(p:CreateProps) {
    const [loading,setLoading]=useState(false);
    const form=useForm({company_id:p.company?.id??0,type:p.type,partner_id:'',effective_from:p.defaultFrom,effective_until:p.defaultUntil});
    const selected=p.partners.find(v=>String(v.id)===form.data.partner_id);
    return <><Header title="New partner agreement" subtitle="Choose the approved distribution partner." actions={<Back/>}/><Selector {...p} search onLoading={setLoading}/>
        {p.company?<form className={card+' space-y-5'} onSubmit={e=>{e.preventDefault();if(!loading&&selected)form.post(base);}}>
            <div className="flex flex-wrap items-center justify-between gap-3"><h2 className="font-semibold">{cap(p.type)} recipient</h2><Link className="text-sm font-medium text-indigo-600" href={base+'/template?company_id='+p.company.id+'&type='+p.type}>{p.hasTemplate?'Edit reusable template':'Set up reusable template'}</Link></div>
            <Errors errors={form.errors}/>
            <Field label={'Approved '+p.type}><select className={field} required disabled={loading||!p.partners.length} value={form.data.partner_id} onChange={e=>form.setData('partner_id',e.target.value)}><option value="">{p.partners.length?'Select business':'No eligible businesses'}</option>{p.partners.map(v=><option key={v.id} value={v.id}>{v.name} · {v.code??'#'+v.id}{v.portal_ready?'':' — Login not ready'}</option>)}</select></Field>
            <p className={muted}>{p.partners.length} eligible businesses{p.more?' shown; search for more.':'.'} {selected&&!selected.portal_ready&&'This draft can be prepared now; dashboard access requires a linked partner login.'}</p>
            <div className="grid gap-4 sm:grid-cols-2"><Field label="Effective from"><input type="date" className={field} required value={form.data.effective_from} onChange={e=>form.setData('effective_from',e.target.value)}/></Field><Field label="Effective until (optional)"><input type="date" className={field} min={form.data.effective_from} value={form.data.effective_until} onChange={e=>form.setData('effective_until',e.target.value)}/></Field></div>
            <button className={primary} disabled={!selected||form.processing||loading}>Create draft & edit</button>
        </form>:<div className={card}>No active company available.</div>}</>;
}
const tokens=['company','company_address','partner','partner_address','proprietor','type','effective_from','effective_until','agreement_no'] as const;
function expand(s:string,c:Context){return s.replace(/\{(company|company_address|partner|partner_address|proprietor|type|effective_from|effective_until|agreement_no)\}/g,(_,key:string)=>c[key as keyof Context]??'');}
function Preview({content:c,context:x,alreadyExpanded=false}:{content:Content;context:Context;alreadyExpanded?:boolean}) {
    const t=(s:string)=>alreadyExpanded?s:expand(s,x);
    const width=Math.max(150,c.width_mm||216);
    const margin=(mm:number)=>Math.max(0,mm||0)/width*100+'%';
    return <div className="overflow-auto rounded-lg bg-slate-100 p-3 sm:p-5" style={{containerType:'inline-size'}}>
        <div className="relative mx-auto max-w-[680px] bg-white text-slate-950 shadow-md" style={{minHeight:Math.max(210,c.height_mm||356)/width*100+'cqw',paddingTop:margin(c.first_top_mm),paddingBottom:margin(c.bottom_mm),paddingLeft:margin(c.left_mm),paddingRight:margin(c.right_mm),fontFamily:'Georgia, serif',fontSize:Math.min(16,Math.max(10,c.font_pt||12))+'px'}}>
            {x.status!=='published'&&<div className="pointer-events-none absolute left-0 right-0 top-[42%] text-center text-3xl font-bold tracking-widest text-slate-300/70">{x.status.toUpperCase()}</div>}
            <div className="relative"><div className="mb-5 border-b border-slate-300 pb-3 text-center"><h2 className="text-xl font-bold">{t(c.title)}</h2><p className="mt-1 text-xs text-slate-500">{x.agreement_no}</p></div>
                {c.body_format==='html'?<AgreementRichPreview html={c.body} expand={t} saved={alreadyExpanded}/>:<div className="whitespace-pre-wrap break-words leading-relaxed">{t(c.body)}</div>}
                <div className="mt-12 grid grid-cols-2 gap-6">{[[c.company_signer,c.company_designation,x.company],[c.partner_signer,c.partner_designation,x.partner]].map(([name,role,org],i)=><div key={i} className="border-t border-slate-700 pt-2 text-xs leading-5"><strong>{t(name)||'Signature'}</strong><p>{t(role)}</p><p>{org}</p></div>)}</div>
                <div className="mt-10 grid grid-cols-2 gap-6">{[c.witness1,c.witness2].map((w,i)=>w?<div key={i} className="border-t border-slate-700 pt-2 text-xs">{t(w)}</div>:<div key={i}/>)}</div>
            </div>
        </div>
    </div>;
}
type TextKey='title'|'body'|'company_signer'|'company_designation'|'partner_signer'|'partner_designation'|'witness1'|'witness2';
type NumberKey='width_mm'|'height_mm'|'first_top_mm'|'top_mm'|'bottom_mm'|'left_mm'|'right_mm'|'font_pt';
function Editor(p:EditorProps) {
    const [loading,setLoading]=useState(false);const [copied,setCopied]=useState('');
    const form=useForm({...p.content,company_id:p.company?.id??0,type:p.type,revision:p.agreement?.revision??p.template?.revision??0,effective_from:p.agreement?.effective_from??'',effective_until:p.agreement?.effective_until??''});
    const context={...p.context,effective_from:p.agreement?date(form.data.effective_from):p.context.effective_from,effective_until:p.agreement?date(form.data.effective_until):p.context.effective_until};
    const textInput=(key:TextKey,label:string)=> <Field label={label} error={form.errors[key]}><input className={field} value={form.data[key]} onChange={e=>form.setData(key,e.target.value)} required={key==='title'} maxLength={120}/></Field>;
    const numberInput=(key:NumberKey,label:string,min:number,max:number)=> <Field label={label} error={form.errors[key]}><input type="number" min={min} max={max} step={1} required className={field} value={form.data[key]} onChange={e=>form.setData(key,Number(e.target.value))}/></Field>;
    const copy=async(text:string)=>{try{await navigator.clipboard.writeText(text);setCopied('Copied '+text+' — paste into the editor.');}catch{setCopied('Copy unavailable. Type '+text+' in the editor.');}};
    const printUrl=p.agreement?base+'/'+p.agreement.id+'/print?preview=1':p.template&&p.company?base+'/template/print?company_id='+p.company.id+'&type='+p.type+'&preview=1':null;
    const canPrint=!!printUrl&&!form.isDirty&&!form.processing&&!loading;
    return <><Header title={p.agreement?'Edit agreement draft':'Agreement template editor'} subtitle={p.company?p.company.name+' · '+cap(p.type):undefined} actions={<Back href={p.agreement?base+'/'+p.agreement.id:base} label={p.agreement?'Review & publish':'All agreements'}/>}/>
        {!p.agreement&&<Selector companies={p.companies??[]} company={p.company} type={p.type} search={false} onLoading={setLoading}/>}
        {!p.company?<div className={card}>No active company available.</div>:<div className="grid min-w-0 items-start gap-5 2xl:grid-cols-[minmax(380px,1fr)_minmax(0,1fr)]">
            <form className={card+' space-y-5'} onSubmit={e=>{e.preventDefault();if(!loading)form.post(p.agreement?base+'/'+p.agreement.id+'/edit':base+'/template',{preserveScroll:true});}}>
                <Errors errors={form.errors}/>
                {p.agreement&&<div className="grid gap-4 sm:grid-cols-2"><Field label="Effective from"><input type="date" className={field} required value={form.data.effective_from} onChange={e=>form.setData('effective_from',e.target.value)}/></Field><Field label="Effective until (optional)"><input type="date" className={field} min={form.data.effective_from} value={form.data.effective_until} onChange={e=>form.setData('effective_until',e.target.value)}/></Field></div>}
                {textInput('title','Agreement title')}
                <div className="min-w-0 space-y-2"><div className="text-sm font-medium text-slate-700">Agreement description</div><RichTextEditor toolbar="icons" minHeight={340} value={form.data.body} onChange={html=>form.setData('body',html)}/>{form.errors.body&&<p className="text-xs text-red-600">{form.errors.body}</p>}</div>
                <div className="flex flex-wrap gap-1.5">{tokens.map(t=><button type="button" key={t} onClick={()=>void copy('{'+t+'}')} className="rounded-md border border-indigo-100 bg-indigo-50 px-2 py-1 text-xs text-indigo-700">{'{'+t+'}'}</button>)}<button type="button" className={secondary} onClick={()=>void copy('[[PAGE_BREAK]]')}>Copy page break</button></div>
                <p className={muted}>Click a placeholder to copy it, then paste at the cursor. To start a new printed page, paste the page-break marker on its own paragraph between sections. Replace the sample instructions with reviewed terms.</p>
                {copied&&<p role="status" className="text-xs text-indigo-700">{copied}</p>}
                <h2 className="border-t pt-4 font-semibold">Signatures & witnesses</h2>
                <div className="grid gap-3 sm:grid-cols-2">{textInput('company_signer','Company signatory')}{textInput('company_designation','Designation')}{textInput('partner_signer','Partner signatory')}{textInput('partner_designation','Designation')}{textInput('witness1','Witness 1 label')}{textInput('witness2','Witness 2 label')}</div>
                <h2 className="border-t pt-4 font-semibold">Stamp-paper print settings</h2>
                <p className="text-xs text-slate-500">Measure your actual paper and the preprinted header. Values are in millimeters; the first-page top margin reserves the stamp area.</p>
                <div className="flex flex-wrap gap-2"><button type="button" className={secondary} onClick={()=>{form.setData({...form.data,width_mm:210,height_mm:297});}}>A4</button><button type="button" className={secondary} onClick={()=>{form.setData({...form.data,width_mm:216,height_mm:356});}}>Legal</button></div>
                <div className="grid gap-3 sm:grid-cols-2">{numberInput('width_mm','Paper width',150,260)}{numberInput('height_mm','Paper height',210,500)}{numberInput('first_top_mm','First page top blank area',10,220)}{numberInput('top_mm','Following page top margin',10,60)}{numberInput('left_mm','Left margin',10,50)}{numberInput('right_mm','Right margin',10,50)}{numberInput('bottom_mm','Bottom margin',10,60)}{numberInput('font_pt','Text size (pt)',10,16)}</div>
                <button className={primary} disabled={loading||form.processing}>{form.processing?'Saving…':p.agreement?'Save draft':'Save reusable template'}</button>
            </form>
            <section className={card}><div className="mb-2 flex flex-wrap items-center justify-between gap-2"><h2 className="font-semibold">Live wording preview</h2><div className="flex flex-wrap items-center gap-2">{canPrint&&printUrl?<a className={secondary} href={printUrl} target="_blank" rel="noopener noreferrer"><Printer className="size-4"/> Print preview</a>:<button type="button" className={secondary} disabled><Printer className="size-4"/> Print preview</button>}{p.agreement&&(canPrint?<DownloadPdf id={p.agreement.id}/>:<button type="button" disabled className={secondary}><Download className="size-4"/> Download PDF</button>)}</div></div><p className={'mb-3 '+muted}>{canPrint?'Open the print dialog to see the actual page count and layout.':'Save changes to enable the print preview.'} The screen preview is approximate.</p><Preview content={form.data} context={context}/></section>
        </div>}
    </>;
}
function Details({agreement:a,content,context,history,portalReady}:ShowProps) {
    return <><Header title={a.number} subtitle={a.recipient_name+' · '+a.company_name} actions={<><Back/>{a.status==='draft'&&<Link className={secondary} href={base+'/'+a.id+'/edit'}>Edit draft</Link>}{a.status!=='deleted'&&<a href={base+'/'+a.id+'/print?preview=1'} target="_blank" rel="noopener noreferrer" className={secondary}><Printer className="size-4"/> Print preview</a>}{a.status!=='deleted'&&<DownloadPdf id={a.id}/>}<Actions agreement={a} allowPublish/></>}/>
        <div className={card+' mb-5 flex flex-wrap items-center justify-between gap-3'}><div className="flex flex-wrap gap-3"><Status status={a.status}/><span className="text-sm text-slate-600">{a.status==='published'?(portalReady?'Available to linked partner':'Waiting for eligible linked login'):'Not available to partner'}</span></div><span className="text-sm text-slate-600">{content.width_mm} × {content.height_mm} mm · First top margin {content.first_top_mm} mm</span></div>
        {a.status==='draft'&&<div className={card+' mb-5'}><h2 className="font-semibold">Review before publishing</h2><p className={'mt-2 '+muted}>This is a private draft. Test the print layout on plain paper and review the final wording. Publishing enables partner viewing and printing; signatures must be handled separately.</p></div>}
        <div className={card}><Preview content={content} context={context} alreadyExpanded/></div>
        {history.length>0&&<section className={card+' mt-5'}><h2 className="mb-3 font-semibold">Lifecycle history</h2><div className="divide-y">{history.map(h=><div key={h.id} className="py-3"><div className="flex flex-wrap justify-between gap-2"><strong className="text-sm">{cap(h.from??'')} → {cap(h.to??'')}</strong><span className="text-xs text-slate-500">{h.at} · {h.actor}</span></div><p className="mt-1 whitespace-pre-wrap text-sm text-slate-600">{h.reason}</p></div>)}</div></section>}
    </>;
}
export default function Index(p:Props) {
    return <ERPLayout><Head title="Partner agreements"/>{p.screen==='index'?<Listing key={JSON.stringify(p.filters)} {...p}/>:p.screen==='create'?<Create key={[p.company?.id,p.type,p.q].join(':')} {...p}/>:p.screen==='editor'?<Editor key={[p.company?.id,p.type,p.agreement?.id,p.agreement?.revision??p.template?.revision].join(':')} {...p}/>:<Details key={p.agreement.id+':'+p.agreement.revision} {...p}/>}</ERPLayout>;
}
