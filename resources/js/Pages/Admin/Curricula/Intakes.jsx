import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeftIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, Empty, PageHeader } from '@/Components/UI';

export default function Intakes({ programmes, sessions, mappings, students, canManage }) {
    const [importing, setImporting] = useState(false);
    const save = (p, s, curriculumId) => router.put(route('admin.intakes.save'), { programme_id: p.id, entry_session_id: s.id, curriculum_id: curriculumId || null }, { preserveScroll: true });
    return (
        <AppLayout title="Intake mapping">
            <Head title="Intake mapping" />
            <PageHeader title="Intake mapping"
                subtitle="Choose the curriculum each intake follows: the class that entered a programme in a session. Its students keep that curriculum for all four semesters. A college cannot register new students for an intake until it is mapped."
                actions={<>{canManage && <ImportButtons type="intakes" title="intake mapping" filled currentLabel="Download current mapping" onUpload={() => setImporting(true)} />}<Link href={route('admin.curricula.index')} className="btn-secondary"><ArrowLeftIcon className="h-4 w-4" /> Curricula</Link></>} />
            {!programmes.length ? <Card><Empty title="No programmes yet" /></Card> : (
                <Card bodyClass="p-0">
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>Intake (entry session)</th>{programmes.map((p) => <th key={p.id} title={p.name}>{p.code}</th>)}</tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {sessions.map((s) => (
                                    <tr key={s.id}>
                                        <td className="whitespace-nowrap font-semibold">{s.name}</td>
                                        {programmes.map((p) => {
                                            const key = `${p.id}-${s.id}`;
                                            const current = mappings[key] || '';
                                            const n = students[key] || 0;
                                            // Active curricula can be chosen; the current one stays listed even if retired.
                                            const options = p.curricula.filter((c) => c.status === 'active' || c.id === current);
                                            const cur = p.curricula.find((c) => c.id === current);
                                            return (
                                                <td key={p.id} className="min-w-[14rem]">
                                                    {canManage ? (
                                                        <select className={`input ${!current ? 'border-amber-300 bg-amber-50' : ''}`} value={current} onChange={(e) => save(p, s, Number(e.target.value))}>
                                                            <option value="">{current ? 'Remove mapping' : 'Not mapped'}</option>
                                                            {options.map((c) => <option key={c.id} value={c.id}>{c.name}{c.status !== 'active' ? ` (${c.status})` : ''}</option>)}
                                                        </select>
                                                    ) : cur ? <Link className="text-brand-700 hover:underline" href={route('curricula.show', cur.id)}>{cur.name}</Link> : <span className="text-amber-700">Not mapped</span>}
                                                    <div className="mt-1 text-[11px] text-gray-500">{n} student{n === 1 ? '' : 's'}</div>
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Card>
            )}
            <p className="mt-3 text-xs text-gray-500">Changing the mapping of an intake that already has students does not move them: they keep their curriculum. Change an individual student's curriculum on their student page.</p>
            <ImportModal show={importing} onClose={() => setImporting(false)} type="intakes" title="Intake mapping" filled reload={['mappings', 'students']} />
        </AppLayout>
    );
}
