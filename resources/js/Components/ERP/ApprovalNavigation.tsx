import { Link, usePage } from '@inertiajs/react';
import type { PageProps } from '@/types';

export default function ApprovalNavigation() {
    const page = usePage<PageProps>();
    const user = page.props.auth.user;
    const can = (permission: string) => Boolean(user?.is_super_admin || user?.permissions.includes(permission));
    const path = page.url.split('?')[0];
    const items = [
        { label: 'My approval inbox', href: '/erp/approvals', permission: 'erp.approval-inbox.view' },
        { label: 'Workflow administration', href: '/erp/approval-workflows', permission: 'erp.approval-workflows.view' },
        { label: 'Leave cancellation reviews', href: '/erp/leave-cancellations', permission: 'erp.leave-cancellations.view' },
        { label: 'Leave pilot preparation', href: '/erp/approval-leave-pilot', permission: 'erp.approval-workflows.view' },
    ].filter(item => can(item.permission));

    if (items.length === 0) return null;

    return (
        <nav aria-label="Approval workspace" className="space-y-1">
            <p className="px-3 pt-3 text-xs font-semibold uppercase tracking-wider text-slate-400">Approvals</p>
            {items.map(item => {
                const active = path === item.href || path.startsWith(`${item.href}/`);

                return (
                    <Link
                        key={item.href}
                        href={item.href}
                        aria-current={active ? 'page' : undefined}
                        className={`block rounded-lg px-3 py-2 text-sm ${active ? 'bg-indigo-600 text-white' : 'text-slate-300 hover:bg-white/10'}`}
                    >
                        {item.label}
                    </Link>
                );
            })}
        </nav>
    );
}
