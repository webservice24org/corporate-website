import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
export const BASE = '/erp/inventory/production-receipts';
export const panel = 'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm';
export const input = 'mt-1 block w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500';
export const primary = 'inline-flex items-center justify-center rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50';
export const secondary = 'inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';
export type Company = { id:number; name:string; currency_code:string };
export type Receipt = { id:number; number:string; batch_number:string; company_id:number; company?:Company; warehouse?:{name:string}; product?:{name:string}; variant?:{name:string}|null; unit?:{short_name:string}; document_date:string; currency_code:string; quantity:string; unit_cost:string; total_cost:string; gl_amount:string; cost_source:string; notes:string|null; status:string; stock_movement_id:number|null; posted_at:string|null };
export function Status({value}:{value:string}) { const style = value === 'posted' ? 'bg-emerald-50 text-emerald-700' : value === 'draft' ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'; return <span className={`rounded-full px-3 py-1 text-xs font-medium capitalize ${style}`}>{value}</span>; }
export function Heading({title,subtitle,children}:{title:string;subtitle:string;children?:ReactNode}) { return <header className="flex flex-wrap items-center justify-between gap-3"><div><p className="text-sm font-medium text-indigo-600">Inventory / Manufacturing</p><h1 className="mt-1 text-2xl font-bold text-slate-900">{title}</h1><p className="mt-1 text-sm text-slate-600">{subtitle}</p></div>{children}</header>; }
export function Flash() { const flash = usePage().props.flash as {success?:string;error?:string}|undefined; return <>{flash?.success && <p role="status" className="rounded-xl bg-emerald-50 p-3 text-emerald-800">{flash.success}</p>}{flash?.error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-red-800">{flash.error}</p>}</>; }
export function Errors({errors}:{errors:Record<string,string|undefined>}) { return Object.values(errors).some(Boolean) ? <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{Object.entries(errors).map(([key,value])=>value&&<p key={key}>{value}</p>)}</div> : null; }
export function Back(){return <Link className={secondary} href={BASE}>All production receipts</Link>;}
export function money(amount:string,currency:string){return `${currency} ${Number(amount).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})}`;}
