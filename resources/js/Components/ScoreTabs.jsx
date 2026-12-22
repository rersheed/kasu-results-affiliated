import { Link, usePage } from '@inertiajs/react';

/** Switches between score-entry methods while keeping the chosen school, programme, session, level and semester. */
export default function ScoreTabs({ scope }) {
    const { auth } = usePage().props;
    const q = scope || {};
    const tabs = [
        ['scores.course', 'By course'],
        ['scores.student', 'By student'],
        ['scores.broadsheet', 'Broadsheet grid'],
        ['scores.upload', 'Excel upload'],
    ];
    if (auth.user.is_kasu) tabs.push(['scores.double', 'Double entry']);
    return (
        <div className="no-print mb-4 flex flex-wrap gap-1 rounded-xl bg-white p-1 shadow-sm ring-1 ring-gray-200">
            {tabs.map(([name, label]) => (
                <Link key={name} href={route(name, q)} className={`rounded-lg px-4 py-2 text-sm font-semibold ${route().current(name) ? 'bg-brand-600 text-white' : 'text-gray-600 hover:bg-gray-100'}`}>{label}</Link>
            ))}
        </div>
    );
}
