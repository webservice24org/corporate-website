import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ArrowLeft, CalendarDays, ImagePlus, Globe, Save } from 'lucide-react';
import RichTextEditor from '@/Components/Editor/RichTextEditor';
import AdminLayout from '@/Layouts/admin-layout';
import { useAuthorization } from '@/hooks/useAuthorization';

type Status='draft'|'published';
type Post={id:number;title:string;slug:string;description:string;excerpt:string|null;featured_image:string|null;featured_alt:string|null;status:Status;scheduled?:boolean;published_at:string|null;event_start:string|null;event_end:string|null;venue:string|null};
type Props={kind:'blogs'|'events';post:Post|null;timezone:string};
const input='w-full rounded-xl border-slate-300 text-slate-900 focus:border-emerald-600 focus:ring-emerald-600';
const panel='rounded-2xl border border-slate-200 bg-white p-5 shadow-sm';
export default function Edit({kind,post,timezone}:Props) {
    const {can}=useAuthorization();
    const event=kind==='events';
    const noun=event?'event':'blog post';
    const base='/admin/'+kind;
    const form=useForm({
        title:post?.title??'',slug:post?.slug??'',description:post?.description??'',excerpt:post?.excerpt??'',
        featured_alt:post?.featured_alt??'',featured_image:null as File|null,remove_image:false as boolean,
        status:(post?.status??'draft') as Status,published_at:post?.published_at??'',event_start:post?.event_start??'',event_end:post?.event_end??'',venue:post?.venue??'',
    });
    const [preview,setPreview]=useState<string|null>(null);
    useEffect(()=>{
        if(!form.data.featured_image){setPreview(null);return;}
        const url=URL.createObjectURL(form.data.featured_image);setPreview(url);
        return ()=>URL.revokeObjectURL(url);
    },[form.data.featured_image]);
    const image=preview??(form.data.remove_image?null:post?.featured_image);
    const submit=(status:Status)=>{
        if(post?.status==='published'&&status==='draft'&&!confirm('Unpublish this '+noun+' and save as draft?'))return;
        form.transform(data=>({...data,status,...(post?{_method:'PUT'}:{})}));
        form.post(post?base+'/'+post.id:base,{forceFormData:true,preserveScroll:true,onSuccess:(page)=>{const saved=page.props.post as Post|null|undefined;if(saved)form.setData({...form.data,title:saved.title,slug:saved.slug,description:saved.description,excerpt:saved.excerpt??'',featured_alt:saved.featured_alt??'',featured_image:null,remove_image:false,status:saved.status,published_at:saved.published_at??'',event_start:saved.event_start??'',event_end:saved.event_end??'',venue:saved.venue??''});}});
    };
    const errors=Object.entries(form.errors);
    return <AdminLayout><Head title={(post?'Edit ':'New ')+noun}/><div className="mx-auto max-w-[1500px] space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3"><div><Link href={base} className="inline-flex items-center gap-2 text-sm font-medium text-slate-500 hover:text-emerald-700"><ArrowLeft size={16}/>{event?'Events':'Blog posts'}</Link><h1 className="mt-2 text-3xl font-bold text-slate-900">{post?'Edit':'Create'} {noun}</h1></div>
        {post?.status==='published'&&!post.scheduled&&<a href={'/content/'+kind+'/'+post.slug} target="_blank" rel="noopener noreferrer" className="rounded-xl border bg-white px-4 py-2.5">View published page</a>}</div>
        {errors.length>0&&<div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"><p className="font-semibold">Please correct the following:</p><ul className="mt-1 list-inside list-disc">{errors.map(([key,error])=><li key={key}>{error}</li>)}</ul></div>}
        <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_340px] lg:grid-cols-[minmax(0,1fr)_300px]">
            <div className="min-w-0 space-y-6">
                <div className={panel+' space-y-5'}>
                    <label className="block"><span className="mb-2 block text-sm font-semibold">Title *</span><input className={input+' text-xl font-semibold'} value={form.data.title} onChange={e=>form.setData('title',e.target.value)} maxLength={200} placeholder={event?'Event title':'Post title'}/></label>
                    <label className="block"><span className="mb-2 block text-sm font-semibold">URL slug</span><input className={input} value={form.data.slug} onChange={e=>form.setData('slug',e.target.value)} maxLength={180} placeholder="Automatically generated from title"/><span className="mt-1 block break-all text-xs text-slate-500">/content/{kind}/{form.data.slug||'your-title'}</span></label>
                    <div><label className="mb-2 block text-sm font-semibold">Description</label><RichTextEditor value={form.data.description} onChange={(html:string)=>form.setData('description',html)} minHeight={400} uploadUrl={base+'/editor-image'}/><p className="mt-2 text-xs text-slate-500">If editing HTML in code view, return to Visual mode before saving.</p></div>
                    <label className="block"><span className="mb-2 block text-sm font-semibold">Excerpt</span><textarea rows={3} className={input} maxLength={500} value={form.data.excerpt} onChange={e=>form.setData('excerpt',e.target.value)} placeholder="Optional short summary for cards"/><span className="text-xs text-slate-500">{form.data.excerpt.length}/500</span></label>
                </div>
                {event&&<div className={panel+' space-y-4'}><h2 className="flex items-center gap-2 text-lg font-bold"><CalendarDays size={20}/> Event details</h2><div className="grid gap-4 sm:grid-cols-2"><label className="block"><span className="mb-2 block text-sm font-semibold">Starts *</span><input type="datetime-local" className={input} value={form.data.event_start} onChange={e=>form.setData('event_start',e.target.value)}/></label><label className="block"><span className="mb-2 block text-sm font-semibold">Ends (optional)</span><input type="datetime-local" className={input} value={form.data.event_end} onChange={e=>form.setData('event_end',e.target.value)}/></label></div><label className="block"><span className="mb-2 block text-sm font-semibold">Venue / location</span><input className={input} value={form.data.venue} onChange={e=>form.setData('venue',e.target.value)} maxLength={255}/></label><p className="text-xs text-slate-500">Event dates use {timezone}.</p></div>}
            </div>
            <aside className="space-y-5">
                <div className={panel+' space-y-4'}><h2 className="flex items-center gap-2 text-lg font-bold"><Globe size={19}/> Publishing</h2>
                    <div className="flex justify-between rounded-lg bg-slate-50 px-3 py-2 text-sm"><span className="text-slate-600">Saved status</span><span className="font-semibold capitalize">{post?.scheduled?'scheduled':post?.status??'draft'}</span></div>
                    {can(kind+'.publish')&&<label className="block"><span className="mb-2 block text-sm font-semibold">Publish date / schedule</span><input type="datetime-local" className={input} value={form.data.published_at} onChange={e=>form.setData('published_at',e.target.value)}/><span className="mt-1 block text-xs text-slate-500">Leave blank to publish now. {timezone}.</span></label>}
                    <button type="button" disabled={form.processing} onClick={()=>submit('draft')} className="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-300 px-4 py-2.5 font-semibold disabled:opacity-50"><Save size={16}/> {post?.status==='published'?'Unpublish to draft':'Save draft'}</button>
                    {can(kind+'.publish')&&<button type="button" disabled={form.processing} onClick={()=>submit('published')} className="w-full rounded-xl bg-emerald-700 px-4 py-3 font-semibold text-white disabled:opacity-50">{form.processing?'Saving…':post?.status==='published'?'Update publication':'Publish / schedule'}</button>}
                </div>
                <div className={panel+' space-y-4'}><h2 className="text-lg font-bold">Featured image</h2>{image?<img src={image} alt={form.data.featured_alt||form.data.title} className="aspect-[4/3] w-full rounded-xl bg-slate-100 object-cover"/>:<div className="grid aspect-[4/3] place-items-center rounded-xl border border-dashed border-slate-300 bg-slate-50 text-center text-slate-400"><div><ImagePlus className="mx-auto mb-2" size={30}/><span className="text-sm">No featured image</span></div></div>}
                    <label className="block cursor-pointer rounded-xl border px-3 py-2.5 text-center text-sm font-semibold hover:bg-slate-50">{image?'Replace image':'Choose featured image'}<input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp" onChange={e=>{const file=e.target.files?.[0];if(file){form.setData({...form.data,featured_image:file,remove_image:false});}e.target.value='';}}/></label>
                    {image&&<button type="button" onClick={()=>form.setData({...form.data,featured_image:null,remove_image:true})} className="text-sm font-medium text-red-700">Remove image</button>}
                    <label className="block"><span className="mb-2 block text-sm font-semibold">Image alt text</span><input className={input} value={form.data.featured_alt} maxLength={200} onChange={e=>form.setData('featured_alt',e.target.value)}/></label><p className="text-xs text-slate-500">JPG, PNG or WEBP. Maximum 5 MB.</p>
                </div>
            </aside>
        </div></div></AdminLayout>;
}
