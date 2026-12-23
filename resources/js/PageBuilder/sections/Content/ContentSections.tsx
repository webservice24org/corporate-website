import { Link, usePage } from '@inertiajs/react';
import { ArrowRight, Award, CalendarDays, ImageIcon, MapPin } from 'lucide-react';
import type { ReactNode, CSSProperties } from 'react';
import type { PageProps } from '@/types';
import type { SectionSettings } from '../../types';
import {getContainerClass,getCustomClass,getHorizontalPadding,getSectionId,getSectionSpacing,getVisibilityClass} from '../../utils/sectionStyles';

export type ContentCard={id:number;title:string;url:string;image:string|null;alt:string;excerpt:string;date:string|null;end:string|null;venue:string|null};
type Feed={blogs:ContentCard[];upcoming:ContentCard[];past:ContentCard[]};
type Props={settings:SectionSettings;preview?:boolean;libraryPreview?:boolean};
type Cert={image?:string;caption?:string;issuer?:string;year?:string;alt?:string};
const value=(s:SectionSettings,k:string,fallback='')=>String(s[k]??fallback);
const color=(s:SectionSettings,k:string,fallback:string)=>/^#[0-9a-f]{6}$/i.test(value(s,k))?value(s,k):fallback;
const number=(s:SectionSettings,k:string,fallback:number,min:number,max:number)=>{const n=Number(s[k]??fallback);return Number.isFinite(n)?Math.max(min,Math.min(max,n)):fallback;};
const bool=(s:SectionSettings,k:string)=>s[k]===undefined||s[k]===true||s[k]==='1'||s[k]===1;
const imagePath=(input:unknown)=>{if(typeof input!=='string')return '';try{const url=new URL(input,'https://builder.invalid'); return /^\/storage\/page-builder\/[a-z0-9_-]+\.(jpg|jpeg|png|webp)$/i.test(url.pathname)?url.pathname:'';}catch{return '';}};
const grid=(settings:SectionSettings)=>'grid grid-cols-1 gap-6 sm:grid-cols-2 '+(Number(settings.columns)===2?'lg:grid-cols-2':Number(settings.columns)===4?'lg:grid-cols-4':'lg:grid-cols-3');
function Shell({settings,preview,children}:Props&{children:ReactNode}) {
    const background=imagePath(settings.background_image);
    const align=value(settings,'text_alignment','center');
    return <section id={getSectionId(settings)||undefined} className={getCustomClass(settings)+' '+(preview?'':getVisibilityClass(settings))} style={{...getSectionSpacing(settings),backgroundColor:color(settings,'background_color','#f8fafc'),backgroundImage:settings.background_type==='image'&&background?'url("'+background+'")':undefined,backgroundSize:'cover',backgroundPosition:'center',color:color(settings,'text_color','#475569')}}>
        <div className={getContainerClass(settings)+' mx-auto'} style={{paddingLeft:getHorizontalPadding(settings),paddingRight:getHorizontalPadding(settings)}}>
            {(settings.title||settings.description)?<div className={'mb-10 '+(align==='left'?'text-left':align==='right'?'text-right':'text-center')}><h2 className="font-bold leading-tight tracking-tight" style={{color:color(settings,'title_color','#0f172a'),fontSize:'clamp(24px, 4vw, '+number(settings,'title_font_size',38,16,80)+'px)'}}>{value(settings,'title')}</h2>{Boolean(settings.description)&&<p className={'mt-3 max-w-3xl leading-relaxed '+(align==='center'?'mx-auto':align==='right'?'ml-auto':'')} style={{fontSize:number(settings,'text_font_size',16,12,28)}}>{value(settings,'description')}</p>}</div>:null}
            {children}
        </div>
    </section>;
}
export function Card({item,event=false,preview=false,settings={}}:{item:ContentCard;event?:boolean;preview?:boolean;settings?:SectionSettings}) {
    const accent=color(settings,'accent_color','#047857');
    const style:CSSProperties={backgroundColor:color(settings,'card_color','#ffffff'),borderRadius:number(settings,'card_radius',18,0,40)};
    return <article className="group flex h-full flex-col overflow-hidden border border-slate-200/80 shadow-sm transition hover:-translate-y-1 hover:shadow-lg" style={style}>
        {item.image?<img src={item.image} loading="lazy" alt={item.alt} className="aspect-[16/10] w-full object-cover"/>:<div className="grid aspect-[16/10] place-items-center bg-slate-100 text-slate-400">{event?<CalendarDays size={42}/>:<ImageIcon size={42}/>}</div>}
        <div className="flex flex-1 flex-col p-5">
            {bool(settings,'show_date')&&item.date&&<p className="mb-2 flex items-center gap-2 text-sm font-medium" style={{color:accent}}><CalendarDays size={15}/>{item.date}{event&&item.end?' – '+item.end:''}</p>}
            <h3 className="text-xl font-bold leading-snug" style={{color:color(settings,'title_color','#0f172a')}}>{preview?item.title:<Link href={item.url} className="hover:underline">{item.title}</Link>}</h3>
            {event&&item.venue&&<p className="mt-2 flex items-start gap-2 text-sm"><MapPin className="mt-0.5 shrink-0" size={16}/>{item.venue}</p>}
            {bool(settings,'show_excerpt')&&item.excerpt&&<p className="mt-3 line-clamp-3 text-sm leading-relaxed" style={{color:color(settings,'text_color','#475569')}}>{item.excerpt}</p>}
            <div className="mt-auto pt-5">{preview?<span className="inline-flex items-center gap-2 text-sm font-semibold" style={{color:accent}}>Read more <ArrowRight size={16}/></span>:<Link href={item.url} className="inline-flex items-center gap-2 text-sm font-semibold hover:underline" style={{color:accent}}>{event?'Event details':'Read article'}<ArrowRight size={16}/></Link>}</div>
        </div>
    </article>;
}
function DynamicSection({settings,preview=false,libraryPreview=false,event}:Props&{event:boolean}) {
    const page=usePage<PageProps<{cmsContentFeed?:Feed}>>();
    const feed=page.props.cmsContentFeed;
    const rows=event?(settings.event_filter==='past'?feed?.past:settings.event_filter==='all'?[...(feed?.upcoming??[]),...(feed?.past??[])]:feed?.upcoming):feed?.blogs;
    const isPreview=preview||libraryPreview;
    const samples:ContentCard[]=Array.from({length:3},(_,i)=>({id:i+1,title:event?'Event title':'Article title',url:'#',image:null,alt:'',excerpt:'Published content will appear here automatically.',date:null,end:null,venue:null}));
    const items=(libraryPreview&&!rows?.length?samples:rows??[]).slice(0,number(settings,'limit',6,1,12));
    return <Shell settings={settings} preview={isPreview}>{items.length?<div className={grid(settings)}>{items.map(item=><Card key={item.id} item={item} event={event} preview={isPreview} settings={settings}/>)}</div>:<p className="rounded-xl border border-dashed border-slate-300 bg-white/80 p-9 text-center text-sm">{isPreview?'Publish '+(event?'events':'blog posts')+' in CMS to display them here.':'No '+(event?'events':'blog posts')+' to display yet.'}</p>}
        {bool(settings,'show_all')&&<div className="mt-8 text-center">{isPreview?<span className="inline-flex items-center gap-2 rounded-xl px-6 py-3 font-semibold text-white" style={{backgroundColor:color(settings,'accent_color','#047857')}}>{value(settings,'link_label',event?'All events':'All articles')}<ArrowRight size={16}/></span>:<Link href={'/content/'+(event?'events':'blogs')} className="inline-flex items-center gap-2 rounded-xl px-6 py-3 font-semibold text-white" style={{backgroundColor:color(settings,'accent_color','#047857')}}>{value(settings,'link_label',event?'All events':'All articles')}<ArrowRight size={16}/></Link>}</div>}
    </Shell>;
}
export function Blogs(props:Props){return <DynamicSection {...props} event={false}/>;}
export function Events(props:Props){return <DynamicSection {...props} event={true}/>;}
export function Certificates({settings,preview=false,libraryPreview=false}:Props){
    const isPreview=preview||libraryPreview;
    const saved=Array.isArray(settings.items)?settings.items as Cert[]:[];
    const items=(libraryPreview&&!saved.some(x=>imagePath(x.image))?Array.from({length:3},()=>({} as Cert)):saved).filter(x=>isPreview||imagePath(x.image));
    return <Shell settings={settings} preview={isPreview}>{items.length?<div className={grid(settings)}>{items.map((item,i)=>{
        const path=imagePath(item.image);
        const picture=path?<img src={path} alt={item.alt||item.caption||'Certificate'} loading="lazy" className="h-full w-full object-contain drop-shadow-sm"/>:<div className="flex h-full flex-col items-center justify-center gap-2 text-slate-400"><Award size={48}/><span className="text-sm">Upload certificate</span></div>;
        return <figure key={i} className="overflow-hidden border border-slate-200 shadow-sm transition hover:shadow-lg" style={{borderRadius:number(settings,'card_radius',18,0,40),backgroundColor:color(settings,'card_color','#ffffff')}}>
            <div className="bg-gradient-to-br from-slate-50 via-white to-slate-100 p-4" style={{height:number(settings,'image_height',270,150,500)}}>{path&&!isPreview?<a href={path} target="_blank" rel="noopener noreferrer" aria-label={'Open certificate '+(item.caption??'')} className="block h-full">{picture}</a>:picture}</div>
            <figcaption className="border-t border-slate-100 px-5 py-5 text-center"><h3 className="text-lg font-bold" style={{color:color(settings,'title_color','#0f172a')}}>{item.caption||(isPreview?'Certificate caption':'')}</h3>{(item.issuer||item.year)&&<p className="mt-1 text-sm" style={{color:color(settings,'accent_color','#047857')}}>{[item.issuer,item.year].filter(Boolean).join(' · ')}</p>}</figcaption>
        </figure>;
    })}</div>:isPreview?<p className="rounded-xl border border-dashed p-8 text-center">Add certificates from Content settings.</p>:null}</Shell>;
}
