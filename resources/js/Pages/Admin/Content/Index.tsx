import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Plus, Image as ImageIcon, Search } from 'lucide-react';
import AdminLayout from '@/Layouts/admin-layout';
import { useAuthorization } from '@/hooks/useAuthorization';

type Entry = { id:number; title:string; url:string; image:string|null; alt:string; date:string|null; status:'draft'|'published'; scheduled:boolean; publish_date:string|null };
type Props = { kind:'blogs'|'events'; filters:{q?:string;status?:string}; posts:{data:Entry[];total:number;prev_page_url:string|null;next_page_url:string|null} };
export default function Index({kind,filters,posts}:Props) {
    const {can}=useAuthorization();
    const name=kind==='blogs'?'Blog posts':'Events';
    const singular=kind==='blogs'?'blog post':'event';
    const base='/admin/'+kind;
    const [q,setQ]=useState(filters.q??'');
    const [status,setStatus]=useState(filters.status??'');
    return <AdminLayout><Head title={name}/><div className="mx-auto max-w-7xl space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-4">
            <div><h1 className="text-3xl font-bold text-slate-900">{name}</h1><p className="mt-1 text-slate-500">Manage drafts, publish content and update your website.</p></div>
            {can(kind+'.create')&&<Link href={base+'/create'} className="inline-flex items-center gap-2 rounded-xl bg-emerald-700 px-5 py-3 font-semibold text-white"><Plus size={18}/> New {singular}</Link>}
        </div>
        <form onSubmit={e=>{e.preventDefault();router.get(base,{q,status},{preserveState:true,replace:true});}} className="flex flex-wrap items-center gap-3 rounded-2xl border bg-white p-4">
            <div className="relative min-w-48 flex-1"><Search className="absolute left-3 top-3 text-slate-400" size={19}/><input aria-label="Search title" value={q} onChange={e=>setQ(e.target.value)} className="w-full rounded-xl border-slate-300 pl-10" placeholder="Search title..."/></div>
            <select aria-label="Status" value={status} onChange={e=>setStatus(e.target.value)} className="rounded-xl border-slate-300"><option value="">All statuses</option><option value="draft">Draft</option><option value="published">Published / scheduled</option></select>
            <button className="rounded-xl bg-slate-900 px-5 py-2.5 font-medium text-white">Apply filters</button>
            <Link href={base} onClick={()=>{setQ('');setStatus('');}} className="rounded-xl border px-4 py-2.5">Reset</Link>
        </form>
        <div className="overflow-hidden rounded-2xl border bg-white"><div className="overflow-x-auto"><table className="w-full min-w-[690px] text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr>{['Title','Status',kind==='events'?'Event date':'Publish date','Actions'].map(x=><th key={x} className="px-5 py-4 font-semibold">{x}</th>)}</tr></thead>
            <tbody className="divide-y">{posts.data.map(post=>{
                const editable=post.status==='draft'||can(kind+'.publish');
                return <tr key={post.id}><td className="px-5 py-4"><div className="flex items-center gap-4">{post.image?<img src={post.image} alt={post.alt} className="h-14 w-20 rounded-lg object-cover"/>:<div className="grid h-14 w-20 place-items-center rounded-lg bg-slate-100 text-slate-400"><ImageIcon size={22}/></div>}<span className="font-semibold text-slate-900">{post.title}</span></div></td>
                    <td className="px-5 py-4"><span className={'rounded-full px-3 py-1 text-xs font-semibold '+(post.scheduled?'bg-blue-50 text-blue-700':post.status==='published'?'bg-emerald-50 text-emerald-800':'bg-amber-50 text-amber-800')}>{post.scheduled?'Scheduled':post.status==='published'?'Published':'Draft'}</span></td>
                    <td className="px-5 py-4 text-slate-600">{post.date??'—'}</td>
                    <td className="px-5 py-4"><div className="flex flex-wrap gap-2">{editable&&can(kind+'.edit')&&<Link className="rounded-lg border px-3 py-2 hover:bg-slate-50" href={base+'/'+post.id+'/edit'}>Edit</Link>}
                    {post.status==='published'&&!post.scheduled&&<a href={post.url} target="_blank" rel="noopener noreferrer" className="rounded-lg border px-3 py-2 hover:bg-slate-50">View</a>}
                    {editable&&can(kind+'.delete')&&<button type="button" className="rounded-lg border border-red-200 px-3 py-2 text-red-700" onClick={()=>{if(confirm('Permanently delete this '+singular+'?'))router.delete(base+'/'+post.id,{preserveScroll:true});}}>Delete</button>}</div></td></tr>;
            })}</tbody>
        </table>{!posts.data.length&&<div className="p-12 text-center text-slate-500">No {name.toLowerCase()} found.</div>}</div>
        <div className="flex items-center justify-between border-t px-5 py-4 text-sm text-slate-500"><span>{posts.total} {name.toLowerCase()}</span><div className="flex gap-2">{posts.prev_page_url&&<Link href={posts.prev_page_url} className="rounded-lg border px-3 py-2">Previous</Link>}{posts.next_page_url&&<Link href={posts.next_page_url} className="rounded-lg border px-3 py-2">Next</Link>}</div></div>
        </div></div></AdminLayout>;
}
