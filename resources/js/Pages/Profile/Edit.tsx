import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import AdminLayout from '@/Layouts/admin-layout';
import ERPLayout from '@/Layouts/erp-layout';
import AccountingLayout from '@/Layouts/accounting-layout';
import TopbarProfile, { ProfileAvatar, type ProfilePanel } from '@/Components/Shared/TopbarProfile';
import NotificationBell from '@/Components/ERP/NotificationBell';
import { PageProps } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import { Building2, CalendarDays, UserRound, LogOut } from 'lucide-react';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';

export default function Edit({mustVerifyEmail, status, panel}: PageProps<{mustVerifyEmail: boolean; status?: string; panel?: ProfilePanel | null}>) {
    const user = usePage<PageProps>().props.auth.user;
    if (!user) return null;
    const content = <div className="mx-auto max-w-4xl space-y-6">
        <Head title="My profile" />
        <div><h1 className="text-2xl font-bold text-slate-900">My profile</h1><p className="mt-1 text-sm text-slate-500">Manage your account information and password.</p></div>
        <div className="flex items-center gap-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <ProfileAvatar name={user.name} photo={user.profile_photo} className="size-16"/>
            <div className="min-w-0"><h2 className="break-words text-lg font-semibold">{user.name}</h2><p className="break-all text-sm text-slate-500">{user.email}</p></div>
        </div>
        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"><UpdateProfileInformationForm mustVerifyEmail={mustVerifyEmail} status={status} panel={panel} className="max-w-xl"/></div>
        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"><UpdatePasswordForm className="max-w-xl"/></div>
        {!panel && <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8"><DeleteUserForm className="max-w-xl"/></div>}
    </div>;
    if (panel === 'cms') return <AdminLayout>{content}</AdminLayout>;
    if (panel === 'erp') return <ERPLayout>{content}</ERPLayout>;
    if (panel === 'accounting') return <AccountingLayout>{content}</AccountingLayout>;
    if (panel === 'employee') return <div className="min-h-screen bg-slate-100 text-slate-900 lg:flex">
        <aside className="flex shrink-0 flex-col gap-3 bg-slate-950 p-4 text-white lg:min-h-screen lg:w-64">
            <div className="flex items-center gap-3 border-b border-slate-800 pb-4"><div className="rounded-xl bg-indigo-600 p-3"><Building2 size={20}/></div><div className="font-semibold">Corporate ERP<p className="text-xs font-normal text-slate-400">Employee portal</p></div></div>
            <Link href="/employee/attendance" className="flex items-center gap-3 rounded-lg px-4 py-3 text-sm hover:bg-slate-800"><CalendarDays size={18}/>My attendance</Link>
            <Link href="/profile?panel=employee" className="flex items-center gap-3 rounded-lg bg-indigo-600 px-4 py-3 text-sm"><UserRound size={18}/>My profile</Link>
            <Link href="/logout" method="post" as="button" className="mt-auto flex items-center gap-3 rounded-lg px-4 py-3 text-sm hover:bg-slate-800"><LogOut size={18}/>Sign out</Link>
        </aside>
        <div className="min-w-0 flex-1"><header className="flex items-center justify-between border-b bg-white px-4 py-3 sm:px-8"><span className="font-semibold">My profile</span><div className="flex items-center gap-2">{(user.is_super_admin || user.permissions?.includes('erp.attendance-records.view')) && <NotificationBell/>}<TopbarProfile user={user} panel="employee"/></div></header><main className="p-4 sm:p-8">{content}</main></div>
    </div>;
    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Profile</h2>}><div className="p-4 sm:p-8">{content}</div></AuthenticatedLayout>;
}
