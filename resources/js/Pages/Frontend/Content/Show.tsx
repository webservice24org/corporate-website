import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, CalendarDays, MapPin } from 'lucide-react';
import FrontendLayout from '@/Layouts/frontend-layout';
import type { ContentCard } from '@/PageBuilder/sections/Content/ContentSections';
import './content.css';
export default function Show({kind,post,timezone}:{kind:'blogs'|'events';post:ContentCard&{description:string};timezone:string}){
    const event=kind==='events';
    return <FrontendLayout><Head title={post.title}><meta name="description" content={post.excerpt}/></Head><article className="mx-auto max-w-5xl px-6 py-12 sm:py-16"><Link href={'/content/'+kind} className="inline-flex items-center gap-2 font-semibold text-emerald-700"><ArrowLeft size={18}/> All {event?'events':'articles'}</Link><h1 className="mt-6 break-words text-4xl font-bold leading-tight tracking-tight text-slate-900 sm:text-5xl">{post.title}</h1>
        {post.date&&<p className="mt-4 flex items-center gap-2 text-slate-600"><CalendarDays size={19}/>{post.date}{event&&post.end?' – '+post.end:''}{event?' ('+timezone+')':''}</p>}{event&&post.venue&&<p className="mt-2 flex items-center gap-2 text-slate-600"><MapPin size={19}/>{post.venue}</p>}
        {post.image&&<img src={post.image} alt={post.alt} className="mt-8 max-h-[540px] w-full rounded-2xl object-contain bg-slate-50"/>}
        <div className="cms-rich-content mt-10" dangerouslySetInnerHTML={{__html:post.description}}/>
    </article></FrontendLayout>;
}
