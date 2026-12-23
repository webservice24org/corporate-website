import ApplicationLogo from '@/Components/ApplicationLogo';
import { Link } from '@inertiajs/react';
import { PropsWithChildren } from 'react';
import './guest-auth.css';
export default function Guest({ children }: PropsWithChildren) {
    return <main className="guest-auth min-h-screen bg-slate-950 p-4 sm:p-8">
        <div className="guest-shell mx-auto grid w-full max-w-5xl overflow-hidden rounded-3xl bg-white shadow-2xl md:grid-cols-2">
            <aside className="guest-aside relative flex flex-col justify-between overflow-hidden p-8 text-white sm:p-12">
                <Link href="/" className="relative z-10 inline-flex items-center gap-3 font-semibold"><ApplicationLogo className="h-12 w-12 fill-current"/> Back to website</Link>
                <div className="relative z-10 py-10"><p className="mb-3 text-sm font-bold uppercase tracking-widest text-teal-200">Customer portal</p><h2 className="text-3xl font-bold leading-tight sm:text-4xl">Your business. Your orders. One account.</h2><p className="mt-4 text-teal-100">Shop and manage orders as a customer, depot or dealer.</p></div>
                <p className="relative z-10 text-sm text-teal-100">Secure account access</p>
            </aside>
            <section className="guest-form p-6 sm:p-10">{children}</section>
        </div>
    </main>;
}
