import { Head, Link, router, useForm } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import { useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import ERPLayout from '@/Layouts/erp-layout';
import { Award, ArrowLeft, Plus, Search, Settings2, Printer, ShieldCheck, Trash2, Power, PowerOff } from 'lucide-react';

const base = '/erp/partner-certificates';
const input = 'mt-1.5 block w-full min-w-0 rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-900 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-100';
const primary = 'inline-flex items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50';
const secondary = 'inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';
const card = 'min-w-0 rounded-xl border border-slate-200 bg-white p-5 sm:p-6 shadow-sm';
const muted = 'text-sm leading-6 text-slate-500';
type Kind = 'depot' | 'dealer';
type Company = {id:number;name:string;timezone?:string};
type Partner = {id:number;name:string;code:string|null;portal_ready:boolean};
type Certificate = {id:number;number:string;recipient_name:string;company_name:string;partner_type:Kind;status:'draft'|'confirmed'|'inactive'|'revoked'|'deleted';display_status:string;valid_from:string;valid_until:string;revision:number;revocation_reason:string|null};
type Context = {recipient:string;company:string;type:Kind;from:string;until:string;number:string;status:string;issued:string|null};
type Design = {theme:'ivory'|'midnight';title:string;intro:string;body:string;footer:string;signer1_name:string;signer1_title:string;signer2_name:string;signer2_title:string};
type AssetKey = 'logo'|'signature1'|'signature2';
type Images = Record<AssetKey,string|null>;
type Pagination = {data:Certificate[];total:number;current_page:number;last_page:number;prev_page_url:string|null;next_page_url:string|null};
type SelectionProps = {companies:Company[];company:Company|null;type:Kind;q?:string};
type IndexProps = {screen:'index';sheetCss:string;rows:Pagination;filters:{q?:string|null;type?:Kind|null;status?:string|null}};
type CreateProps = SelectionProps & {screen:'create';sheetCss:string;partners:Partner[];more:boolean;hasTemplate:boolean;defaultFrom:string;defaultUntil:string};
type EditorProps = {screen:'editor';sheetCss:string;companies?:Company[];company:Company|null;type:Kind;certificate:Certificate|null;template:{revision:number}|null;design:Design;context:Context;images:Images};
type HistoryEvent = {id:number;action:string;actor:string;reason:string|null;from:string|null;to:string|null;at:string|null};
type ShowProps = {screen:'show';sheetCss:string;certificate:Certificate;context:Context;design:Design;images:Images;portalReady:boolean;history:HistoryEvent[]};
type Props = IndexProps|CreateProps|EditorProps|ShowProps;
const cap = (s:string) => s ? s[0].toUpperCase()+s.slice(1) : s;
function displayDate(value:string) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return '—';
    return new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(value+'T00:00:00Z'));
}
function Field({label,children,error}:{label:string;children:ReactNode;error?:string}) {
    return <label className="block text-sm font-medium text-slate-700">{label}{children}{error&&<span className="mt-1 block text-xs text-red-600">{error}</span>}</label>;
}
function Errors({errors}:{errors:Record<string,string|undefined>}) {
    const lines=Object.entries(errors).filter(([,message])=>!!message);
    return lines.length>0 ? <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">{lines.map(([key,message])=><p key={key}>{message}</p>)}</div> : null;
}
function Heading({title,subtitle,actions}:{title:string;subtitle?:string;actions?:ReactNode}) {
    return <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div><div className="mb-2 flex items-center gap-2 text-sm font-medium text-indigo-600"><Award className="size-4"/> CRM / Distribution</div>
            <h1 className="text-2xl font-bold text-slate-950 sm:text-3xl">{title}</h1>{subtitle&&<p className={'mt-2 '+muted}>{subtitle}</p>}</div>
        {actions&&<div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>;
}
function Back({href=base,label='All certificates'}:{href?:string;label?:string}) {
    return <Link href={href} className={secondary}><ArrowLeft className="size-4"/>{label}</Link>;
}
function Badge({status}:{status:string}) {
    const tone=status==='confirmed'?'bg-emerald-50 text-emerald-700':status==='draft'||status==='not yet valid'||status==='inactive'?'bg-amber-50 text-amber-700':status==='revoked'||status==='expired'||status==='deleted'?'bg-red-50 text-red-700':'bg-slate-100 text-slate-700';
    return <span className={'inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-semibold capitalize '+tone}>{status==='confirmed'?'Active':status}</span>;
}
type LifecycleAction = 'activate'|'deactivate'|'delete';
const destructive = 'inline-flex items-center justify-center gap-2 rounded-lg border border-red-200 bg-white px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50';
function LifecycleActions({certificate:c}:{certificate:Certificate}) {
    const [open,setOpen]=useState(false);
    const form=useForm({action:'delete' as LifecycleAction,revision:c.revision,reason:''});
    const action=form.data.action;
    const begin=(next:LifecycleAction)=>{
        form.setData({action:next,revision:c.revision,reason:''});
        form.clearErrors(); setOpen(true);
    };
    if(c.status==='deleted') return null;
    return <>
        {c.status==='confirmed'&&<button type="button" className={secondary} onClick={()=>begin('deactivate')}><PowerOff className="size-4"/> Deactivate</button>}
        {c.status==='inactive'&&<button type="button" className={secondary+' text-emerald-700'} onClick={()=>begin('activate')}><Power className="size-4"/> Activate</button>}
        <button type="button" className={destructive} onClick={()=>begin('delete')}><Trash2 className="size-4"/> Delete</button>
        <Dialog open={open} onClose={()=>{if(!form.processing)setOpen(false);}} className="relative z-[70]">
            <div className="fixed inset-0 bg-slate-950/50" aria-hidden="true"/>
            <div className="fixed inset-0 overflow-y-auto p-4"><div className="flex min-h-full items-center justify-center">
                <DialogPanel className="w-full max-w-lg rounded-2xl bg-white p-6 text-slate-900 shadow-xl">
                    <DialogTitle className="text-lg font-bold">{cap(action)} certificate?</DialogTitle>
                    <p className="mt-1 text-sm font-medium text-slate-800">{c.number} · {c.recipient_name}</p>
                    <p className={'mt-3 '+muted}>{action==='delete'?'This certificate will be removed from the normal list and all partner views. A read-only record remains under Deleted for audit. This cannot be undone here.':action==='deactivate'?'The partner will lose access, including through previously saved print links. You can activate this certificate again.':'This restores access for the eligible linked partner without changing the original certificate or issue date.'}</p>
                    <form className="mt-4 space-y-4" onSubmit={e=>{e.preventDefault();form.post(base+'/'+c.id+'/lifecycle',{preserveScroll:true,onSuccess:()=>setOpen(false)});}}>
                        <Errors errors={form.errors}/>
                        <Field label="Reason" error={form.errors.reason}><textarea className={input} required rows={3} maxLength={1000} value={form.data.reason} onChange={e=>form.setData('reason',e.target.value)} placeholder="Enter the reason for this action"/></Field>
                        <div className="flex flex-wrap justify-end gap-2"><button type="button" disabled={form.processing} onClick={()=>setOpen(false)} className={secondary}>Cancel</button>
                            <button type="submit" className={action==='delete'?'rounded-lg bg-red-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50':primary} disabled={form.processing||!form.data.reason.trim()}>{form.processing?'Saving…':cap(action)+' certificate'}</button></div>
                    </form>
                </DialogPanel>
            </div></div>
        </Dialog>
    </>;
}
function CertificateList({rows,filters}:IndexProps) {
    const [q,setQ]=useState(filters.q??'');
    const [type,setType]=useState<Kind|''>(filters.type??'');
    const [status,setStatus]=useState(filters.status??'');
    const [loading,setLoading]=useState(false);
    function filter(e:FormEvent) {
        e.preventDefault();
        router.get(base,{q,type,status},{preserveScroll:true,preserveState:false,onStart:()=>setLoading(true),onFinish:()=>setLoading(false)});
    }
    return <>
        <Heading title="Partner certificates" subtitle="Issue and manage certificates for approved depots and dealers." actions={<>
            <Link href={base+'/template'} className={secondary}><Settings2 className="size-4"/> Certificate templates</Link>
            <Link href={base+'/create'} className={primary}><Plus className="size-4"/> New certificate</Link>
        </>}/>
        <form className={card+' mb-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4 xl:items-end'} onSubmit={filter}>
            <Field label="Search"><input className={input} value={q} onChange={e=>setQ(e.target.value)} placeholder="Partner name or certificate no."/></Field>
            <Field label="Partner type"><select className={input} value={type} onChange={e=>setType(e.target.value as Kind|'')}><option value="">All types</option><option value="depot">Depot</option><option value="dealer">Dealer</option></select></Field>
            <Field label="Status"><select className={input} value={status} onChange={e=>setStatus(e.target.value)}><option value="">All (excluding deleted)</option><option value="draft">Draft</option><option value="confirmed">Active / confirmed</option><option value="inactive">Inactive</option><option value="revoked">Revoked</option><option value="deleted">Deleted records</option></select></Field>
            <button className={primary} disabled={loading}><Search className="size-4"/> Apply filters</button>
        </form>
        <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div className="overflow-x-auto"><table className="w-full text-left text-sm">
                <thead className="border-b bg-slate-50 text-xs uppercase text-slate-500"><tr>{['Certificate / recipient','Company','Validity','Status','Action'].map(x=><th key={x} className="whitespace-nowrap px-5 py-4 font-semibold">{x}</th>)}</tr></thead>
                <tbody className="divide-y divide-slate-100">{rows.data.map(c=><tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-5 py-4"><Link href={base+'/'+c.id} className="font-semibold text-indigo-700">{c.number}</Link><div className="mt-1 font-medium text-slate-900">{c.recipient_name}</div><span className="text-xs text-slate-500">{cap(c.partner_type)}</span></td>
                    <td className="px-5 py-4">{c.company_name}</td><td className="whitespace-nowrap px-5 py-4">{displayDate(c.valid_from)} – {displayDate(c.valid_until)}</td>
                    <td className="px-5 py-4"><Badge status={c.display_status}/></td><td className="px-5 py-4"><div className="flex min-w-[180px] flex-wrap items-center gap-2"><Link className={secondary} href={base+'/'+c.id}>View</Link><LifecycleActions key={c.id+':'+c.revision} certificate={c}/></div></td>
                </tr>)}
                {!rows.data.length&&<tr><td colSpan={5} className="px-5 py-14 text-center text-slate-500">No certificates found.</td></tr>}</tbody>
            </table></div>
            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-4 text-sm text-slate-500"><span>{rows.total} certificates · Page {rows.current_page} of {rows.last_page}</span><div className="flex gap-2">{rows.prev_page_url&&<Link className={secondary} href={rows.prev_page_url}>Previous</Link>}{rows.next_page_url&&<Link className={secondary} href={rows.next_page_url}>Next</Link>}</div></div>
        </div>
    </>;
}
function Selector({companies,company,type,q='',search,onLoading}:{companies:Company[];company:Company|null;type:Kind;q?:string;search:boolean;onLoading?:(v:boolean)=>void}) {
    const [selectedCompany,setCompany]=useState(String(company?.id??''));
    const [selectedType,setType]=useState(type);
    const [keyword,setKeyword]=useState(q);
    const [loading,setLoading]=useState(false);
    const request=(companyId:string,kind:Kind,query:string)=>{
        if (!companyId) return;
        router.get(base+(search?'/create':'/template'),{company_id:companyId,type:kind,...(search?{q:query}:{})},{
            preserveState:false,preserveScroll:true,
            onStart:()=>{setLoading(true);onLoading?.(true);},
            onFinish:()=>{setLoading(false);onLoading?.(false);},
        });
    };
    return <form onSubmit={e=>{e.preventDefault();request(selectedCompany,selectedType,keyword);}} className={card+' mb-6 grid items-end gap-4 md:grid-cols-2 '+(search?'xl:grid-cols-4':'xl:grid-cols-3')}>
        <Field label="Issuing company"><select className={input} value={selectedCompany} disabled={loading||!companies.length} onChange={e=>{setCompany(e.target.value);setKeyword('');request(e.target.value,selectedType,'');}}>{companies.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
        <Field label="Partner type"><select className={input} value={selectedType} disabled={loading} onChange={e=>{const kind=e.target.value as Kind;setType(kind);setKeyword('');request(selectedCompany,kind,'');}}><option value="depot">Depot</option><option value="dealer">Dealer</option></select></Field>
        {search&&<Field label="Business name or code"><input className={input} value={keyword} disabled={loading} onChange={e=>setKeyword(e.target.value)} placeholder="Search CRM businesses"/></Field>}
        <button className={primary} disabled={loading||!selectedCompany}><Search className="size-4"/>{loading?'Loading…':search?'Find partners':'Open template'}</button>
    </form>;
}
function NewCertificate(props:CreateProps) {
    const [loading,setLoading]=useState(false);
    const form=useForm({company_id:props.company?.id??0,type:props.type,partner_id:'',valid_from:props.defaultFrom,valid_until:props.defaultUntil});
    const selected=props.partners.find(p=>String(p.id)===form.data.partner_id);
    return <>
        <Heading title="New certificate" subtitle="Select a business from your active CRM distribution records." actions={<Back/>}/>
        <Selector {...props} search onLoading={setLoading}/>
        {!props.company?<div className={card}>No active company is available.</div>:<div className={card}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3"><h2 className="text-lg font-semibold">{cap(props.type)} recipient</h2><Link className="text-sm font-medium text-indigo-600" href={base+'/template?company_id='+props.company.id+'&type='+props.type}>{props.hasTemplate?'Edit reusable template':'Set up reusable template'}</Link></div>
            {!props.hasTemplate&&<p className={'mb-3 '+muted}>A draft starts with the default design until you save a reusable template.</p>}
            <form className="space-y-5" onSubmit={e=>{e.preventDefault();if(!loading&&selected)form.post(base);}}>
                <Errors errors={form.errors}/>
                <Field label={'Approved '+props.type} error={form.errors.partner_id}><select className={input} required value={form.data.partner_id} disabled={loading||!props.partners.length} onChange={e=>form.setData('partner_id',e.target.value)}>
                    <option value="">{props.partners.length?'Select business by name or code':'No eligible businesses'}</option>
                    {props.partners.map(p=><option key={p.id} value={p.id}>{p.name} · {p.code||'#'+p.id}{p.portal_ready?'':' — Login not ready'}</option>)}
                </select></Field>
                <p className={muted}>{props.partners.length} eligible {props.type}{props.partners.length===1?'':'s'}{props.more?' shown; narrow your search for additional results.':'.'} {!props.partners.length&&'Check the selected company and active CRM/application status.'}</p>
                {selected&&!selected.portal_ready&&<div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">This business can receive a certificate now. It will appear in its dashboard after the correct Depot/Dealer login is linked in CRM.</div>}
                {selected?.portal_ready&&<div className="flex items-center gap-2 text-sm font-medium text-emerald-700"><ShieldCheck className="size-4"/> Linked partner login is ready</div>}
                <div className="grid gap-4 sm:grid-cols-2"><Field label="Valid from"><input type="date" className={input} required value={form.data.valid_from} onChange={e=>form.setData('valid_from',e.target.value)}/></Field>
                    <Field label="Valid until"><input type="date" className={input} required min={form.data.valid_from} value={form.data.valid_until} onChange={e=>form.setData('valid_until',e.target.value)}/></Field></div>
                <button className={primary} disabled={loading||!selected||form.processing}>Create draft & preview</button>
            </form>
        </div>}
    </>;
}
function CertificateSheet({design,context,images}:{design:Design;context:Context;images:Images}) {
    const draft=context.status==='draft';
    const watermark=({'draft':'DRAFT','revoked':'REVOKED','inactive':'INACTIVE','deleted':'DELETED','expired':'EXPIRED','not yet valid':'NOT YET VALID'} as Record<string,string>)[context.status];
    return <div className="cert-stage"><article className="cert-sheet" data-theme={design.theme} aria-label="Certificate preview">
        <div className="cert-decoration nw"/><div className="cert-decoration se"/>
        <div className="cert-inner">
            <div className="cert-brand">{images.logo?<img className="cert-logo" src={images.logo} alt="Company logo"/>:draft&&<span className="cert-logo-placeholder">COMPANY LOGO</span>}
                <div className={'cert-company'+(context.company.length>70?' cert-long-company':'')}>{context.company}</div></div>
            <div className="cert-crown"><span>◆</span></div><div className="cert-title">{design.title}</div><div className="cert-intro">{design.intro}</div>
            <div className={'cert-recipient'+(context.recipient.length>65?' cert-long-recipient':'')}>{context.recipient}</div><div className="cert-statement">{design.body}</div>
            <div className="cert-validity">{context.from} &nbsp;—&nbsp; {context.until}</div><div className="cert-footer">{design.footer}</div>
            <div className="cert-signatures">{([1,2] as const).map(n=>{
                const image=images[n===1?'signature1':'signature2'];
                const name=n===1?design.signer1_name:design.signer2_name;
                const title=n===1?design.signer1_title:design.signer2_title;
                if(n===2&&!image&&!name&&!title)return null;
                return <div className="cert-signature" key={n}><div className="cert-sign-image">{image?<img src={image} alt="Authorized signature"/>:draft&&<span className="cert-sign-placeholder">Signature</span>}</div>
                    <div className="cert-sign-name">{name||(draft?'Authorized signatory':'')}</div><div className="cert-sign-title">{title}</div></div>;
            })}</div>
            <div className="cert-meta"><span>{context.number}</span><span>{context.issued?'Issued '+context.issued:cap(context.type)+' authorization'}</span></div>
        </div>{watermark&&<div className="cert-watermark">{watermark}</div>}
    </article></div>;
}
function useImagePreview(file:File|null,remove:boolean,saved:string|null) {
    const [preview,setPreview]=useState<{file:File;url:string}|null>(null);
    useEffect(()=>{
        if(!file||!['image/jpeg','image/png','image/webp'].includes(file.type)||file.size>1048576){setPreview(null);return;}
        const url=URL.createObjectURL(file);
        setPreview({file,url});
        return ()=>URL.revokeObjectURL(url);
    },[file]);
    return preview&&preview.file===file?preview.url:remove?null:saved;
}
function expandDesign(design:Design,context:Context):Design {
    const values:Record<string,string>={recipient:context.recipient,company:context.company,type:cap(context.type),valid_from:context.from,valid_until:context.until,certificate_no:context.number};
    const expand=(s:string)=>s.replace(/\{(recipient|company|type|valid_from|valid_until|certificate_no)\}/g,(_,key:string)=>values[key]);
    return {...design,title:expand(design.title),intro:expand(design.intro),body:expand(design.body),footer:expand(design.footer)};
}
function CertificateEditor(p:EditorProps) {
    const [selectLoading,setSelectLoading]=useState(false);
    const form=useForm({...p.design,company_id:p.company?.id??0,type:p.type,revision:p.certificate?.revision??p.template?.revision??0,
        valid_from:p.certificate?.valid_from??'',valid_until:p.certificate?.valid_until??'',
        logo_file:null as File|null,signature1_file:null as File|null,signature2_file:null as File|null,
        remove_logo:false,remove_signature1:false,remove_signature2:false});
    const logo=useImagePreview(form.data.logo_file,form.data.remove_logo,p.images.logo);
    const signature1=useImagePreview(form.data.signature1_file,form.data.remove_signature1,p.images.signature1);
    const signature2=useImagePreview(form.data.signature2_file,form.data.remove_signature2,p.images.signature2);
    const context={...p.context,from:p.certificate?displayDate(form.data.valid_from):p.context.from,until:p.certificate?displayDate(form.data.valid_until):p.context.until};
    const wording=(key:'title'|'intro'|'body'|'footer'|'signer1_name'|'signer1_title'|'signer2_name'|'signer2_title',label:string,maxLength:number,required=false,multiline=false)=>
        <Field label={label} error={form.errors[key]}>{multiline?<textarea className={input} rows={key==='body'?4:2} maxLength={maxLength} required={required} value={form.data[key]} onChange={e=>form.setData(key,e.target.value)}/>:<input className={input} maxLength={maxLength} required={required} value={form.data[key]} onChange={e=>form.setData(key,e.target.value)}/>}</Field>;
    const assetInput=(key:AssetKey,label:string)=>{
        const fileKey=(key+'_file') as 'logo_file'|'signature1_file'|'signature2_file';
        const removeKey=('remove_'+key) as 'remove_logo'|'remove_signature1'|'remove_signature2';
        return <div className="rounded-lg border border-dashed border-slate-200 bg-slate-50 p-3">
            <Field label={label} error={form.errors[fileKey]}><input className="mt-2 block w-full text-xs text-slate-600 file:mr-3 file:rounded-md file:border-0 file:bg-white file:px-3 file:py-2 file:font-medium" type="file" accept="image/jpeg,image/png,image/webp" onChange={e=>form.setData(fileKey,e.target.files?.[0]??null)}/></Field>
            {p.images[key]&&<label className="mt-3 flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" checked={form.data[removeKey]} onChange={e=>form.setData(removeKey,e.target.checked)}/> Remove saved image</label>}
        </div>;
    };
    return <>
        <Heading title={p.certificate?'Edit certificate draft':'Certificate template editor'} subtitle={p.company?p.company.name+' · '+cap(p.type):undefined} actions={<Back href={p.certificate?base+'/'+p.certificate.id:base} label={p.certificate?'Back to certificate':'All certificates'}/>}/>
        {!p.certificate&&<Selector companies={p.companies??[]} company={p.company} type={p.type} search={false} onLoading={setSelectLoading}/>}
        {!p.company?<div className={card}>No active company is available.</div>:<div className="grid min-w-0 items-start gap-5 2xl:grid-cols-[minmax(300px,0.9fr)_minmax(0,1.35fr)]">
            <form className={card+' order-2 space-y-5 2xl:order-1'} onSubmit={e=>{e.preventDefault();if(!selectLoading)form.post(p.certificate?base+'/'+p.certificate.id+'/edit':base+'/template',{forceFormData:true,preserveScroll:true});}}>
                <Errors errors={form.errors}/>
                {p.certificate&&<div className="grid gap-3 sm:grid-cols-2"><Field label="Valid from"><input className={input} type="date" required value={form.data.valid_from} onChange={e=>form.setData('valid_from',e.target.value)}/></Field><Field label="Valid until"><input className={input} type="date" required min={form.data.valid_from} value={form.data.valid_until} onChange={e=>form.setData('valid_until',e.target.value)}/></Field></div>}
                <Field label="Design"><select className={input} value={form.data.theme} onChange={e=>form.setData('theme',e.target.value as Design['theme'])}><option value="ivory">Ivory & gold</option><option value="midnight">Midnight & gold</option></select></Field>
                <h2 className="border-t border-slate-100 pt-4 text-base font-semibold">Wording</h2>
                {wording('title','Certificate title',75,true)}{wording('intro','Introduction',100,true)}{wording('body','Authorization details',420,true,true)}{wording('footer','Closing text',100,false,true)}
                <p className="text-xs leading-5 text-slate-500">Optional placeholders: {'{company}, {type}, {recipient}, {valid_from}, {valid_until}, {certificate_no}'}.</p>
                <h2 className="border-t border-slate-100 pt-4 text-base font-semibold">Company logo</h2>{assetInput('logo','Logo image')}
                <h2 className="border-t border-slate-100 pt-4 text-base font-semibold">First authorized signature</h2>
                {wording('signer1_name','Name',65)}{wording('signer1_title','Designation',80)}{assetInput('signature1','Signature image')}
                <h2 className="border-t border-slate-100 pt-4 text-base font-semibold">Second signature (optional)</h2>
                {wording('signer2_name','Name',65)}{wording('signer2_title','Designation',80)}{assetInput('signature2','Signature image')}
                <p className={muted}>PNG, JPG or WEBP; max 1 MB and 1800 × 1800 pixels per image. Images are stored privately.</p>
                <button className={primary} disabled={form.processing||selectLoading}>{form.processing?'Saving…':p.certificate?'Save draft':'Save template'}</button>
                <p className="text-xs text-slate-500">{p.certificate?'Saving does not publish this draft.':'New drafts use this template; existing certificates remain unchanged.'}</p>
            </form>
            <div className={card+' order-1 2xl:sticky 2xl:top-24 2xl:order-2'}><h2 className="mb-4 font-semibold">Live preview</h2><CertificateSheet design={expandDesign(form.data,context)} context={context} images={{logo,signature1,signature2}}/></div>
        </div>}
    </>;
}
function CertificateDetails({certificate:c,context,design,images,portalReady,history}:ShowProps) {
    const confirmForm=useForm({revision:c.revision,confirm:false});
    const revokeForm=useForm({revision:c.revision,reason:''});
    const previewLink=base+'/'+c.id+'/print';
    return <>
        <Heading title={c.number} subtitle={c.recipient_name+' · '+c.company_name} actions={<><Back/>{c.status==='draft'&&<Link href={base+'/'+c.id+'/edit'} className={secondary}>Edit draft</Link>}{c.status!=='deleted'&&<a href={previewLink} className={primary}><Printer className="size-4"/> Print view</a>}<LifecycleActions certificate={c}/></>}/>
        <div className={card+' mb-6 space-y-4'}><div className="flex flex-wrap items-center justify-between gap-3"><Badge status={context.status}/>{c.status==='inactive'||c.status==='deleted'||c.status==='revoked'?<span className="text-sm font-medium text-slate-600">Hidden from partner dashboard</span>:<span className={'text-sm font-medium '+(portalReady?'text-emerald-700':'text-amber-700')}>{portalReady?'Partner login ready':'Partner dashboard login not ready'}</span>}</div>
            <CertificateSheet design={design} context={context} images={images}/>
        </div>
        {c.status==='draft'?<form className={card+' space-y-4'} onSubmit={e=>{e.preventDefault();confirmForm.post(base+'/'+c.id+'/confirm',{preserveScroll:true});}}>
            <h2 className="text-lg font-semibold">Confirm & issue certificate</h2>
            <p className={muted}>{portalReady?'Confirmation publishes this exact certificate to the approved business dashboard.':'The certificate can be issued now; it will be available in the recipient dashboard once an eligible login is linked.'} Confirmed certificates cannot be edited.</p>
            <Errors errors={confirmForm.errors}/>
            <label className="flex items-start gap-2 text-sm text-slate-700"><input type="checkbox" className="mt-1" required checked={confirmForm.data.confirm} onChange={e=>confirmForm.setData('confirm',e.target.checked)}/>I have reviewed the CRM recipient, validity, wording, logo and authorized signatures.</label>
            <button className={primary} disabled={confirmForm.processing||!confirmForm.data.confirm}>Confirm & issue certificate</button>
        </form>:c.status==='confirmed'||c.status==='inactive'?<form className={card+' space-y-4'} onSubmit={e=>{e.preventDefault();if(window.confirm('Revoke this certificate? The partner will lose portal access.'))revokeForm.post(base+'/'+c.id+'/revoke',{preserveScroll:true});}}>
            <h2 className="text-lg font-semibold">Issued certificate</h2><p className={muted}>Confirmed {context.issued}. Corrections require revocation and a new certificate.</p>
            <Errors errors={revokeForm.errors}/>
            <Field label="Revocation reason"><textarea className={input} rows={3} required maxLength={1000} value={revokeForm.data.reason} onChange={e=>revokeForm.setData('reason',e.target.value)}/></Field>
            <button disabled={revokeForm.processing} className="rounded-lg bg-red-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Revoke certificate</button>
        </form>:c.status==='revoked'?<div className={card}><h2 className="text-lg font-semibold">Revoked</h2><p className="mt-2 whitespace-pre-wrap text-sm">{c.revocation_reason}</p><p className={'mt-2 '+muted}>Previously printed copies cannot be recalled.</p></div>:<div className={card}><h2 className="text-lg font-semibold">Deleted certificate</h2><p className={'mt-2 '+muted}>Read-only audit record. This certificate is not accessible to the partner. Previously printed copies cannot be recalled.</p></div>}
        {history.length>0&&<div className={card+' mt-6'}><h2 className="mb-3 text-lg font-semibold">Lifecycle history</h2>
            <p className="mb-3 text-xs text-slate-500">Latest {history.length} status changes</p>
            <div className="divide-y divide-slate-100">{history.map(event=><div key={event.id} className="py-3"><div className="flex flex-wrap items-center justify-between gap-2"><span className="text-sm font-semibold">{cap(event.from??'')} → {cap(event.to??'')}</span><span className="text-xs text-slate-500">{event.at} · {event.actor}</span></div><p className="mt-1 whitespace-pre-wrap text-sm text-slate-600">{event.reason}</p></div>)}</div>
        </div>}
    </>;
}
export default function Index(props:Props) {
    const view=props.screen==='index'?<CertificateList key={JSON.stringify(props.filters)} {...props}/>:
        props.screen==='create'?<NewCertificate key={[props.company?.id,props.type,props.q].join(':')} {...props}/>:
        props.screen==='editor'?<CertificateEditor key={[props.company?.id,props.type,props.certificate?.id,props.certificate?.revision??props.template?.revision].join(':')} {...props}/>:
        <CertificateDetails key={props.certificate.id+':'+props.certificate.revision} {...props}/>;
    return <ERPLayout><Head title="Partner certificates"><link rel="stylesheet" href={props.sheetCss}/></Head>{view}</ERPLayout>;
}
