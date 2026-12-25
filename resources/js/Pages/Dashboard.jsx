import { Head, Link, usePage } from '@inertiajs/react';
import { AcademicCapIcon, BuildingLibraryIcon, ClockIcon, ExclamationTriangleIcon, InboxArrowDownIcon, UserGroupIcon, ArrowUturnLeftIcon, CheckBadgeIcon, NoSymbolIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Empty, PageHeader, StatCard, StatusBadge } from '@/Components/UI';
import { levelLabel, semLabel } from '@/lib/grading';

function BatchList({ items, empty, action }) {
    if (!items.length) return <Empty title={empty} />;
    return (
        <ul className="divide-y divide-gray-100">
            {items.map((b) => (
                <li key={b.id} className="flex items-center justify-between gap-3 px-5 py-3">
                    <div className="min-w-0">
                        <div className="truncate text-sm font-semibold text-gray-800">{b.school} · {b.programme}</div>
                        <div className="text-xs text-gray-500">{b.session} · {b.stage} · {b.updated}</div>
                        {b.comment && <div className="mt-1 text-xs text-amber-700">“{b.comment}”</div>}
                    </div>
                    <div className="flex items-center gap-2">
                        <StatusBadge status={b.status} />
                        <Link className="btn-secondary btn-sm" href={route(action, b.scope)}>Open</Link>
                    </div>
                </li>
            ))}
        </ul>
    );
}

export default function Dashboard({ stats, awaiting, returned, late, recent, plan, session }) {
    const { auth } = usePage().props;
    const u = auth.user;
    return (
        <AppLayout title="Dashboard">
            <Head title="Dashboard" />
            <PageHeader title={`Welcome, ${u.name}`} subtitle={u.school ? `${u.school.name} · ${session?.name || ''} session` : `Result processing for affiliated colleges · ${session?.name || ''} session`} />
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {stats.schools !== null && <StatCard label="Colleges registered" value={stats.schools} icon={BuildingLibraryIcon} />}
                <StatCard label="Students this session" value={stats.students} icon={UserGroupIcon} tone="blue" />
                <StatCard label={u.is_kasu ? 'Awaiting approval' : 'Submitted to KASU'} value={stats.awaiting} icon={InboxArrowDownIcon} tone="gold" />
                <StatCard label="Behind on uploads" value={stats.late} icon={ClockIcon} tone="red" />
                <StatCard label="Returned for correction" value={stats.returned} icon={ArrowUturnLeftIcon} tone="amber" />
                <StatCard label="Carry-overs this session" value={stats.carry_overs} icon={ExclamationTriangleIcon} tone="amber" />
                <StatCard label="Graduated" value={stats.graduated} icon={AcademicCapIcon} />
                {stats.amendments !== null && <StatCard label="Amendments pending" value={stats.amendments} icon={CheckBadgeIcon} tone="blue" />}
                {stats.entry_blocked !== null && stats.entry_blocked !== undefined && (
                    u.is_kasu_admin
                        ? <Link href={route('admin.schools.index', { entry: 'blocked' })} className="block rounded-xl transition hover:ring-2 hover:ring-brand-300"><StatCard label="Colleges blocked from result entry" value={stats.entry_blocked} icon={NoSymbolIcon} tone={stats.entry_blocked ? 'amber' : 'brand'} hint="Open the list" /></Link>
                        : <StatCard label="Colleges blocked from result entry" value={stats.entry_blocked} icon={NoSymbolIcon} tone={stats.entry_blocked ? 'amber' : 'brand'} />
                )}
            </div>
            <div className="mt-6 grid gap-4 xl:grid-cols-2">
                <Card title={u.is_kasu ? 'Awaiting your approval' : 'Returned to you by KASU'} bodyClass="p-0" actions={<Link href={route('approvals.index')} className="text-xs font-semibold text-brand-700 hover:underline">All approvals →</Link>}>
                    {u.is_kasu ? <BatchList items={awaiting} empty="Nothing waiting for approval" action="results.index" /> : <BatchList items={returned} empty="Nothing returned" action="scores.broadsheet" />}
                </Card>
                <Card title="Behind on uploads" bodyClass="p-0">
                    <BatchList items={late} empty="No college is past a deadline" action="approvals.index" />
                </Card>
                <Card title="Recent activity" bodyClass="p-0"><BatchList items={recent} empty="No results entered yet" action="results.index" /></Card>
                {plan && (
                    <Card title="Who enters which semester (this year's final class)" bodyClass="p-0">
                        <table className="table-std">
                            <thead><tr><th>#</th><th>Session</th><th>Semester</th><th>Entered by</th></tr></thead>
                            <tbody className="divide-y divide-gray-100">{plan.map((p) => <tr key={p.order}><td>{p.order}</td><td>{p.session}</td><td>{levelLabel(p.level)}, {semLabel(p.semester)}</td><td><span className={`rounded px-2 py-0.5 text-xs font-semibold ${p.by === 'College' ? 'bg-blue-50 text-blue-700' : 'bg-brand-100 text-brand-800'}`}>{p.by}</span></td></tr>)}</tbody>
                        </table>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
