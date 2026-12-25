import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowPathIcon, CheckIcon, ArrowUturnLeftIcon, PaperAirplaneIcon, DocumentTextIcon, PencilSquareIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ConfirmModal, Empty, FormModal, PageHeader, StatusBadge } from '@/Components/UI';
import { EntryBadge, EntryModal } from '@/Components/ResultEntry';

export default function Approvals({ rows, filters, sessions, deadline, counts, canSubmit }) {
    const { auth } = usePage().props;
    const u = auth.user;
    const [confirm, setConfirm] = useState(null);
    const [ret, setRet] = useState(null);
    const [comment, setComment] = useState('');
    const [entryTarget, setEntryTarget] = useState(null);
    const session = sessions.find((s) => String(s.id) === String(filters.session_id));
    const apply = (p) => router.get(route('approvals.index'), { ...filters, ...p }, { preserveScroll: true });
    const act = (name, scope, extra = {}) => router.post(route(name), { ...scope, ...extra }, { preserveScroll: true, onFinish: () => { setConfirm(null); setRet(null); } });
    return (
        <AppLayout title="Approvals">
            <Head title="Approvals" />
            <PageHeader title="Approvals" subtitle="Colleges submit semesters 1–3; KASU reviews, returns or approves them. Semester 4 is entered and approved by KASU. Approved results are locked."
                actions={<select className="input w-40" value={filters.session_id || ''} onChange={(e) => apply({ session_id: e.target.value })}>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                {[1, 2].map((s) => <button key={s} onClick={() => apply({ semester: s })} className={`rounded-lg px-4 py-2 text-sm font-semibold ${Number(filters.semester) === s ? 'bg-brand-600 text-white' : 'bg-white text-gray-600 ring-1 ring-gray-200'}`}>{s === 1 ? 'First' : 'Second'} semester</button>)}
                <span className="ml-auto text-sm text-gray-500">{deadline ? `Upload deadline: ${new Date(deadline).toDateString()}` : 'No deadline set'}</span>
            </div>
            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-6">
                {[['not_started', 'Not started'], ['draft', 'Draft'], ['submitted', 'Submitted'], ['returned', 'Returned'], ['approved', 'Approved'], ['late', 'Late']].map(([k, l]) => (
                    <div key={k} className={`card p-3 text-center ${k === 'late' && counts.late ? 'ring-2 ring-red-300' : ''}`}><div className="text-2xl font-bold">{counts[k] || 0}</div><div className="text-xs uppercase text-gray-500">{l}</div></div>
                ))}
            </div>
            <Card bodyClass="p-0">
                {!rows.length ? <Empty title="No classes with registrations for this semester" /> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>College</th><th>Programme</th><th>Level</th><th>Entered by</th><th className="text-center">Students</th><th>Scores entered</th><th>Status</th><th></th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {rows.map((r, i) => {
                                    const pct = Math.round((100 * r.scored) / r.registrations);
                                    const kasuOwned = r.owner === 'KASU';
                                    return (
                                        <tr key={i} className={r.late ? 'bg-red-50/50' : ''}>
                                            <td><div className="font-semibold">{r.school.name}</div><div className="flex items-center gap-2 text-xs text-gray-500">{r.school.code}
                                                {!kasuOwned && <EntryBadge entry={r.result_entry} />}
                                                {!kasuOwned && u.is_kasu_admin && session && <button className="font-semibold text-brand-700 hover:underline" onClick={() => setEntryTarget({ enabled: !r.result_entry.enabled, schools: [r.school] })}>{r.result_entry.enabled ? 'Block' : 'Enable'}</button>}</div>
                                                {!r.result_entry.enabled && r.result_entry.note && <div className="mt-0.5 max-w-xs text-[11px] text-gray-500">{r.result_entry.note}</div>}</td>
                                            <td>{r.programme.code}</td><td>Diploma {r.level}</td>
                                            <td><span className={`rounded px-2 py-0.5 text-xs font-semibold ${kasuOwned ? 'bg-brand-100 text-brand-800' : 'bg-blue-50 text-blue-700'}`}>{r.owner}</span></td>
                                            <td className="text-center">{r.students}</td>
                                            <td className="w-48"><div className="flex items-center gap-2"><div className="h-2 flex-1 rounded-full bg-gray-200"><div className={`h-2 rounded-full ${pct === 100 ? 'bg-green-500' : 'bg-gold-500'}`} style={{ width: `${pct}%` }} /></div><span className="text-xs text-gray-600">{r.scored}/{r.registrations}</span></div></td>
                                            <td><StatusBadge status={r.status} />{r.late && <span className="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Late</span>}{!r.previous_done && <div className="mt-1 text-[11px] text-gray-500">Waiting for previous semester</div>}{r.status === 'returned' && r.comment && <div className="mt-1 max-w-xs text-[11px] text-amber-700">“{r.comment}”</div>}</td>
                                            <td className="whitespace-nowrap text-right">
                                                <Link className="btn-secondary btn-sm" href={route('scores.broadsheet', r.scope)} title="Enter scores"><PencilSquareIcon className="h-4 w-4" /></Link>{' '}
                                                <Link className="btn-secondary btn-sm" href={route('results.index', { view: 'broadsheet', ...r.scope })} title="View results"><DocumentTextIcon className="h-4 w-4" /></Link>{' '}
                                                {canSubmit && !kasuOwned && r.result_entry.enabled && ['draft', 'returned'].includes(r.status) && <button className="btn-primary btn-sm" onClick={() => setConfirm({ name: 'approvals.submit', row: r })}><PaperAirplaneIcon className="h-4 w-4" /> Submit</button>}
                                                {u.is_kasu_admin && r.status === 'submitted' && <button className="btn-secondary btn-sm" onClick={() => { setComment(''); setRet(r); }}><ArrowUturnLeftIcon className="h-4 w-4" /> Return</button>}{' '}
                                                {u.is_kasu_admin && r.status !== 'approved' && (r.status === 'submitted' || (kasuOwned && r.scored > 0)) && <button className="btn-primary btn-sm" onClick={() => setConfirm({ name: 'approvals.approve', row: r })}><CheckIcon className="h-4 w-4" /> Approve</button>}{' '}
                                                {u.is_kasu_admin && <button className="btn-secondary btn-sm" title="Recalculate GPA/CGPA" onClick={() => act('approvals.recalculate', r.scope)}><ArrowPathIcon className="h-4 w-4" /></button>}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
            <ConfirmModal show={!!confirm} onClose={() => setConfirm(null)} title={confirm?.name === 'approvals.submit' ? 'Submit results to KASU?' : 'Approve and lock these results?'} confirmLabel={confirm?.name === 'approvals.submit' ? 'Submit' : 'Approve'}
                onConfirm={() => act(confirm.name, confirm.row.scope)}>
                {confirm?.name === 'approvals.submit' ? 'After submitting, the college can no longer change these scores unless KASU returns them.' : 'Approved results are locked. Any later change needs an amendment with a reason and a second approval.'}
                {confirm && <div className="mt-2 font-semibold text-gray-800">{confirm.row.school.name} · {confirm.row.programme.code} · Diploma {confirm.row.level}</div>}
            </ConfirmModal>
            <FormModal show={!!ret} onClose={() => setRet(null)} title="Return results to the college" maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setRet(null)}>Cancel</button><button className="btn-primary" disabled={!comment.trim()} onClick={() => act('approvals.return', ret.scope, { comment })}>Return with comment</button></>}>
                <p className="mb-2 text-sm text-gray-600">Say what the college must correct. They will see this comment on their score screens.</p>
                <textarea className="input" rows={4} value={comment} onChange={(e) => setComment(e.target.value)} />
            </FormModal>
            {entryTarget && session && <EntryModal target={entryTarget} session={session} onClose={() => setEntryTarget(null)} />}
        </AppLayout>
    );
}
