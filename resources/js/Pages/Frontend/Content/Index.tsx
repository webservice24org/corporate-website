import { Head, Link } from '@inertiajs/react';
import FrontendLayout from '@/Layouts/frontend-layout';
import { Card, type ContentCard } from '@/PageBuilder/sections/Content/ContentSections';
type Props={kind:'blogs'|'events';posts:{data:ContentCard[];total:number;prev_page_url:string|null;next_page_url:string|null};timezone:string};
export default function Index({kind,posts,timezone}:Props){
    const event=kind==='events';
    return <FrontendLayout><Head title={event?'Events':'Blog'}/><section className="bg-slate-50 py-16"><div className="mx-auto max-w-7xl px-6"><header className="mb-10"><h1 className="text-4xl font-bold tracking-tight text-slate-900">{event?'Events':'Latest articles'}</h1>{event&&<p className="mt-2 text-sm text-slate-500">Event times: {timezone}</p>}</header><div className="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">{posts.data.map(post=><Card key={post.id} item={post} event={event}/>)}</div>{!posts.data.length&&<p className="rounded-xl border bg-white p-10 text-center text-slate-500">No published {event?'events':'articles'} yet.</p>}<nav className="mt-8 flex justify-center gap-3">{posts.prev_page_url&&<Link href={posts.prev_page_url} className="rounded-lg border bg-white px-4 py-2">Previous</Link>}{posts.next_page_url&&<Link href={posts.next_page_url} className="rounded-lg border bg-white px-4 py-2">Next</Link>}</nav></div></section></FrontendLayout>;
}
