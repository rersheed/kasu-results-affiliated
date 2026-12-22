import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Empty, PageHeader, Pagination } from '@/Components/UI';

const show = (v) => v === null || v === undefined ? '' : typeof v === 'object' ? Object.entries(v).filter(([, x]) => x !== null && x !== '' && typeof x !== 'object').slice(0, 6).map(([k, x]) => `${k}: ${x}`).join(', ') : String(v);

export default function Audit({ logs, filters }) {
    const [f, setF] = useState({ action: filters.action || '', entity: filters.entity || '' });
    return (
        <AppLayout title="Audit log">
            <Head title="Audit log" />
            <PageHeader title="Audit log" subtitle="Every approval, score change, setting and login change, with who made it and when." />
            <form className="card mb-4 flex flex-wrap items-end gap-3 p-3" onSubmit={(e) => { e.preventDefault(); router.get(route('admin.audit.index'), f); }}>
                <div><label className="label">Action starts with</label><input className="input w-56" value={f.action} onChange={(e) => setF({ ...f, action: e.target.value })} placeholder="score., batch., amendment." /></div>
                <div><label className="label">Entity</label><select className="input w-44" value={f.entity} onChange={(e) => setF({ ...f, entity: e.target.value })}><option value="">Any</option>{['score', 'result_batch', 'student', 'school', 'user', 'settings', 'session', 'course', 'signatory', 'upload_batch', 'result_print'].map((x) => <option key={x}>{x}</option>)}</select></div>
                <button className="btn-primary">Filter</button>
            </form>
            <Card bodyClass="p-0">
                {!logs.data.length ? <Empty title="No entries" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Record</th><th>Before</th><th>After</th><th>Reason</th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {logs.data.map((l) => (
                                    <tr key={l.id} className="align-top text-xs">
                                        <td className="whitespace-nowrap">{new Date(l.created_at).toLocaleString()}</td>
                                        <td className="whitespace-nowrap">{l.user?.name || 'System'}</td>
                                        <td className="font-mono">{l.action}</td>
                                        <td className="whitespace-nowrap">{l.entity}{l.entity_id ? ` #${l.entity_id}` : ''}</td>
                                        <td className="max-w-xs text-gray-500">{show(l.before)}</td>
                                        <td className="max-w-xs">{show(l.after)}</td>
                                        <td className="max-w-xs text-gray-600">{l.reason}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination links={logs.links} />
            </Card>
        </AppLayout>
    );
}
